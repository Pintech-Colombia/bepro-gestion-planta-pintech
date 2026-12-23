<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\ProductionOrder;
use App\Models\RawMaterial;
use App\Models\ShrinkWrap;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Inventory\RawMaterialKardexService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/**
 * Pestaña «Kardex» de la ficha de una MP (`RawMaterialKardexService`): los movimientos con su saldo, el resumen del
 * rango y quién ve los costos.
 */
beforeEach(function (): void {
    // 20 de noviembre de 2026, a media tarde en Bogotá: el rango por defecto es del 20 de agosto al 20 de noviembre.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 20:00:00', 'UTC'));
    $this->warehouse = Warehouse::factory()->factory()->create(['name' => 'Planta']);
    $this->rawMaterial = RawMaterial::factory()->create(['tracks_inventory' => true]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function kardexLot(string $price = '1000', array $attributes = []): InventoryBatch
{
    return InventoryBatch::factory()->create([
        'raw_material_id' => test()->rawMaterial->id,
        'warehouse_id' => test()->warehouse->id,
        'initial_quantity' => '1000',
        'remaining_quantity' => '0',
        'unit_price' => $price,
        ...$attributes,
    ]);
}

/**
 * Un movimiento de la MP de la prueba, al costo de su lote.
 *
 * @param  array<string, mixed>  $attributes
 */
function kardexMovement(string $type, string $date, string $quantity, ?InventoryBatch $lot, array $attributes = []): InventoryMovement
{
    return InventoryMovement::factory()->create([
        'raw_material_id' => test()->rawMaterial->id,
        'warehouse_id' => test()->warehouse->id,
        'batch_id' => $lot?->id,
        'type' => $type,
        'quantity' => $quantity,
        'cost_price' => $lot->unit_price ?? '1000',
        'movement_date' => $date,
        'notes' => null,
        ...$attributes,
    ]);
}

/**
 * La ficha con la pestaña abierta.
 *
 * @param  array<string, mixed>  $query
 */
function kardexUrl(array $query = []): string
{
    return route('raw-materials.show', ['raw_material' => test()->rawMaterial, 'batches' => 'kardex', ...$query]);
}

it('shows the opening balance, the balance after each movement and the totals of the range', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $old = kardexLot('1000');
    $new = kardexLot('2000.5');
    kardexMovement('entry', '2026-08-01', '100', $old);
    kardexMovement('exit', '2026-08-19', '30', $old);     // un día antes del rango
    kardexMovement('entry', '2026-08-20', '50', $new);    // el primer día del rango
    kardexMovement('exit', '2026-11-20', '70', $old);     // el último

    $this->get(kardexUrl())
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('batchesTab', 'kardex')
            ->where('can.viewKardex', true)
            ->where('kardex.from', '2026-08-20')
            ->where('kardex.to', '2026-11-20')
            ->where('kardex.summary.opening', ['quantity' => '70.0000', 'value' => '70000.0000'])
            ->where('kardex.summary.entries', ['quantity' => '50.0000', 'value' => '100025.0000'])
            ->where('kardex.summary.exits', ['quantity' => '70.0000', 'value' => '70000.0000'])
            // Hasta hoy, el saldo final es lo que queda: 50 del lote nuevo a 2000,5.
            ->where('kardex.summary.closing', ['quantity' => '50.0000', 'value' => '100025.0000'])
            ->has('kardex.movements.data', 2)
            ->where('kardex.movements.data.0.balance', '120.0000')
            ->where('kardex.movements.data.0.balance_value', '170025.0000')
            ->where('kardex.movements.data.0.unit_cost', '2000.5000')
            ->where('kardex.movements.data.0.value', '100025.0000')
            ->where('kardex.movements.data.1.balance', '50.0000')
            ->where('kardex.movements.data.1.balance_value', '100025.0000'));
});

it('orders by date and then by id, with a backdated entry in its place', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $lot = kardexLot();
    $first = kardexMovement('entry', '2026-10-01', '100', $lot);
    $sameDayA = kardexMovement('exit', '2026-10-10', '10', $lot);
    $sameDayB = kardexMovement('exit', '2026-10-10', '20', $lot);
    $backdated = kardexMovement('entry', '2026-10-05', '5', kardexLot());

    $this->get(kardexUrl())->assertInertia(fn (Assert $page) => $page
        ->where('kardex.movements.data', fn ($rows): bool => collect($rows)->pluck('balance', 'id')->all() === [
            $first->id => '100.0000',
            $backdated->id => '105.0000',
            $sameDayA->id => '95.0000',
            $sameDayB->id => '75.0000',
        ]));
});

it('continues the balance on the second page, also when the cut falls within a day', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    // 0,3333 × 0,3333: el valor tiene 8 decimales y redondearlo en cada fila desviaría el saldo.
    $lot = kardexLot('0.3333');
    kardexMovement('entry', '2026-08-01', '100', $lot);
    foreach (range(1, RawMaterialKardexService::PER_PAGE + 2) as $ignored) {
        kardexMovement('exit', '2026-10-10', '0.3333', $lot);
    }

    $this->get(kardexUrl(['kardex_page' => 2]))->assertInertia(fn (Assert $page) => $page
        ->has('kardex.movements.data', 2)
        ->where('kardex.movements.total', 52)
        // 100 − 51 × 0,3333 y 100 − 52 × 0,3333.
        ->where('kardex.movements.data.0.balance', '83.0017')
        ->where('kardex.movements.data.1.balance', '82.6684')
        // 33,33 − 52 × 0,11108889 = 27,55337772.
        ->where('kardex.movements.data.1.balance_value', '27.5534')
        // El resumen es de todo el rango, no de la página.
        ->where('kardex.summary.exits.quantity', '17.3316')
        ->where('kardex.summary.closing', ['quantity' => '82.6684', 'value' => '27.5534']));
});

