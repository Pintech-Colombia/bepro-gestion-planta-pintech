<?php

declare(strict_types=1);

use App\Actions\Production\UpdateProductionOrderAction;
use App\Enums\ProductionOrderStatus;
use App\Enums\SystemRole;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderDetail;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

/*
 * Editar una orden pendiente: todo lo del formulario de crear menos el producto. Es la misma orden (número y lote), y el
 * plan se vuelve a armar con la regla de crear. Desde que se inicia no se edita.
 */

beforeEach(function () {
    $this->user = actingAsRole(SystemRole::Admin);

    $this->factory = Warehouse::create(['name' => 'Planta Cali', 'city' => 'Cali', 'type' => 'factory', 'is_active' => true]);
    $gallon = UnitOfMeasure::create(['code' => 'GAL', 'name' => 'Galón', 'symbol' => 'gal', 'to_liter_conversion' => 3.785]);
    $this->kilogram = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogramo', 'symbol' => 'kg', 'to_kg_conversion' => 1]);

    $this->product = Product::create([
        'name' => 'Esmalte Edición',
        'category_id' => ProductCategory::create(['name' => 'General'])->id,
        'unit_of_measure_id' => $gallon->id,
        'current_cost' => 10,
        'cif_percentage' => 0,
        'current_price' => 10,
        'price_threshold' => 0,
    ]);
    $this->gallonVariant = ProductVariant::create([
        'product_id' => $this->product->id, 'code' => 'ED-1G', 'unit_of_measure_id' => $gallon->id,
        'presentation_value' => 1, 'presentation_label' => 'Galón', 'is_active' => true,
    ]);
    $this->bucketVariant = ProductVariant::create([
        'product_id' => $this->product->id, 'code' => 'ED-5G', 'unit_of_measure_id' => $gallon->id,
        'presentation_value' => 5, 'presentation_label' => 'Cuñete', 'is_active' => true,
    ]);

    $this->resin = editMaterial('S-3');
    $this->pigment = editMaterial('S-4');

    // La real usa S-3; la de simulación, S-4. El error del caso: crear la orden con la de simulación.
    $this->real = Formula::create(['product_id' => $this->product->id, 'version' => 1, 'is_active' => true, 'created_by' => $this->user->id]);
    FormulaDetail::create(['formula_id' => $this->real->id, 'raw_material_id' => $this->resin->id, 'quantity' => 2, 'unit_of_measure_id' => $this->kilogram->id, 'step_order' => 1]);
    $this->simulation = Formula::create(['product_id' => $this->product->id, 'version' => 2, 'is_active' => true, 'created_by' => $this->user->id]);
    FormulaDetail::create(['formula_id' => $this->simulation->id, 'raw_material_id' => $this->pigment->id, 'quantity' => 1, 'unit_of_measure_id' => $this->kilogram->id, 'step_order' => 1]);
});

function editMaterial(string $code): RawMaterial
{
    $material = RawMaterial::create(['code' => $code, 'unit_of_measure_id' => test()->kilogram->id, 'current_price' => 1000]);

    InventoryBatch::create([
        'raw_material_id' => $material->id,
        'warehouse_id' => test()->factory->id,
        'initial_quantity' => 100,
        'remaining_quantity' => 100,
        'unit_price' => 500,
        'entry_date' => now(),
    ]);

    return $material;
}

/** La orden creada por el flujo real, con la fórmula de simulación y 10 galones en galones. */
function editPendingOrder(): ProductionOrder
{
    test()->post(route('production-orders.store'), [
        'product_id' => test()->product->id,
        'formula_id' => test()->simulation->id,
        'warehouse_id' => test()->factory->id,
        'quantity' => '10',
        'planned_date' => plantToday(),
        'packaging' => [['product_variant_id' => test()->gallonVariant->id, 'planned_units' => 10]],
    ])->assertSessionHasNoErrors();

    return ProductionOrder::query()->sole();
}

/** @return array<string, mixed> */
function editPayload(ProductionOrder $order, array $overrides = []): array
{
    return [
        'formula_id' => $order->formula_id,
        'warehouse_id' => $order->warehouse_id,
        'quantity' => (string) $order->quantity,
        'planned_date' => $order->planned_date->format('Y-m-d'),
        'notes' => $order->notes,
        'color' => $order->color,
        'packaging' => $order->packagingPlans->map(fn ($plan) => [
            'product_variant_id' => $plan->product_variant_id,
            'planned_units' => (string) $plan->planned_units,
        ])->all(),
        'seen_updated_at' => $order->updated_at?->toJSON(),
        ...$overrides,
    ];
}

