<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\RawMaterialFamily;
use App\Models\Warehouse;
use App\Services\Inventory\RawMaterialKardexService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

/**
 * Inventario valorizado de MP a una fecha (`RawMaterialValuationService`): pantalla y Excel.
 *
 * El escenario: dos lotes de RESINA-1 a distinto costo (2.000 el 1 de noviembre, 1.500 después de la salida del 10) y uno
 * de TARRO-1 (500). ACIDO-1 se agotó el 5 de noviembre.
 */
beforeEach(function (): void {
    // 20 de noviembre a las 8 p. m. en la planta: en UTC ya es 21.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 01:00:00', 'UTC'));
    $this->warehouse = Warehouse::factory()->factory()->create();
    $this->resins = RawMaterialFamily::factory()->create(['name' => 'RESINA']);

    $this->resin = valuationMaterial('RESINA-1', $this->resins);
    $this->can = valuationMaterial('TARRO-1');
    $this->acid = valuationMaterial('ACIDO-1');

    $cheap = valuationLot($this->resin, '2026-11-01', '100', '10');
    valuationLot($this->resin, '2026-11-01', '50', '20');
    valuationExit($cheap, '2026-11-10', '50');
    valuationLot($this->can, '2026-11-15', '5', '100');
    valuationExit(valuationLot($this->acid, '2026-11-01', '8', '1000'), '2026-11-05', '8');
});

function valuationMaterial(string $code, ?RawMaterialFamily $family = null): RawMaterial
{
    return RawMaterial::factory()->create([
        'code' => $code,
        'tracks_inventory' => true,
        'category_id' => RawMaterialCategory::factory()->create(['family_id' => $family?->id ?? RawMaterialFamily::factory()])->id,
    ]);
}

function valuationLot(RawMaterial $rawMaterial, string $date, string $quantity, string $price): InventoryBatch
{
    $lot = InventoryBatch::factory()->create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => test()->warehouse->id,
        'initial_quantity' => $quantity,
        'remaining_quantity' => $quantity,
        'unit_price' => $price,
        'entry_date' => $date,
    ]);
    valuationMovement($lot, 'entry', $date, $quantity);

    return $lot;
}

function valuationExit(InventoryBatch $lot, string $date, string $quantity): void
{
    valuationMovement($lot, 'exit', $date, $quantity);
    $lot->update(['remaining_quantity' => bcsub((string) $lot->remaining_quantity, $quantity, 4)]);
}

function valuationMovement(InventoryBatch $lot, string $type, string $date, string $quantity): void
{
    InventoryMovement::factory()->create([
        'raw_material_id' => $lot->raw_material_id,
        'warehouse_id' => $lot->warehouse_id,
        'batch_id' => $lot->id,
        'type' => $type,
        'quantity' => $quantity,
        'cost_price' => $lot->unit_price,
        'movement_date' => $date,
    ]);
}

it('values today what is left of each lot, from the most to the least valuable', function (): void {
    actingAsRole(SystemRole::Admin);

    $this->get(route('raw-material-valuation.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Inventory/RawMaterials/Valuation')
        // El día de la planta, no el de UTC.
        ->where('valuation.date', '2026-11-20')
        ->where('valuation.total', '2000.0000')
        ->where('valuation.count', 2)
        ->has('valuation.rows.data', 2)
        ->where('valuation.rows.data.0.code', 'RESINA-1')
        ->where('valuation.rows.data.0.family', 'RESINA')
        ->where('valuation.rows.data.0.quantity', '100.0000')
        ->where('valuation.rows.data.0.unit_cost', '15.0000')
        ->where('valuation.rows.data.0.value', '1500.0000')
        ->where('valuation.rows.data.0.share', '75.0000')
        ->where('valuation.rows.data.1.code', 'TARRO-1')
        ->where('valuation.rows.data.1.share', '25.0000'));

    // Lo mismo que queda en los lotes (el valor del inventario del dashboard).
    expect((float) InventoryBatch::query()->selectRaw('SUM(remaining_quantity * unit_price) as total')->value('total'))->toBe(2000.0);
});