it('leaves out movements without a lot', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    // De cuando la MP no controlaba inventario: antes del rango y dentro de él.
    kardexMovement('exit', '2026-08-01', '40', null);
    kardexMovement('exit', '2026-10-01', '40', null);
    kardexMovement('entry', '2026-10-02', '100', kardexLot());

    $this->get(kardexUrl())->assertInertia(fn (Assert $page) => $page
        ->has('kardex.movements.data', 1)
        ->where('kardex.summary.opening.quantity', '0.0000')
        ->where('kardex.summary.closing.quantity', '100.0000'));
});

it('names each movement by its origin', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $supplier = Supplier::factory()->create(['name' => 'Resinas del Sur']);
    $lot = kardexLot('1000', ['supplier_id' => $supplier->id, 'lot_number' => 'MP-2026-0042']);
    $order = ProductionOrder::factory()->create(['order_number' => 'OP-2026-0077']);
    $shrinkWrap = ShrinkWrap::factory()->create();

    $created = kardexMovement('entry', '2026-10-01', '100', $lot, ['notes' => 'Carga inicial de inventario']);
    $added = kardexMovement('entry', '2026-10-02', '2', $lot, ['notes' => 'Conteo físico']);
    $removed = kardexMovement('exit', '2026-10-03', '1', $lot, ['notes' => 'Derrame']);
    kardexMovement('exit', '2026-10-04', '10', $lot, ['production_order_id' => $order->id, 'notes' => 'Nota del sistema']);
    kardexMovement('exit', '2026-10-05', '5', $lot, ['shrink_wrap_id' => $shrinkWrap->id, 'notes' => 'Nota del sistema']);

    $this->get(kardexUrl())->assertInertia(fn (Assert $page) => $page
        ->where('kardex.movements.data.0.warehouse', 'Planta')
        ->where('kardex.movements.data.0.lot_number', 'MP-2026-0042')
        ->where('kardex.movements.data', fn ($rows): bool => collect($rows)
            ->map(fn (array $row): array => [$row['kind_label'], $row['document'], $row['detail']])
            ->all() === [
                ['Entrada de lote', "Movimiento #{$created->id}", 'Resinas del Sur · Carga inicial de inventario'],
                ['Ajuste', "Movimiento #{$added->id}", 'Conteo físico'],
                ['Ajuste', "Movimiento #{$removed->id}", 'Derrame'],
                ['Consumo', 'OP-2026-0077', null],
                ['Consumo', "Termoencogido #{$shrinkWrap->id}", null],
            ]));
});

it('resolves the date range', function (array $query, string $from, string $to): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->get(kardexUrl($query))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('kardex.from', $from)
            ->where('kardex.to', $to));
})->with([
    'las dos fechas' => [['kardex_from' => '2026-01-01', 'kardex_to' => '2026-01-31'], '2026-01-01', '2026-01-31'],
    'final futuro: hasta hoy' => [['kardex_from' => '2026-11-01', 'kardex_to' => '2026-11-30'], '2026-11-01', '2026-11-20'],
    'todo futuro: hoy' => [['kardex_from' => '2027-01-01', 'kardex_to' => '2027-01-31'], '2026-11-20', '2026-11-20'],
    'solo un final viejo: 3 meses antes de él' => [['kardex_to' => '2026-05-31'], '2026-02-28', '2026-05-31'],
    'solo el inicio' => [['kardex_from' => '2026-01-01'], '2026-01-01', '2026-11-20'],
]);

it('keeps the opening and closing balance when the range has no movements', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    kardexMovement('entry', '2026-03-01', '100', kardexLot());

    $this->get(kardexUrl())->assertInertia(fn (Assert $page) => $page
        ->where('kardex.movements.data', [])
        ->where('kardex.summary.opening.quantity', '100.0000')
        ->where('kardex.summary.closing', ['quantity' => '100.0000', 'value' => '100000.0000']));
});

it('rejects invalid kardex parameters', function (array $query, string $errorKey): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->get(kardexUrl($query))->assertSessionHasErrors($errorKey);
})->with([
    'fecha que no existe' => [['kardex_from' => '2026-02-30'], 'kardex_from'],
    'rango al revés' => [['kardex_from' => '2026-10-10', 'kardex_to' => '2026-10-01'], 'kardex_to'],
    'página cero' => [['kardex_page' => 0], 'kardex_page'],
]);

it('does not send costs without costs.view', function (): void {
    $this->actingAs(userWithPermissions([Permission::RawMaterialsView, Permission::InventoryMovementsView]));
    kardexMovement('entry', '2026-10-01', '100', kardexLot());

    $this->get(kardexUrl())
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('kardex.summary.closing', ['quantity' => '100.0000'])
            ->where('kardex.movements.data.0.balance', '100.0000')
            ->missing('kardex.movements.data.0.unit_cost')
            ->missing('kardex.movements.data.0.value')
            ->missing('kardex.movements.data.0.balance_value'));
});

it('sends no kardex without inventory_movements.view or with another tab open', function (): void {
    $this->actingAs(userWithPermissions([Permission::RawMaterialsView]));
    $this->get(kardexUrl())
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('kardex', null)->where('can.viewKardex', false));

    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $this->get(kardexUrl(['batches' => 'active']))
        ->assertInertia(fn (Assert $page) => $page->where('kardex', null)->where('can.viewKardex', true));
});
