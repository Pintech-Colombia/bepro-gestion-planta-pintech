<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\RawMaterial;
use App\Models\Supplier;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

uses(RefreshDatabase::class);

// Existencias de MP por lote en Excel, para contar la bodega (`RawMaterialStockService::countRows()`).

beforeEach(function (): void {
    // 20 de noviembre a las 8 p. m. en la planta: en UTC ya es 21.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 01:00:00', 'UTC'));
    $this->warehouse = Warehouse::factory()->factory()->create();
});

function stockMaterial(string $code, array $attributes = []): RawMaterial
{
    return RawMaterial::factory()->create(['code' => $code, 'tracks_inventory' => true, 'is_active' => true, ...$attributes]);
}

function stockLot(RawMaterial $material, string $number, string $date, string $remaining, ?Supplier $supplier = null): InventoryBatch
{
    return InventoryBatch::factory()->create([
        'raw_material_id' => $material->id,
        'warehouse_id' => test()->warehouse->id,
        'lot_number' => $number,
        'entry_date' => $date,
        'expiry_date' => null,
        'initial_quantity' => '100',
        'remaining_quantity' => $remaining,
        'unit_price' => '98765',
        'supplier_id' => $supplier?->id,
    ]);
}

function stockSheet(array $filters = []): Worksheet
{
    $response = test()->get(route('raw-materials.stock.export-excel', $filters))->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('existencias-mp-por-lote-2026-11-20.xlsx');

    return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
}

it('lists what is left in each lot, oldest first, and the materials without stock', function (): void {
    actingAsRole(SystemRole::Production);
    $resin = stockMaterial('S-10');
    $supplier = Supplier::factory()->create(['name' => 'PROVEEDOR UNO']);
    stockLot($resin, 'MP-2026-0003', '2026-11-10', '20.5');
    stockLot($resin, 'MP-2026-0001', '2026-10-01', '99.1234', $supplier);
    stockLot($resin, 'MP-2026-0002', '2026-10-05', '0');
    stockMaterial('S-2');
    stockMaterial('AGUA', ['tracks_inventory' => false]);
    stockMaterial('VIEJA', ['is_active' => false]);

    $sheet = stockSheet();

    expect($sheet->rangeToArray('A9:J9')[0])->toBe([
        'Código', 'Familia', 'Lote', 'Entrada', 'Vencimiento', 'Proveedor', 'Unidad', 'Sistema', 'Contado', 'Diferencia',
    ])
        ->and($sheet->getHighestRow())->toBe(12)
        // Orden natural: S-2 antes de S-10.
        ->and(array_column($sheet->rangeToArray('A10:A12'), 0))->toBe(['S-2', 'S-10', 'S-10'])
        ->and(array_column($sheet->rangeToArray('C10:C12'), 0))->toBe([null, 'MP-2026-0001', 'MP-2026-0003'])
        ->and($sheet->getCell('D11')->getFormattedValue())->toBe('01/10/2026')
        ->and($sheet->getCell('F11')->getValue())->toBe('PROVEEDOR UNO')
        ->and(array_column($sheet->rangeToArray('H10:H12', formatData: false), 0))->toEqual([0, 99.1234, 20.5])
        ->and($sheet->getCell('I11')->getValue())->toBeNull();

    // Lo que se anota en «Contado» da la diferencia.
    $sheet->setCellValue('I11', 90);
    expect($sheet->getCell('J11')->getCalculatedValue())->toEqual(-9.1234)
        ->and($sheet->getCell('J12')->getCalculatedValue())->toBe('');
});

it('never carries costs, not even for who can see them', function (): void {
    actingAsRole(SystemRole::Admin);
    stockLot(stockMaterial('S-1'), 'MP-2026-0001', '2026-10-01', '10');

    expect(json_encode(stockSheet()->toArray(formatData: false)))->not->toContain('98765');
});

it('respects the filters of the listing and says so', function (): void {
    actingAsRole(SystemRole::Admin);
    stockLot(stockMaterial('RESINA-1'), 'MP-2026-0001', '2026-10-01', '10');
    stockLot(stockMaterial('SOLVENTE-1'), 'MP-2026-0002', '2026-10-01', '10');

    $sheet = stockSheet(['search' => 'resina', 'status' => 'active']);

    expect($sheet->getHighestRow())->toBe(10)
        ->and($sheet->getCell('A10')->getValue())->toBe('RESINA-1')
        ->and($sheet->getCell('B5')->getValue())->toBe('Activas · Búsqueda «resina»');
});

it('downloads an empty sheet and requires seeing raw materials', function (): void {
    actingAsRole(SystemRole::Admin);
    expect(stockSheet()->getHighestRow())->toBe(9);

    $this->actingAs(userWithPermissions([Permission::InventoryMovementsView]))
        ->get(route('raw-materials.stock.export-excel'))
        ->assertForbidden();
});
