<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\Warehouse;
use App\Services\Inventory\RawMaterialKardexService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

uses(RefreshDatabase::class);

/**
 * La descarga del Kardex de una MP (`RawMaterialKardexExport`): los números de la pantalla, en una hoja para imprimir.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 20:00:00', 'UTC'));
    $this->rawMaterial = RawMaterial::factory()->create(['code' => 'R-5/S', 'tracks_inventory' => true]);
    $this->lot = InventoryBatch::factory()->create([
        'raw_material_id' => $this->rawMaterial->id,
        'warehouse_id' => Warehouse::factory()->factory()->create()->id,
        'initial_quantity' => '1000',
        'remaining_quantity' => '0',
        'unit_price' => '1000.5',
        'lot_number' => 'MP-2026-0042',
    ]);
});

function exportMovement(string $type, string $date, string $quantity, ?string $notes = null): InventoryMovement
{
    return InventoryMovement::factory()->create([
        'raw_material_id' => test()->rawMaterial->id,
        'warehouse_id' => test()->lot->warehouse_id,
        'batch_id' => test()->lot->id,
        'type' => $type,
        'quantity' => $quantity,
        'cost_price' => '1000.5',
        'movement_date' => $date,
        'notes' => $notes,
    ]);
}

/**
 * @param  array<string, string>  $query
 */
function downloadKardex(array $query = []): TestResponse
{
    return test()->get(route('raw-materials.kardex.export-excel', ['raw_material' => test()->rawMaterial, ...$query]));
}

function kardexSheet(TestResponse $response): Worksheet
{
    return IOFactory::load($response->assertOk()->baseResponse->getFile()->getPathname())->getActiveSheet();
}

it('downloads the numbers of the screen as numbers and the texts as text', function (): void {
    $user = actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    exportMovement('entry', '2026-08-01', '100');
    exportMovement('exit', '2026-10-05', '12.5', '=1+1');
    exportMovement('entry', '2026-10-06', '2.25', 'Conteo físico');

    $response = downloadKardex();
    $sheet = kardexSheet($response);

    // «/» en el código rompería la descarga.
    expect($response->headers->get('content-disposition'))->toContain('kardex-R-5-S-2026-08-20-a-2026-11-20.xlsx')
        ->and($sheet->getTitle())->toBe('Kardex')
        ->and($sheet->getCell('B4')->getValue())->toBe('R-5/S')
        ->and($sheet->getCell('B7')->getValue())->toBe('20/08/2026 a 20/11/2026')
        ->and($sheet->getCell('B8')->getValue())->toBe("20/11/2026 15:00 · {$user->name}")
        // Resumen: saldo inicial, entradas, salidas y saldo final.
        ->and($sheet->rangeToArray('G5:H8', formatData: false))->toEqual([
            [100, 100050], [2.25, 2251.125], [12.5, 12506.25], [89.75, 89794.875],
        ])
        ->and($sheet->rangeToArray('A11:N11')[0])->toBe([
            'Fecha', 'Tipo', 'Documento', 'Bodega', 'Lote', 'Proveedor o motivo', 'Cantidad', 'Costo unit.', 'Valor',
            'Cantidad', 'Costo unit.', 'Valor', 'Cantidad', 'Valor',
        ])
        ->and($sheet->rangeToArray('G12:N15', formatData: false))->toEqual([
            [null, null, null, null, null, null, 100, 100050],
            [null, null, null, 12.5, 1000.5, 12506.25, 87.5, 87543.75],
            [2.25, 1000.5, 2251.125, null, null, null, 89.75, 89794.875],
            [2.25, null, 2251.125, 12.5, null, 12506.25, 89.75, 89794.875],
        ])
        ->and($sheet->getCell('A13')->getFormattedValue())->toBe('05/10/2026')
        ->and($sheet->getCell('J13')->getDataType())->toBe(DataType::TYPE_NUMERIC)
        ->and($sheet->getCell('B13')->getValue())->toBe('Ajuste')
        ->and($sheet->getCell('E13')->getValue())->toBe('MP-2026-0042')
        // Texto, no una fórmula.
        ->and($sheet->getCell('F13')->getValue())->toBe('=1+1')
        ->and($sheet->getCell('F13')->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($sheet->getCell('A15')->getValue())->toBe('Totales y saldo final');
});

it('prints on letter landscape, one page wide, with the table header on every page', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    exportMovement('entry', '2026-10-01', '100');

    $sheet = kardexSheet(downloadKardex());
    $setup = $sheet->getPageSetup();

    expect($setup->getPaperSize())->toBe(PageSetup::PAPERSIZE_LETTER)
        ->and($setup->getOrientation())->toBe(PageSetup::ORIENTATION_LANDSCAPE)
        ->and($setup->getFitToWidth())->toBe(1)
        ->and($setup->getFitToHeight())->toBe(0)
        ->and($setup->getRowsToRepeatAtTop())->toBe([10, 11])
        ->and($setup->getPrintArea())->toBe('A1:N14');
});

