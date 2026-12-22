<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\ProductionOrder;
use App\Models\RawMaterial;
use App\Models\ShrinkWrap;
use App\Models\Supplier;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/**
 * Pestañas «Precios» y «Consumo» de la ficha de una MP (`RawMaterialAnalysisService`): el precio de cada lote del año
 * (solo con `costs.view`) y el consumo de OP y termoencogido contra las entradas.
 */
beforeEach(function (): void {
    // 20 de noviembre de 2026, a media tarde en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 20:00:00', 'UTC'));
    $this->warehouse = Warehouse::factory()->factory()->create();
    $this->rawMaterial = RawMaterial::factory()->create(['tracks_inventory' => true]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function analysisLot(string $date, string $price, string $quantity = '100', string $supplier = 'Resinas del Sur', array $attributes = []): InventoryBatch
{
    return InventoryBatch::factory()->create([
        'raw_material_id' => test()->rawMaterial->id,
        'warehouse_id' => test()->warehouse->id,
        'supplier_id' => Supplier::query()->firstOrCreate(['name' => $supplier])->id,
        'initial_quantity' => $quantity,
        'remaining_quantity' => '0',
        'unit_price' => $price,
        'entry_date' => $date,
        ...$attributes,
    ]);
}

/**
 * Un movimiento de la MP de la prueba: consumo de una OP, de un termoencogido, un ajuste manual o una entrada.
 */
function analysisMovement(string $kind, string $date, string $quantity): InventoryMovement
{
    $factory = InventoryMovement::factory();

    return ($kind === 'entry' ? $factory->entry() : $factory->exit())->create([
        'raw_material_id' => test()->rawMaterial->id,
        'warehouse_id' => test()->warehouse->id,
        'batch_id' => null,
        'production_order_id' => $kind === 'op'
            ? (ProductionOrder::query()->where('order_number', 'OP-2026-0077')->value('id')
                ?? ProductionOrder::factory()->create(['order_number' => 'OP-2026-0077'])->id)
            : null,
        'shrink_wrap_id' => $kind === 'shrink' ? ShrinkWrap::factory()->create()->id : null,
        'quantity' => $quantity,
        'movement_date' => $date,
    ]);
}

it('shows the price of each lot of the last year, the last change and the cheapest and priciest', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    analysisLot('2025-10-15', '1000');                       // fuera del año: no entra
    analysisLot('2026-02-10', '2000', '100', 'Resinas del Sur');
    analysisLot('2026-06-01', '3000', '300', 'Químicos Andinos');
    analysisLot('2026-11-05', '2400', '100', 'Resinas del Sur');

    $this->get(route('raw-materials.show', $this->rawMaterial))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('analysis.prices.lots', 3)
            ->where('analysis.prices.lots.0.entry_date', '2026-02-10')
            ->where('analysis.prices.last.unit_price', '2400.0000')
            // 2400 contra 3000: -20 %.
            ->where('analysis.prices.last.change', '-20.0')
            // (100 × 2000 + 300 × 3000 + 100 × 2400) ÷ 500 = 2680.
            ->where('analysis.prices.weighted_average', '2680.0000')
            ->where('analysis.prices.cheapest.supplier', 'Resinas del Sur')
            ->where('analysis.prices.cheapest.unit_price', '2000.0000')
            ->where('analysis.prices.priciest.supplier', 'Químicos Andinos'));
});

it('does not send lot prices without costs.view', function (): void {
    // Producción ve materias primas, pero no costos.
    actingAsRole(SystemRole::Production, ['email_verified_at' => now()]);
    analysisLot('2026-11-05', '2400');

    $this->get(route('raw-materials.show', $this->rawMaterial))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('analysis.prices')
            ->has('analysis.consumption'));
});