it('values a past day with the movements up to that day, included', function (string $date, string $total, array $codes): void {
    actingAsRole(SystemRole::Admin);

    $this->get(route('raw-material-valuation.index', ['date' => $date]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('valuation.total', $total)
        ->where('valuation.count', count($codes))
        ->where('valuation.rows.data', fn ($rows) => collect($rows)->pluck('code')->all() === $codes));
})->with([
    'antes de todo' => ['2026-10-31', '0.0000', []],
    'con el ácido todavía en bodega' => ['2026-11-04', '10000.0000', ['ACIDO-1', 'RESINA-1']],
    'el día antes de la salida' => ['2026-11-09', '2000.0000', ['RESINA-1']],
    'el día de la salida' => ['2026-11-10', '1500.0000', ['RESINA-1']],
]);

it('matches the closing balance of the kardex on any day', function (string $date): void {
    actingAsRole(SystemRole::Admin);
    $kardex = app(RawMaterialKardexService::class)->complete($this->resin, '2026-10-01', $date, true)['summary']['closing'];

    $this->get(route('raw-material-valuation.index', ['date' => $date, 'search' => 'resina-1']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('valuation.rows.data.0.quantity', $kardex['quantity'])
            ->where('valuation.rows.data.0.value', $kardex['value']));
})->with(['2026-11-01', '2026-11-10', '2026-11-20']);

// Una salida con fecha pasada se valida contra lo que el lote tiene hoy, no contra lo que tenía ese día.
it('keeps a raw material whose lots cancel out in quantity but not in value', function (): void {
    actingAsRole(SystemRole::Admin);
    $material = valuationMaterial('CRUCE-1');
    $cheap = valuationLot($material, '2026-11-12', '50', '10');
    valuationLot($material, '2026-11-01', '50', '20');
    valuationExit($cheap, '2026-11-10', '50');
    $kardex = app(RawMaterialKardexService::class)->complete($material, '2026-10-01', '2026-11-10', true)['summary']['closing'];

    expect($kardex)->toBe(['quantity' => '0.0000', 'value' => '500.0000']);
    $this->get(route('raw-material-valuation.index', ['date' => '2026-11-10']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('valuation.total', '2000.0000')
            ->where('valuation.count', 2)
            ->where('valuation.rows.data.1.code', 'CRUCE-1')
            ->where('valuation.rows.data.1.quantity', $kardex['quantity'])
            ->where('valuation.rows.data.1.unit_cost', null)
            ->where('valuation.rows.data.1.value', $kardex['value']));

    $response = $this->get(route('raw-material-valuation.export-excel', ['date' => '2026-11-10']))->assertOk();
    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();

    expect($sheet->rangeToArray('E12:H12', formatData: false)[0])->toEqual([0, null, 500, 0.25]);
});

it('ignores movements without a lot, which never entered the stock', function (): void {
    actingAsRole(SystemRole::Admin);
    InventoryMovement::factory()->create([
        'raw_material_id' => $this->can->id, 'warehouse_id' => $this->warehouse->id, 'batch_id' => null,
        'type' => 'exit', 'quantity' => '3', 'cost_price' => '100', 'movement_date' => '2026-11-16',
    ]);

    $this->get(route('raw-material-valuation.index'))
        ->assertInertia(fn (Assert $page) => $page->where('valuation.total', '2000.0000'));
});

it('filters by family and keeps the share of the whole inventory', function (): void {
    actingAsRole(SystemRole::Admin);

    $this->get(route('raw-material-valuation.index', ['family' => $this->resins->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('valuation.total', '1500.0000')
            ->where('valuation.count', 1)
            ->where('valuation.share', '75.0000')
            ->where('valuation.rows.data.0.share', '75.0000'));
});

it('rejects a future day and one that Excel cannot hold', function (string $routeName, string $date): void {
    actingAsRole(SystemRole::Admin);

    $this->get(route($routeName, ['date' => $date]))->assertSessionHasErrors('date');
})->with(['raw-material-valuation.index', 'raw-material-valuation.export-excel'])->with(['2026-11-21', '1899-12-31']);

it('requires seeing both costs and raw materials', function (array $permissions, int $status): void {
    $this->actingAs(userWithPermissions($permissions));

    $this->get(route('raw-material-valuation.index'))->assertStatus($status);
    $this->get(route('raw-material-valuation.export-excel'))->assertStatus($status);
})->with([
    'los dos' => [[Permission::CostsView, Permission::RawMaterialsView], 200],
    'solo costos' => [[Permission::CostsView], 403],
    'solo materias primas' => [[Permission::RawMaterialsView], 403],
]);

it('downloads every row and the total, as numbers, beyond a page of the screen', function (): void {
    actingAsRole(SystemRole::Admin);
    foreach (range(1, 20) as $number) {
        valuationLot(valuationMaterial("EXTRA-{$number}"), '2026-11-15', '1', '1');
    }

    $response = $this->get(route('raw-material-valuation.export-excel'))->assertOk();
    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();

    // Encabezado en la 10, 22 MP y el total en la 33.
    expect($response->headers->get('content-disposition'))->toContain('inventario-valorizado-mp-2026-11-20.xlsx')
        ->and($sheet->getHighestRow())->toBe(33)
        ->and($sheet->getCell('B4')->getValue())->toBe('20/11/2026')
        ->and($sheet->getCell('B5')->getValue())->toBe('Todas')
        ->and($sheet->rangeToArray('A10:H10')[0])->toBe([
            'Código', 'Familia', 'Categoría', 'Unidad', 'Existencia', 'Costo unit.', 'Valor', '% del total',
        ])
        ->and($sheet->getCell('A11')->getValue())->toBe('RESINA-1')
        ->and($sheet->rangeToArray('E11:H11', formatData: false)[0])->toEqual([100, 15, 1500, 0.742574])
        ->and($sheet->getCell('A33')->getValue())->toBe('Total: 22 materias primas')
        ->and($sheet->rangeToArray('G33:H33', formatData: false)[0])->toEqual([2020, 1])
        ->and($sheet->getAutoFilter()->getRange())->toBe('A10:H32');
});

it('says in the file that the total is only of what was filtered', function (): void {
    actingAsRole(SystemRole::Admin);

    $response = $this->get(route('raw-material-valuation.export-excel', ['family' => $this->resins->id, 'search' => 'resina']))->assertOk();
    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();

    expect($sheet->getCell('B5')->getValue())->toBe('Familia RESINA · Búsqueda «resina»')
        // Lo filtrado es el 75 % de los 2.000 de todo el inventario.
        ->and($sheet->rangeToArray('G11:H12', formatData: false))->toEqual([[1500, 0.75], [1500, 0.75]]);
});

it('downloads a day without stock', function (): void {
    actingAsRole(SystemRole::Admin);

    $response = $this->get(route('raw-material-valuation.export-excel', ['date' => '2026-10-31']))->assertOk();
    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();

    expect($sheet->getHighestRow())->toBe(11)
        ->and($sheet->getCell('G11')->getValue())->toEqual(0);
});
