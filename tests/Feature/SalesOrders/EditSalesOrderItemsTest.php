<?php

declare(strict_types=1);

use App\Actions\SalesOrders\ApproveSalesOrderAction;
use App\Actions\SalesOrders\UpdateSalesOrderItemsAction;
use App\Actions\SalesOrders\UpdateSalesOrderStatusAction;
use App\Enums\Permission;
use App\Enums\SalesOrderStatus;
use App\Enums\SystemRole;
use App\Models\Client;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Notifications\SalesOrders\SalesOrderAwaitingApproval;
use App\Notifications\SalesOrders\SalesOrderReturnedToApproval;
use App\Services\SalesOrders\SalesOrderDecisionLock;
use App\Services\SalesOrders\SalesOrderRemainderSplitter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

/**
 * Editar las líneas de un pedido (producto, presentación, cantidad, color) mientras no arranca: «Por aprobar»,
 * «Retenido» o «Pendiente». Un pedido «Pendiente» que cambia vuelve a aprobación; cada cambio queda en la auditoría.
 */
beforeEach(function (): void {
    $this->coordinator = userWithRole(SystemRole::CommercialCoordination);
    $this->admin = userWithRole(SystemRole::Admin);
    $this->commercial = userWithRole(SystemRole::Commercial);
    $this->production = userWithRole(SystemRole::Production);
    $this->superAdmin = userWithRole(SystemRole::SuperAdmin);

    $this->paint = Product::factory()->create(['name' => 'Esmalte blanco', 'is_active' => true]);
    $this->gallon = ProductVariant::factory()->create(['product_id' => $this->paint->id, 'presentation_label' => 'Galón', 'is_active' => true]);
    $this->bucket = ProductVariant::factory()->create(['product_id' => $this->paint->id, 'presentation_label' => 'Cuñete', 'is_active' => true]);
    $this->primer = Product::factory()->create(['name' => 'Anticorrosivo gris', 'is_active' => true]);
});

/**
 * Pedido con dos líneas: 10 galones RAL 3020 y 2 cuñetes sin color.
 */
function editItemsOrder(User $creator, SalesOrderStatus $status, array $attributes = []): SalesOrder
{
    $client = Client::factory()->create(['business_name' => 'Pinturas Andinas']);
    $order = SalesOrder::factory()->create([
        'client_id' => $client->id,
        'client_business_name' => 'Pinturas Andinas',
        'created_by' => $creator->id,
        'status' => $status->value,
        ...$attributes,
    ]);

    $test = test();
    SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $test->paint->id,
        'product_variant_id' => $test->gallon->id,
        'quantity' => 10,
        'color' => 'RAL 3020',
    ]);
    SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $test->paint->id,
        'product_variant_id' => $test->bucket->id,
        'quantity' => 2,
        'color' => null,
    ]);

    return $order;
}

/**
 * Las líneas del pedido como las envía el formulario.
 *
 * @return list<array<string, mixed>>
 */
function editItemsPayload(SalesOrder $order): array
{
    return $order->items()->get()->map(fn (SalesOrderItem $item): array => [
        'product_id' => $item->product_id,
        'product_variant_id' => $item->product_variant_id,
        'quantity' => $item->quantity,
        'color' => $item->color,
    ])->all();
}

/**
 * @return list<string>
 */
function editItemsLines(SalesOrder $order): array
{
    return $order->items()->get()->map(fn (SalesOrderItem $item): string => implode('|', [
        $item->product_id,
        $item->product_variant_id ?? '-',
        $item->quantity,
        $item->color ?? '-',
    ]))->all();
}

/**
 * @return Collection<int, Activity>
 */
function editItemsActivities(SalesOrder $order, string $event): Illuminate\Support\Collection
{
    return Activity::query()
        ->where('subject_type', SalesOrderItem::class)
        ->where('event', $event)
        ->where('causer_id', '!=', null)
        ->get()
        ->filter(fn (Activity $activity): bool => str_contains((string) $activity->description, "Pedido #{$order->id} ·"))
        ->values();
}

