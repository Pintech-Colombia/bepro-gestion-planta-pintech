<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Import\BaseDataImporter;
use App\Services\Inventory\RawMaterialKardexService;
use App\Services\Inventory\RawMaterialMonthlyMovementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

uses(RefreshDatabase::class);

// El movimiento de MP de un mes en Excel, para contabilidad (`RawMaterialMonthlyMovementService`).

beforeEach(function (): void {
    // 30 de noviembre a las 8 p. m. en la planta: en UTC ya es diciembre.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 01:00:00', 'UTC'));
    $this->warehouse = Warehouse::factory()->factory()->create();
});

function monthlyMaterial(string $code, array $attributes = []): RawMaterial
{
    return RawMaterial::factory()->create(['code' => $code, 'tracks_inventory' => true, 'is_active' => true, ...$attributes]);
}

/** Un lote con la entrada que lo creó. */
function monthlyLot(RawMaterial $material, string $date, string $quantity, string $price = '1000', ?Supplier $supplier = null): InventoryBatch
{
    $lot = InventoryBatch::factory()->create([
        'raw_material_id' => $material->id,
        'warehouse_id' => test()->warehouse->id,
        'entry_date' => $date,
        'initial_quantity' => '1000',
        'remaining_quantity' => '1000',
        'unit_price' => $price,
        'supplier_id' => $supplier?->id,
    ]);
    monthlyMovement($lot, 'entry', $date, $quantity);

    return $lot;
}

function monthlyMovement(InventoryBatch $lot, string $type, string $date, string $quantity): InventoryMovement
{
    return InventoryMovement::factory()->create([
        'raw_material_id' => $lot->raw_material_id,
        'warehouse_id' => $lot->warehouse_id,
        'batch_id' => $lot->id,
        'type' => $type,
        'quantity' => $quantity,
        'cost_price' => $lot->unit_price,
        'movement_date' => $date,
    ]);
}

function monthlyWorkbook(string $month = '2026-11'): Spreadsheet
{
    $response = test()->get(route('inventory-movements.monthly.export-excel', ['month' => $month]))->assertOk();
    expect($response->headers->get('content-disposition'))->toContain("movimiento-mp-{$month}.xlsx");

    return IOFactory::load($response->baseResponse->getFile()->getPathname());
}

it('lists only the materials that moved, with their exits already added up', function (): void {
    actingAsRole(SystemRole::Admin);
    $supplier = Supplier::factory()->create(['name' => 'PROVEEDOR UNO']);
    $resin = monthlyMaterial('S-10');
    $old = monthlyLot($resin, '2026-10-31', '38.66');
    $new = monthlyLot($resin, '2026-11-30', '20', '1500.5', $supplier);
    monthlyMovement($old, 'exit', '2026-11-01', '0.45');
    monthlyMovement($new, 'exit', '2026-11-30', '4.0001');
    // Devolución a un lote que ya existía: ajuste, no compra.
    monthlyMovement($old, 'entry', '2026-11-15', '0.05');
    // Fuera del mes: entra en el saldo inicial, o no cuenta.
    $solvent = monthlyLot(monthlyMaterial('S-2', ['is_active' => false]), '2026-09-01', '10');
    monthlyMovement($solvent, 'exit', '2026-10-31', '3');
    monthlyMovement($solvent, 'exit', '2026-11-10', '7');
    monthlyLot(monthlyMaterial('QUIETA'), '2026-10-01', '99');
    // Sin control de inventario: consume sin lote y no tiene saldo que cuadrar.
    InventoryMovement::factory()->exit()->create([
        'raw_material_id' => monthlyMaterial('AGUA', ['tracks_inventory' => false])->id,
        'batch_id' => null,
        'movement_date' => '2026-11-10',
    ]);

    $workbook = monthlyWorkbook();
    $summary = $workbook->getSheetByName('Movimiento');
    $purchases = $workbook->getSheetByName('Compras');

    expect($summary->rangeToArray('A11:H11')[0])->toBe([
        'Código', 'Familia', 'Unidad', 'Saldo inicial', 'Compras', 'Ajustes (+)', 'Salidas', 'Saldo final',
    ])
        // Orden natural, y solo las que se movieron.
        ->and($summary->getHighestRow())->toBe(13)
        ->and(array_column($summary->rangeToArray('A12:A13'), 0))->toBe(['S-2', 'S-10'])
        ->and($summary->rangeToArray('D12:H12', formatData: false)[0])->toEqual([7, 0, 0, 7, 0])
        ->and($summary->getCell('E12')->getFormattedValue())->toBe('–')
        ->and($summary->rangeToArray('D13:H13', formatData: false)[0])->toEqual([38.66, 20, 0.05, 4.4501, 54.2599])
        ->and($summary->getCell('B4')->getValue())->toBe('Noviembre 2026 · 01/11/2026 a 30/11/2026 · el mes no ha terminado')
        ->and($purchases->getHighestRow())->toBe(9)
        ->and($purchases->getCell('A9')->getFormattedValue())->toBe('30/11/2026')
        ->and($purchases->rangeToArray('B9:D9')[0])->toBe(['S-10', 'PROVEEDOR UNO', $new->lot_number])
        ->and($purchases->rangeToArray('F9:H9', formatData: false)[0])->toEqual([20, 1500.5, 30010]);
});