it('corrects the formula and the quantity of a pending order and plans it again with the same number and lot', function () {
    $order = editPendingOrder();
    [$number, $lot] = [$order->order_number, $order->lot_number];

    $this->put(route('production-orders.update', $order), editPayload($order, [
        'formula_id' => $this->real->id,
        'quantity' => '12',
        'packaging' => [['product_variant_id' => $this->gallonVariant->id, 'planned_units' => 12]],
    ]))->assertSessionHasNoErrors()->assertRedirect(route('production-orders.show', $order));

    $order->refresh();
    expect($order->formula_id)->toBe($this->real->id)
        ->and($order->quantity)->toBe('12.0000')
        ->and($order->order_number)->toBe($number)
        ->and($order->lot_number)->toBe($lot)
        ->and($order->status)->toBe(ProductionOrderStatus::Pending);

    // Solo las líneas de la fórmula real: 2 kg × 12 gal de S-3, a 500 el kilo del lote.
    $details = ProductionOrderDetail::query()->where('production_order_id', $order->id)->get();
    expect($details)->toHaveCount(1)
        ->and($details->first()->raw_material_id)->toBe($this->resin->id)
        ->and($details->first()->planned_quantity)->toBe('24.0000')
        ->and($details->first()->unit_cost)->toBe('500.0000');

    // Queda en la auditoría de la orden: qué fórmula y qué cantidad cambiaron.
    $change = Activity::query()->where('subject_type', $order->getMorphClass())->where('subject_id', $order->id)->where('event', 'updated')->latest('id')->first();
    expect($change->properties['old'])->toMatchArray(['formula_id' => $this->simulation->id])
        ->and($change->properties['attributes'])->toMatchArray(['formula_id' => $this->real->id]);
});

it('keeps the packaging row of a presentation that stays, removes the one that leaves and adds the new one', function () {
    $order = editPendingOrder();
    $kept = $order->packagingPlans()->sole();

    $this->put(route('production-orders.update', $order), editPayload($order, [
        'packaging' => [
            ['product_variant_id' => $this->gallonVariant->id, 'planned_units' => 5],
            ['product_variant_id' => $this->bucketVariant->id, 'planned_units' => 1],
        ],
    ]))->assertSessionHasNoErrors();

    $plans = $order->packagingPlans()->orderBy('id')->get();
    expect($plans)->toHaveCount(2)
        ->and($plans->first()->id)->toBe($kept->id)
        ->and($plans->first()->planned_units)->toBe(5)
        ->and($plans->last()->product_variant_id)->toBe($this->bucketVariant->id);

    $this->put(route('production-orders.update', $order), editPayload($order->fresh(), [
        'packaging' => [['product_variant_id' => $this->bucketVariant->id, 'planned_units' => 2]],
    ]))->assertSessionHasNoErrors();

    expect($order->packagingPlans()->pluck('product_variant_id')->all())->toBe([$this->bucketVariant->id]);
});

it('saves nothing when the new plan lacks raw material until the shortage is accepted', function () {
    $order = editPendingOrder();

    // 2 kg × 60 gal = 120 kg de S-3; hay 100.
    $payload = editPayload($order, ['formula_id' => $this->real->id, 'quantity' => '60']);

    $this->from(route('production-orders.edit', $order))->put(route('production-orders.update', $order), $payload)
        ->assertRedirect(route('production-orders.edit', $order))
        ->assertInertiaFlash('stockShortages.0.code', 'S-3');

    expect($order->fresh()->formula_id)->toBe($this->simulation->id)
        ->and(ProductionOrderDetail::query()->where('production_order_id', $order->id)->sole()->raw_material_id)->toBe($this->pigment->id);

    $this->put(route('production-orders.update', $order), [...$payload, 'confirm_stock_shortage' => true])->assertSessionHasNoErrors();

    expect($order->fresh()->formula_id)->toBe($this->real->id);
});