it('counts OP and shrink wrap exits as consumption, not manual adjustments, against entries', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    analysisMovement('op', '2026-11-17', '30');          // lunes 16 a domingo 22
    analysisMovement('shrink', '2026-11-18', '5');
    analysisMovement('adjustment', '2026-11-19', '999');  // ajuste manual: no es consumo
    analysisLot('2026-11-19', '2000', '200');            // lote recibido: entrada
    analysisMovement('entry', '2026-11-19', '50');        // corrección manual: no es una compra

    $this->get(route('raw-materials.show', $this->rawMaterial))
        ->assertInertia(fn (Assert $page) => $page
            ->has('analysis.consumption.weeks', 12)
            ->where('analysis.consumption.weeks.11', ['period' => '2026-11-16', 'consumed' => '35.00', 'received' => '200.00'])
            ->where('analysis.consumption.months.11', ['period' => '2026-11', 'consumed' => '35.00', 'received' => '200.00'])
            ->where('analysis.consumption.last.quantity', '5.0000')
            ->where('analysis.consumption.last.is_shrink_wrap', true));
});

it('averages the consumption of the last 3 complete months and computes the coverage days', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    // Noviembre (en curso) no entra al promedio.
    analysisMovement('op', '2026-08-20', '90');
    analysisMovement('op', '2026-09-20', '60');
    analysisMovement('op', '2026-10-20', '30');
    analysisMovement('op', '2026-11-10', '10');
    // Existencia de hoy: 120.
    analysisLot('2026-11-01', '2000', '200', 'Resinas del Sur', ['remaining_quantity' => '120']);

    $this->get(route('raw-materials.show', $this->rawMaterial))
        ->assertInertia(fn (Assert $page) => $page
            // El historial empieza el 20 de agosto: agosto no está completo. Septiembre y octubre: (60 + 30) ÷ 2 = 45.
            ->where('analysis.consumption.monthly_average', '45.00')
            // Últimos 90 días (23 de agosto a hoy): 60 + 30 + 10 = 100 → 1,11 al día; 120 ÷ 1,11 ≈ 108 días.
            ->where('analysis.consumption.coverage_days', 108)
            ->where('analysis.consumption.last.production_order.order_number', 'OP-2026-0077'));
});

it('leaves the coverage empty without inventory control or without recent consumption', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->get(route('raw-materials.show', $this->rawMaterial))
        ->assertInertia(fn (Assert $page) => $page
            ->where('analysis.consumption.coverage_days', null)
            ->where('analysis.consumption.last', null));

    $this->rawMaterial->update(['tracks_inventory' => false]);
    analysisMovement('op', '2026-11-10', '10');

    $this->get(route('raw-materials.show', $this->rawMaterial))
        ->assertInertia(fn (Assert $page) => $page
            ->where('analysis.consumption.coverage_days', null)
            ->where('analysis.consumption.months.11.consumed', '10.00'));
});

it('needs 14 days of history to show the coverage', function (string $historyStart, ?int $coverageDays): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    analysisLot($historyStart, '2000', '114', 'Resinas del Sur', ['remaining_quantity' => '100']);
    analysisMovement('op', $historyStart, '14');

    $this->get(route('raw-materials.show', $this->rawMaterial))
        ->assertInertia(fn (Assert $page) => $page->where('analysis.consumption.coverage_days', $coverageDays));
})->with([
    '13 días' => ['2026-11-08', null],
    // 14 en 14 días = 1 al día: 100 alcanza para 100 días.
    '14 días' => ['2026-11-07', 100],
]);

it('needs a complete month of history to show the monthly average', function (string $historyStart, ?string $average): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    analysisMovement('op', $historyStart, '30');

    $this->get(route('raw-materials.show', $this->rawMaterial))
        ->assertInertia(fn (Assert $page) => $page->where('analysis.consumption.monthly_average', $average));
})->with([
    'octubre sin su primer día' => ['2026-10-02', null],
    'octubre completo' => ['2026-10-01', '30.00'],
]);

it('accepts the prices and consumption tabs in the url', function (string $tab): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->get(route('raw-materials.show', ['raw_material' => $this->rawMaterial, 'batches' => $tab]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('batchesTab', $tab));
})->with(['prices', 'consumption']);