it('edita cantidad, color y presentación, agrega y quita líneas sin cambiar el estado', function (SalesOrderStatus $status) {
    $order = editItemsOrder($this->commercial, $status);
    [$gallonLine, $bucketLine] = $order->items()->get()->all();

    $this->actingAs($this->coordinator)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => [
            // Misma presentación: cambia cantidad y color.
            ['product_id' => $this->paint->id, 'product_variant_id' => $this->gallon->id, 'quantity' => 12, 'color' => 'RAL 7016'],
            // Línea nueva; la de cuñetes se quita.
            ['product_id' => $this->primer->id, 'product_variant_id' => null, 'quantity' => 3, 'color' => ''],
        ]])
        ->assertRedirect(route('sales-orders.show', $order))
        ->assertInertiaFlash('success', 'Productos del pedido actualizados.');

    $order->refresh();
    expect($order->status)->toBe($status)
        ->and(editItemsLines($order))->toBe([
            "{$this->paint->id}|{$this->gallon->id}|12|RAL 7016",
            "{$this->primer->id}|-|3|-",
        ])
        // La línea que sigue conserva su id: se actualizó, no se borró y creó de nuevo.
        ->and($order->items()->first()->id)->toBe($gallonLine->id)
        ->and(SalesOrderItem::query()->find($bucketLine->id))->toBeNull()
        ->and(DatabaseNotification::query()->count())->toBe(0);

    $updated = editItemsActivities($order, 'updated')->sole();
    expect($updated->properties['old'])->toBe(['quantity' => 10, 'color' => 'RAL 3020'])
        ->and($updated->properties['attributes'])->toBe(['quantity' => 12, 'color' => 'RAL 7016'])
        ->and($updated->causer_id)->toBe($this->coordinator->id)
        ->and($updated->description)->toBe("Línea de pedido \"Pedido #{$order->id} · ESMALTE BLANCO\" actualizada")
        ->and(editItemsActivities($order, 'deleted')->sole()->properties['old']['product_variant_id'])->toBe($this->bucket->id)
        ->and(editItemsActivities($order, 'created')->sole()->description)->toBe("Línea de pedido \"Pedido #{$order->id} · ANTICORROSIVO GRIS\" creada");
})->with([SalesOrderStatus::PendingApproval, SalesOrderStatus::OnHold]);

it('cambia la presentación de una línea sin perderla de la auditoría', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    $payload = editItemsPayload($order);
    $payload[1]['product_variant_id'] = $this->gallon->id;
    $payload[1]['color'] = 'RAL 9010';

    $this->actingAs($this->coordinator)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => $payload])
        ->assertRedirect();

    expect(editItemsLines($order))->toBe([
        "{$this->paint->id}|{$this->gallon->id}|10|RAL 3020",
        "{$this->paint->id}|{$this->gallon->id}|2|RAL 9010",
    ]);
});

it('devuelve a aprobación un pedido pendiente que cambia, sin los datos de la aprobación, y avisa', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::Pending, [
        'approved_by' => $this->admin->id,
        'approved_at' => now(),
        'approval_note' => 'Cliente al día',
    ]);
    $payload = editItemsPayload($order);
    $payload[0]['quantity'] = 100;

    $this->actingAs($this->admin)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => $payload])
        ->assertRedirect(route('sales-orders.show', $order))
        ->assertInertiaFlash('success', 'Productos del pedido actualizados. El pedido volvió a aprobación.');

    $order->refresh();
    expect($order->status)->toBe(SalesOrderStatus::PendingApproval)
        ->and($order->approved_by)->toBeNull()
        ->and($order->approved_at)->toBeNull()
        ->and($order->approval_note)->toBeNull()
        ->and(DatabaseNotification::query()->where('type', SalesOrderAwaitingApproval::class)->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->all())
        ->toEqualCanonicalizing([$this->coordinator->id, $this->superAdmin->id])
        // La planta, que recibió «aprobado», sabe que ya no debe trabajarlo. SuperAdmin no recibe dos avisos; Admin editó.
        ->and(DatabaseNotification::query()->where('type', SalesOrderReturnedToApproval::class)->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->all())
        ->toBe([$this->production->id]);

    expect($this->production->notifications()->sole()->data['message'])
        ->toBe("Pedido #{$order->id} de Pinturas Andinas volvió a aprobación: cambiaron sus productos");

    // Lo que tenía la aprobación queda en la auditoría del pedido.
    $orderChange = Activity::query()
        ->where('subject_type', SalesOrder::class)
        ->where('subject_id', $order->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();
    expect($orderChange->properties['old']['approved_by'])->toBe($this->admin->id)
        ->and($orderChange->properties['old']['approval_note'])->toBe('Cliente al día');
});