it('counts the opening load as stock that was already there, not as a purchase', function (): void {
    $material = monthlyMaterial('S-1');
    $loaded = monthlyLot($material, '2026-11-20', '35');
    monthlyLot(monthlyMaterial('S-2'), '2026-11-20', '8');
    InventoryMovement::query()->update(['notes' => BaseDataImporter::BATCH_NOTE]);
    monthlyMovement($loaded, 'exit', '2026-11-25', '5');

    $month = app(RawMaterialMonthlyMovementService::class)->forMonth('2026-11', true);

    // S-2 solo tiene la carga: no se movió.
    expect($month['purchases'])->toBe([])
        ->and(array_column($month['rows'], 'code'))->toBe(['S-1'])
        ->and(array_slice(array_values($month['rows'][0]), 3))->toEqual([35, 0, 0, 5, 30]);
});

it('closes with the same balance as the kardex of the material', function (): void {
    $material = monthlyMaterial('S-1');
    $lot = monthlyLot($material, '2026-10-10', '100.1234');
    monthlyMovement($lot, 'exit', '2026-11-05', '33.3333');
    monthlyMovement($lot, 'entry', '2026-11-06', '0.0001');

    $row = app(RawMaterialMonthlyMovementService::class)->forMonth('2026-11', false)['rows'][0];
    $kardex = app(RawMaterialKardexService::class)->complete($material, '2026-11-01', '2026-11-30', false)['summary'];

    expect($row['opening'])->toBe($kardex['opening']['quantity'])
        ->and($row['exits'])->toBe($kardex['exits']['quantity'])
        ->and($row['closing'])->toBe($kardex['closing']['quantity'])->toBe('66.7902');
});

it('hides the purchase prices from who cannot see costs', function (): void {
    actingAsRole(SystemRole::Production);
    monthlyLot(monthlyMaterial('S-1'), '2026-11-02', '10', '98765');

    $workbook = monthlyWorkbook();

    expect($workbook->getSheetByName('Compras')->getHighestColumn(8))->toBe('F');
    foreach ($workbook->getAllSheets() as $sheet) {
        expect(json_encode($sheet->toArray(formatData: false)))->not->toContain('98765')->not->toContain('987650');
    }
});

it('requires seeing the movements and a month that already started', function (): void {
    $export = fn (array $query = []) => test()->get(route('inventory-movements.monthly.export-excel', $query));

    actingAsRole(SystemRole::Admin);
    // Sin mes, el último cerrado.
    expect($export()->assertOk()->headers->get('content-disposition'))->toContain('movimiento-mp-2026-10.xlsx');
    $export(['month' => '2026-12'])->assertSessionHasErrors('month');
    $export(['month' => '2026-13'])->assertSessionHasErrors('month');
    $export(['month' => ['2026-11']])->assertSessionHasErrors('month');
    // Un mes sin movimientos baja vacío.
    expect(monthlyWorkbook('2025-01')->getSheetByName('Movimiento')->getHighestRow())->toBe(11);

    // Lleva saldos: hacen falta los dos permisos, como en el Kardex.
    foreach ([Permission::RawMaterialsView, Permission::InventoryMovementsView] as $permission) {
        $this->actingAs(userWithPermissions([$permission]))
            ->get(route('inventory-movements.monthly.export-excel', ['month' => '2026-11']))
            ->assertForbidden();
    }
});

it('offers the last twelve months, from the current one in the plant', function (string $now, string $first, string $second, string $last): void {
    $this->travelTo(CarbonImmutable::parse($now, 'America/Bogota'));
    actingAsRole(SystemRole::Admin);

    $this->get(route('inventory-movements.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('monthOptions', 12)
        ->where('monthOptions.0.label', $first)
        ->where('monthOptions.1.label', $second)
        ->where('monthOptions.11.label', $last)
        ->where('can.exportMonth', true));

    actingAsRole(SystemRole::Operator);
    $this->get(route('inventory-movements.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('can.exportMonth', false));
})->with([
    'fin de noviembre' => ['2026-11-30 20:00', 'Noviembre 2026', 'Octubre 2026', 'Diciembre 2025'],
    'año nuevo' => ['2027-01-01 08:00', 'Enero 2027', 'Diciembre 2026', 'Febrero 2026'],
]);