it('plans again with the stock of the new warehouse when only the warehouse changes', function () {
    $order = editPendingOrder();
    expect($order->details()->sole()->unit_cost)->toBe('500.0000');
    $warehouse = fn (string $name): Warehouse => Warehouse::create(['name' => $name, 'city' => 'Neiva', 'type' => 'factory', 'is_active' => true]);
    [$stocked, $empty] = [$warehouse('Planta Neiva'), $warehouse('Planta vacía')];
    InventoryBatch::create([
        'raw_material_id' => $this->pigment->id,
        'warehouse_id' => $stocked->id,
        'initial_quantity' => 100,
        'remaining_quantity' => 100,
        'unit_price' => 800,
        'entry_date' => now(),
    ]);

    // Sin existencias allá: avisa y no guarda nada.
    $this->from(route('production-orders.edit', $order))
        ->put(route('production-orders.update', $order), editPayload($order, ['warehouse_id' => $empty->id]))
        ->assertInertiaFlash('stockShortages.0.code', 'S-4');
    expect($order->fresh()->warehouse_id)->toBe($this->factory->id);

    $this->put(route('production-orders.update', $order), editPayload($order, ['warehouse_id' => $stocked->id]))
        ->assertSessionHasNoErrors();

    // 1 kg × 10 gal de S-4, al precio del lote de la bodega nueva.
    expect($order->fresh()->warehouse_id)->toBe($stocked->id)
        ->and($order->details()->sole())
        ->planned_quantity->toBe('10.0000')
        ->unit_cost->toBe('800.0000')
        ->total_cost->toBe('8000.0000');
});

it('saves the date, color and notes without asking for the formula to be active when the plan does not change', function () {
    $order = editPendingOrder();
    $this->simulation->update(['is_active' => false]);

    $this->put(route('production-orders.update', $order), editPayload($order, [
        'planned_date' => now()->addDays(3)->toDateString(),
        'color' => 'RAL 3020',
        'notes' => 'Para el pedido de mañana',
    ]))->assertSessionHasNoErrors();

    expect($order->fresh())
        ->color->toBe('RAL 3020')
        ->notes->toBe('Para el pedido de mañana')
        ->formula_id->toBe($this->simulation->id);

    // Con otra cantidad sí se vuelve a calcular, y la fórmula inactiva ya no sirve: el mensaje dice por qué.
    $this->put(route('production-orders.update', $order), editPayload($order->fresh(), ['quantity' => '11']))
        ->assertSessionHasErrors(['formula_id' => 'La fórmula de la orden ya no está activa: elige otra para cambiar la cantidad o la bodega.']);
});

// Carrera: el formulario pasó la validación y alguien desactivó el producto o la bodega antes de guardar.
it('does not plan again if the product or the warehouse was deactivated while saving', function (string $deactivated, string $message) {
    $order = editPendingOrder();
    $payload = editPayload($order, ['quantity' => '12']);
    $this->{$deactivated}->newQuery()->whereKey($this->{$deactivated}->id)->update(['is_active' => false]);

    expect(fn () => app(UpdateProductionOrderAction::class)->execute($order, $payload, $this->user))
        ->toThrow(ValidationException::class, $message);

    expect($order->fresh()->quantity)->toBe('10.0000')
        ->and(ProductionOrderDetail::query()->where('production_order_id', $order->id)->sole()->planned_quantity)->toBe('10.0000');
})->with([
    'el producto' => ['product', 'El producto se desactivó mientras se guardaba la orden.'],
    'la bodega' => ['factory', 'La bodega se desactivó mientras se guardaba la orden.'],
]);

it('accepts the saved planned date even if it already passed', function () {
    $order = editPendingOrder();
    $order->forceFill(['planned_date' => now()->subDays(5)])->save();

    $this->put(route('production-orders.update', $order), editPayload($order->fresh(), ['notes' => 'Se corrió la fecha']))
        ->assertSessionHasNoErrors();

    $this->put(route('production-orders.update', $order), editPayload($order->fresh(), ['planned_date' => now()->subDays(2)->toDateString()]))
        ->assertSessionHasErrors('planned_date');
});