it('no devuelve a aprobación ni avisa si las líneas quedan igual', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::Pending, ['approved_by' => $this->admin->id, 'approved_at' => now()]);
    // «RAL 3020 » con un espacio de más sigue siendo el mismo color.
    $payload = editItemsPayload($order);
    $payload[0]['color'] = 'RAL 3020 ';

    $this->actingAs($this->admin)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => $payload])
        ->assertRedirect()
        ->assertInertiaFlash('success', 'No hubo cambios en los productos del pedido.');

    expect($order->fresh()->status)->toBe(SalesOrderStatus::Pending)
        ->and($order->fresh()->approved_by)->toBe($this->admin->id)
        ->and(DatabaseNotification::query()->count())->toBe(0)
        ->and(editItemsActivities($order, 'updated'))->toHaveCount(0);
});

it('no deja editar las líneas de un pedido que ya arrancó', function (SalesOrderStatus $status) {
    $order = editItemsOrder($this->commercial, $status);
    $before = editItemsLines($order);
    $payload = editItemsPayload($order);
    $payload[0]['quantity'] = 1;

    $this->actingAs($this->admin)->get(route('sales-orders.items.edit', $order))->assertForbidden();
    $this->actingAs($this->admin)->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => $payload])->assertForbidden();

    $this->actingAs($this->admin)
        ->get(route('sales-orders.show', $order))
        ->assertInertia(fn (Assert $page) => $page->where('can.update', false));

    expect(editItemsLines($order))->toBe($before);
})->with([SalesOrderStatus::InProgress, SalesOrderStatus::Ready, SalesOrderStatus::Delivered, SalesOrderStatus::Cancelled]);

it('deja al comercial editar solo sus pedidos y antes de la aprobación', function () {
    // Con `sales_orders.edit_own`: el suyo «Por aprobar», sí.
    $own = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    $this->actingAs($this->commercial)
        ->put(route('sales-orders.items.update', $own), ['lines_version' => $own->linesVersion(), 'items' => editItemsPayload($own)])
        ->assertRedirect();

    // El suyo ya aprobado («Pendiente»), no: lo aprobado no cambia sin coordinación.
    $approved = editItemsOrder($this->commercial, SalesOrderStatus::Pending);
    $this->actingAs($this->commercial)
        ->put(route('sales-orders.items.update', $approved), ['lines_version' => $approved->linesVersion(), 'items' => editItemsPayload($approved)])
        ->assertForbidden();

    // El de otro comercial, no.
    $other = editItemsOrder(userWithRole(SystemRole::Commercial), SalesOrderStatus::PendingApproval);
    $this->actingAs($this->commercial)
        ->put(route('sales-orders.items.update', $other), ['lines_version' => $other->linesVersion(), 'items' => editItemsPayload($other)])
        ->assertForbidden();
});

it('no deja editar las líneas de un pedido ajeno a quien solo ve los propios', function () {
    test()->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo([Permission::SalesOrdersViewOwn->value, Permission::SalesOrdersEdit->value]);
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);

    $this->actingAs($user)->get(route('sales-orders.items.edit', $order))->assertForbidden();
    $this->actingAs($user)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => editItemsPayload($order)])
        ->assertForbidden();
});

it('valida las líneas igual que al crear', function (Closure $mutate, string $errorKey) {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    $before = editItemsLines($order);

    $this->actingAs($this->coordinator)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => $mutate(editItemsPayload($order))])
        ->assertSessionHasErrors($errorKey);

    expect(editItemsLines($order))->toBe($before);
})->with([
    'sin líneas' => [fn (array $items): array => [], 'items'],
    'cantidad 0' => [function (array $items): array {
        $items[0]['quantity'] = 0;

        return $items;
    }, 'items.0.quantity'],
    'presentación de otro producto' => [function (array $items): array {
        $items[0]['product_id'] = test()->primer->id;

        return $items;
    }, 'items.0.product_variant_id'],
    'producto inactivo nuevo' => [function (array $items): array {
        $inactive = Product::factory()->create(['is_active' => false]);
        $items[] = ['product_id' => $inactive->id, 'product_variant_id' => null, 'quantity' => 1, 'color' => null];

        return $items;
    }, 'items.2.product_id'],
]);