it('includes every movement of the range, beyond a page of the screen', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $count = RawMaterialKardexService::PER_PAGE + 5;
    foreach (range(1, $count) as $ignored) {
        exportMovement('entry', '2026-10-01', '1');
    }

    $sheet = kardexSheet(downloadKardex());

    // Encabezado hasta la 11, saldo inicial en la 12 y totales después del último movimiento.
    expect($sheet->getHighestRow())->toBe(13 + $count)
        ->and($sheet->getCell('M'.(12 + $count))->getValue())->toEqual($count)
        ->and($sheet->getCell('G'.(13 + $count))->getValue())->toEqual($count);
});

it('exports a range without movements', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    exportMovement('entry', '2026-01-01', '100');

    $sheet = kardexSheet(downloadKardex());

    expect($sheet->getHighestRow())->toBe(13)
        ->and($sheet->getCell('M12')->getValue())->toEqual(100)
        ->and($sheet->getCell('M13')->getValue())->toEqual(100);
});

it('has no cost columns without costs.view', function (): void {
    $this->actingAs(userWithPermissions([Permission::RawMaterialsView, Permission::InventoryMovementsView]));
    exportMovement('entry', '2026-10-01', '100');
    exportMovement('exit', '2026-10-02', '40');

    $sheet = kardexSheet(downloadKardex());

    expect($sheet->getHighestColumn())->toBe('I')
        ->and($sheet->rangeToArray('G10:I14', formatData: false))->toEqual([
            ['Entrada', 'Salida', 'Saldo'],
            [null, null, 0],
            [100, null, 100],
            [null, 40, 60],
            [100, 40, 60],
        ])
        // Ni el costo unitario ni un valor en ninguna celda.
        ->and(collect($sheet->toArray(formatData: false))->flatten())
        ->not->toContain('Valor')
        ->not->toContain(1000.5)
        ->not->toContain(100050);
});

it('requires both permissions', function (array $permissions): void {
    $this->actingAs(userWithPermissions($permissions));

    downloadKardex()->assertForbidden();
})->with([
    'sin ver movimientos' => [[Permission::RawMaterialsView, Permission::CostsView]],
    'sin ver materias primas' => [[Permission::InventoryMovementsView, Permission::CostsView]],
]);

it('rejects an inverted range', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    downloadKardex(['kardex_from' => '2026-10-10', 'kardex_to' => '2026-10-01'])->assertSessionHasErrors('kardex_to');
});

// Excel no tiene fechas anteriores a 1900: escrita a mano en la URL, la descarga respondía con un error 500.
it('rejects dates before 2000', function (array $query, string $errorKey): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    downloadKardex($query)->assertSessionHasErrors($errorKey);
})->with([
    'fecha inicial' => [['kardex_from' => '1899-12-31'], 'kardex_from'],
    'solo la fecha final' => [['kardex_to' => '1899-12-31'], 'kardex_to'],
]);