it('shows the edit form with the product fixed and the order as it is', function () {
    $order = editPendingOrder();

    $this->get(route('production-orders.edit', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Production/Orders/Edit')
            ->where('order.formula_id', (string) $this->simulation->id)
            ->where('order.lot_number', $order->lot_number)
            ->where('order.packaging.0.product_variant_id', (string) $this->gallonVariant->id)
            ->where('order.labels_printed', false)
            ->where('product.id', $this->product->id)
            ->has('product.formulas', 2));

    $this->get(route('production-orders.show', $order))
        ->assertInertia(fn (Assert $page) => $page->where('can.update', true));
});

it('sends an order that already started back to its detail with the reason, and someone who cannot create gets 403', function () {
    $order = editPendingOrder();
    $stale = editPayload($order, ['quantity' => '11']);
    $this->post(route('production-orders.start', $order))->assertSessionHasNoErrors();

    // La página de editar quedó abierta y alguien inició la orden: al guardar, el detalle con el motivo.
    $this->put(route('production-orders.update', $order), $stale)
        ->assertRedirect(route('production-orders.show', $order))
        ->assertInertiaFlash('error', "No se puede editar una orden en estado 'En progreso'.");
    expect($order->fresh()->quantity)->toBe('10.0000');

    $this->get(route('production-orders.edit', $order))
        ->assertRedirect(route('production-orders.show', $order))
        ->assertInertiaFlash('error', "No se puede editar una orden en estado 'En progreso'.");
    $this->get(route('production-orders.show', $order))
        ->assertInertia(fn (Assert $page) => $page->where('can.update', false));

    $pending = editPendingOrder2();
    actingAsRole(SystemRole::Operator);
    $this->put(route('production-orders.update', $pending), editPayload($pending, ['quantity' => '11']))->assertForbidden();
    $this->get(route('production-orders.edit', $pending))->assertForbidden();
});

it('does not overwrite a color changed from the detail while the edit form was open', function () {
    $order = editPendingOrder();
    $form = editPayload($order, ['notes' => 'Solo cambio la nota']);

    $this->travel(1)->seconds();
    $this->patch(route('production-orders.update-color', $order), ['color' => 'RAL 5015'])->assertSessionHasNoErrors();

    $this->put(route('production-orders.update', $order), $form)
        ->assertRedirect(route('production-orders.show', $order))
        ->assertInertiaFlash('error', 'La orden cambió mientras la editabas: abre Editar de nuevo para ver cómo quedó.');

    expect($order->fresh())->color->toBe('RAL 5015')->notes->toBeNull();
});

/** Otra orden pendiente, cuando ya hay una. */
function editPendingOrder2(): ProductionOrder
{
    test()->post(route('production-orders.store'), [
        'product_id' => test()->product->id,
        'formula_id' => test()->real->id,
        'warehouse_id' => test()->factory->id,
        'quantity' => '5',
        'planned_date' => plantToday(),
    ])->assertSessionHasNoErrors();

    return ProductionOrder::query()->latest('id')->first();
}

it('does not let a form opened before a packaging-only change overwrite it', function () {
    $order = editPendingOrder();
    $stale = editPayload($order, ['notes' => 'Formulario viejo']);

    $this->travel(1)->seconds();
    $this->put(route('production-orders.update', $order), editPayload($order, [
        'packaging' => [['product_variant_id' => $this->bucketVariant->id, 'planned_units' => 2]],
    ]))->assertSessionHasNoErrors();

    $this->put(route('production-orders.update', $order), $stale)
        ->assertInertiaFlash('error', 'La orden cambió mientras la editabas: abre Editar de nuevo para ver cómo quedó.');

    expect($order->packagingPlans()->sole()->product_variant_id)->toBe($this->bucketVariant->id);
});

it('warns about printed labels only when the removed presentation had them', function () {
    $order = editPendingOrder();
    $gallonPlan = $order->packagingPlans()->sole();
    $this->put(route('production-orders.update', $order), editPayload($order, [
        'packaging' => [
            ['product_variant_id' => $this->gallonVariant->id, 'planned_units' => 5],
            ['product_variant_id' => $this->bucketVariant->id, 'planned_units' => 1],
        ],
    ]))->assertSessionHasNoErrors();

    // Se imprimieron estampitas del galón, no del cuñete.
    activity('ordenes_produccion')->performedOn($order)->event('labels_printed')
        ->withProperties(['packaging_plan_id' => $gallonPlan->id])->log('Estampitas impresas');

    $order->refresh();
    $this->travel(1)->seconds();
    $this->put(route('production-orders.update', $order), editPayload($order, [
        'packaging' => [['product_variant_id' => $this->gallonVariant->id, 'planned_units' => 10]],
    ]))->assertInertiaFlash('success', 'Orden de producción actualizada.');

    $order->refresh();
    $this->travel(1)->seconds();
    $this->put(route('production-orders.update', $order), editPayload($order, [
        'packaging' => [['product_variant_id' => $this->bucketVariant->id, 'planned_units' => 2]],
    ]))->assertInertiaFlash('success', 'Orden de producción actualizada. Ya se habían impreso estampitas de la presentación que se quitó: esas no se usan.');
});