it('conserva y deja cambiar una línea cuyo producto y presentación se desactivaron después', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    $this->paint->update(['is_active' => false]);
    $this->gallon->update(['is_active' => false]);
    $payload = editItemsPayload($order);
    $payload[0]['quantity'] = 15;

    $this->actingAs($this->coordinator)
        ->get(route('sales-orders.items.edit', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('SalesOrders/EditItems')
            ->where('products', fn ($products) => collect($products)->contains(
                fn ($product) => $product['id'] === $this->paint->id
                    && collect($product['variants'])->contains('id', $this->gallon->id)
            )));

    $this->actingAs($this->coordinator)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => $payload])
        ->assertSessionHasNoErrors();

    expect(editItemsLines($order)[0])->toBe("{$this->paint->id}|{$this->gallon->id}|15|RAL 3020");
});

it('muestra la página de edición con las líneas y el aviso de volver a aprobación', function (SalesOrderStatus $status, bool $returnsToApproval) {
    $order = editItemsOrder($this->commercial, $status);

    $this->actingAs($this->admin)
        ->get(route('sales-orders.items.edit', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('SalesOrders/EditItems')
            ->where('order.id', $order->id)
            ->has('order.items', 2)
            ->where('order.items.0.quantity', 10)
            ->where('order.items.0.color', 'RAL 3020')
            ->where('returnsToApproval', $returnsToApproval));
})->with([
    [SalesOrderStatus::PendingApproval, false],
    [SalesOrderStatus::OnHold, false],
    [SalesOrderStatus::Pending, true],
]);

/** Enlaza el pedido con una cotización que tiene sus mismas líneas. */
function linkMatchingQuotation(SalesOrder $order): void
{
    $quotation = Quotation::factory()->create(['created_by' => $order->created_by]);

    foreach ($order->items()->get() as $line) {
        QuotationItem::factory()->create([
            'quotation_id' => $quotation->id,
            'product_id' => $line->product_id,
            'product_variant_id' => $line->product_variant_id,
            'quantity' => $line->quantity,
            'color' => $line->color,
        ]);
    }

    $order->update(['quotation_id' => $quotation->id]);
}

it('avisa en el detalle cuando las líneas ya no son las de la cotización', function (string $field, int|string $value) {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    linkMatchingQuotation($order);

    $showDiffers = fn (bool $expected) => $this->actingAs($this->admin)
        ->get(route('sales-orders.show', $order))
        ->assertInertia(fn (Assert $page) => $page->where('differsFromQuotation', $expected));

    $showDiffers(false);

    $payload = editItemsPayload($order);
    $payload[0][$field] = $value;
    $this->actingAs($this->admin)->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => $payload]);

    $showDiffers(true);
})->with([
    'otro color' => ['color', 'RAL 1015'],
    'otra cantidad' => ['quantity', 11],
]);

it('no compara con la cotización un pedido aprobado parcial: lo demás está en su resto', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    linkMatchingQuotation($order);
    $lines = $order->items()->get();

    $this->actingAs($this->coordinator)->post(route('sales-orders.approve', $order), [
        'lines_version' => $order->linesVersion(),
        'is_partial' => true,
        'note' => 'Falta cupo',
        'items' => $lines->map(fn (SalesOrderItem $line): array => ['id' => $line->id, 'approved_quantity' => $line->id === $lines[0]->id ? 4 : 2])->all(),
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->admin)
        ->get(route('sales-orders.show', $order))
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.items.0.quantity', 4)
            ->where('differsFromQuotation', false));
});

it('rechaza editar un pedido que otra petición hizo arrancar mientras tanto', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::Pending);
    // La policy de la petición lo vio «Pendiente»; antes del bloqueo, la planta lo pasó a «En progreso».
    $stale = SalesOrder::query()->findOrFail($order->id);
    DB::table('sales_orders')->where('id', $order->id)->update(['status' => SalesOrderStatus::InProgress->value]);
    $payload = editItemsPayload($order);
    $payload[0]['quantity'] = 99;

    expect(fn () => app(UpdateSalesOrderItemsAction::class)->execute($stale, $this->admin, $stale->linesVersion(), array_map(fn (array $item): array => [
        'product_id' => (int) $item['product_id'],
        'product_variant_id' => $item['product_variant_id'] !== null ? (int) $item['product_variant_id'] : null,
        'quantity' => (int) $item['quantity'],
        'color' => $item['color'],
    ], $payload)))->toThrow(ValidationException::class, 'El pedido ya cambió de estado.');

    expect($order->fresh()->status)->toBe(SalesOrderStatus::InProgress)
        ->and($order->items()->first()->quantity)->toBe(10);
});

it('no aprueba un pedido cuyos productos cambiaron después de abrir la pantalla', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    // La coordinadora abrió el pedido con 10; el comercial lo subió a 100 sin cambiar el estado.
    $seen = $order->linesVersion();
    $payload = editItemsPayload($order);
    $payload[0]['quantity'] = 100;
    $this->actingAs($this->commercial)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $seen, 'items' => $payload])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->coordinator)
        ->post(route('sales-orders.approve', $order), ['lines_version' => $seen, 'note' => 'Cliente al día'])
        ->assertSessionHasErrors(['sales_order' => SalesOrderDecisionLock::LINES_CHANGED]);

    expect($order->fresh()->status)->toBe(SalesOrderStatus::PendingApproval)
        ->and($order->fresh()->approved_by)->toBeNull();
});

// El request ya compara la huella; esto mira la segunda comparación, con el pedido bloqueado: las líneas pueden cambiar
// entre una y otra.
it('vuelve a comparar las líneas que se veían con el pedido ya bloqueado', function (Closure $write) {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    $seen = $order->linesVersion();
    $order->items()->firstOrFail()->update(['quantity' => 100]);
    $lines = editItemsLines($order);

    expect(fn () => $write->call($this, $order, $seen))
        ->toThrow(ValidationException::class, SalesOrderDecisionLock::LINES_CHANGED);

    expect($order->fresh()->status)->toBe(SalesOrderStatus::PendingApproval)
        ->and(editItemsLines($order))->toBe($lines)
        ->and(DatabaseNotification::query()->count())->toBe(0);
})->with([
    'aprobar' => [fn (SalesOrder $order, string $seen) => app(ApproveSalesOrderAction::class)->execute($order, $this->coordinator, $seen, false, null)],
    'editar los productos' => [fn (SalesOrder $order, string $seen) => app(UpdateSalesOrderItemsAction::class)->execute($order, $this->admin, $seen, [
        ['product_id' => $this->primer->id, 'product_variant_id' => null, 'quantity' => 1, 'color' => null],
    ])],
]);

it('avisa que el pedido cambió, y no un error de cantidad, en una aprobación parcial de una pantalla vieja', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    // La coordinadora abrió con 10 y escribe 8; mientras tanto el comercial bajó la línea a 5.
    $seen = $order->linesVersion();
    $lines = $order->items()->get();
    $payload = editItemsPayload($order);
    $payload[0]['quantity'] = 5;
    $this->actingAs($this->commercial)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $seen, 'items' => $payload])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->coordinator)->post(route('sales-orders.approve', $order), [
        'lines_version' => $seen,
        'is_partial' => true,
        'note' => 'Falta cupo',
        'items' => $lines->map(fn (SalesOrderItem $line): array => ['id' => $line->id, 'approved_quantity' => $line->id === $lines[0]->id ? 8 : 2])->all(),
    ])
        ->assertSessionHasErrors(['sales_order' => SalesOrderDecisionLock::LINES_CHANGED])
        ->assertSessionDoesntHaveErrors(['items.0.approved_quantity']);

    expect($order->fresh()->status)->toBe(SalesOrderStatus::PendingApproval);
});

it('no guarda un formulario de productos abierto antes de una aprobación parcial', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    // El formulario se abrió con 10; mientras tanto se aprobaron 4 y las otras 6 pasaron a un pedido retenido.
    $seen = $order->linesVersion();
    $lines = $order->items()->get();
    $this->actingAs($this->coordinator)->post(route('sales-orders.approve', $order), [
        'lines_version' => $seen,
        'is_partial' => true,
        'note' => 'Falta cupo',
        'items' => $lines->map(fn (SalesOrderItem $line): array => ['id' => $line->id, 'approved_quantity' => $line->id === $lines[0]->id ? 4 : 2])->all(),
    ])->assertSessionHasNoErrors();

    $payload = editItemsPayload($order);
    $payload[0]['quantity'] = 10;
    $payload[0]['color'] = 'RAL 1015';
    $this->actingAs($this->admin)
        ->put(route('sales-orders.items.update', $order), ['lines_version' => $seen, 'items' => $payload])
        ->assertSessionHasErrors(['sales_order' => SalesOrderDecisionLock::LINES_CHANGED]);

    // Siguen 4 aprobadas y 6 retenidas: no 10 más 6.
    expect($order->fresh()->status)->toBe(SalesOrderStatus::Pending)
        ->and($order->items()->first()->quantity)->toBe(4)
        ->and(SalesOrder::query()->where('parent_sales_order_id', $order->id)->sole()->items()->first()->quantity)->toBe(6);
});

it('aprueba solo completo un pedido aprobado parcial que se editó y volvió a aprobación', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::PendingApproval);
    $lines = $order->items()->get();

    $this->actingAs($this->coordinator)->post(route('sales-orders.approve', $order), [
        'lines_version' => $order->linesVersion(),
        'is_partial' => true,
        'note' => 'Falta cupo',
        'items' => $lines->map(fn (SalesOrderItem $line): array => ['id' => $line->id, 'approved_quantity' => $line->id === $lines[0]->id ? 5 : 2])->all(),
    ])->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe(SalesOrderStatus::Pending)
        ->and($order->fresh()->is_partial_approval)->toBeTrue();

    $payload = editItemsPayload($order);
    $payload[0]['quantity'] = 8;
    $this->actingAs($this->coordinator)->put(route('sales-orders.items.update', $order), ['lines_version' => $order->linesVersion(), 'items' => $payload]);
    expect($order->fresh()->status)->toBe(SalesOrderStatus::PendingApproval)
        ->and($order->fresh()->is_partial_approval)->toBeFalse();

    // Sin aprobación vigente, el detalle sigue enlazando el resto (la tarjeta «Aprobación» se muestra por él).
    $remainderId = SalesOrder::query()->where('parent_sales_order_id', $order->id)->value('id');
    $this->actingAs($this->coordinator)
        ->get(route('sales-orders.show', $order))
        ->assertInertia(fn (Assert $page) => $page
            ->where('can.approve', true)
            ->where('can.approvePartially', false)
            ->where('order.approval.approved_at', null)
            ->where('order.approval.remainder_id', $remainderId));

    $lines = $order->items()->get();
    $this->actingAs($this->coordinator)->post(route('sales-orders.approve', $order), [
        'lines_version' => $order->linesVersion(),
        'is_partial' => true,
        'note' => 'Otra vez parcial',
        'items' => $lines->map(fn (SalesOrderItem $line): array => ['id' => $line->id, 'approved_quantity' => 1])->all(),
    ])->assertSessionHasErrors(['items' => SalesOrderRemainderSplitter::ALREADY_SPLIT]);

    expect(SalesOrder::query()->where('parent_sales_order_id', $order->id)->count())->toBe(1);
});

it('no deja arrancar un pedido que volvió a aprobación mientras se cambiaba su estado', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::Pending);
    // El request de la planta lo vio «Pendiente»; antes del bloqueo, editar sus productos lo devolvió a «Por aprobar».
    $stale = SalesOrder::query()->findOrFail($order->id);
    DB::table('sales_orders')->where('id', $order->id)->update(['status' => SalesOrderStatus::PendingApproval->value]);

    expect(fn () => app(UpdateSalesOrderStatusAction::class)->execute($stale, $this->production, SalesOrderStatus::InProgress))
        ->toThrow(ValidationException::class, 'El pedido ya cambió de estado.');

    expect($order->fresh()->status)->toBe(SalesOrderStatus::PendingApproval);
});

it('rechaza una transición que dejó de valer con el pedido bloqueado', function () {
    $order = editItemsOrder($this->commercial, SalesOrderStatus::Pending);
    // Lo vio «Pendiente» y pide «En progreso»; antes del bloqueo, otra petición ya lo llevó a «Lista».
    $stale = SalesOrder::query()->findOrFail($order->id);
    DB::table('sales_orders')->where('id', $order->id)->update(['status' => SalesOrderStatus::Ready->value]);

    expect(fn () => app(UpdateSalesOrderStatusAction::class)->execute($stale, $this->production, SalesOrderStatus::InProgress))
        ->toThrow(ValidationException::class, 'El pedido ya cambió de estado.');

    expect($order->fresh()->status)->toBe(SalesOrderStatus::Ready);
});
