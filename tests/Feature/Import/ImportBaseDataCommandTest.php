<?php

declare(strict_types=1);

use App\Enums\AlertType;
use App\Enums\RawMaterialType;
use App\Models\Alert;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\RawMaterialFamily;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\BaseDataImporter;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Activitylog\Models\Activity;

// Carga inicial de datos reales desde la plantilla canónica (`php artisan import:base-data`).

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create(['email' => 'carga@pintech.test']);
    $this->factory = Warehouse::factory()->factory()->create();
    UnitOfMeasure::factory()->create(['code' => 'kg']);
    UnitOfMeasure::factory()->create(['code' => 'u']);
});

/**
 * Escribe una plantilla canónica con las filas dadas por hoja; las hojas que no se den van solo con encabezados.
 *
 * @param  array<string, list<list<string>>>  $rows
 * @param  array<string, list<string>>  $extraColumns  columnas opcionales por hoja (`BaseDataImporter::OPTIONAL_COLUMNS`)
 */
function canonicalTemplate(array $rows, array $extraColumns = []): string
{
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);

    foreach (BaseDataImporter::SHEETS as $title => $columns) {
        $columns = [...$columns, ...($extraColumns[$title] ?? [])];
        $sheet = $book->createSheet()->setTitle($title);
        $sheet->fromArray([$columns, ...($rows[$title] ?? [])], null, 'A1', true);
    }

    $path = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
    (new Xlsx($book))->save($path);

    return $path;
}

/** @return array<string, list<list<string>>> */
function fullTemplateRows(): array
{
    return [
        'Familias' => [['ADITIVO', ''], ['ENVASE Y EMPAQUE', '']],
        'Categorias' => [
            ['SECANTE', 'ADITIVO', 'chemical'],
            ['ENVASES METALICOS', 'ENVASE Y EMPAQUE', 'container'],
            ['AGUA', 'ADITIVO', 'chemical'],
        ],
        'Proveedores' => [['QUIMICA COSMOS', 'Razón social sin verificar'], ['ENVMETALPLAST', '']],
        'Materias primas' => [
            ['ABS - 10', 'ADITIVO', 'SECANTE', 'kg', '0', '90', 'SI', '', 'SI'],
            ['ENV-MET-GTD', 'ENVASE Y EMPAQUE', 'ENVASES METALICOS', 'u', '0', '90', 'SI', ''],
            ['AGUA', 'ADITIVO', 'AGUA', 'kg', '0', '90', 'NO', '1000'],
        ],
        'Lotes iniciales' => [
            ['ABS - 10', '41.8615', '14950', '2025-01-01', '', 'QUIMICA COSMOS'],
            ['ABS - 10', '10', '15200', '2026-10-01', '2027-06-01', ''],
            ['ENV-MET-GTD', '2197', '5000', '2026-07-01', '', 'ENVMETALPLAST'],
        ],
    ];
}

function importTemplate(string $path, array $options = []): PendingCommand
{
    return test()->artisan('import:base-data', ['file' => $path, '--user' => 'carga@pintech.test', ...$options]);
}

it('carga familias, categorías, proveedores, materias primas y lotes como entradas reales', function () {
    importTemplate(canonicalTemplate(fullTemplateRows()))->assertSuccessful();

    $secante = RawMaterialCategory::query()->where('name', 'SECANTE')->sole();
    $material = RawMaterial::query()->where('code', 'ABS - 10')->sole();
    $batches = InventoryBatch::query()->where('raw_material_id', $material->id)->orderBy('entry_date')->get();

    expect(RawMaterialFamily::query()->count())->toBe(2)
        ->and($secante->family->name)->toBe('ADITIVO')
        ->and(RawMaterialCategory::query()->where('name', 'ENVASES METALICOS')->sole()->type)->toBe(RawMaterialType::Container)
        ->and(Supplier::query()->where('name', 'QUIMICA COSMOS')->sole()->notes)->toBe('Razón social sin verificar')
        // Dos lotes de la misma MP, cada uno con su fecha, precio y proveedor.
        ->and($batches)->toHaveCount(2)
        ->and($batches[0]->remaining_quantity)->toBe('41.8615')
        ->and($batches[0]->unit_price)->toBe('14950.0000')
        ->and($batches[0]->entry_date->toDateString())->toBe('2025-01-01')
        ->and($batches[0]->supplier->name)->toBe('QUIMICA COSMOS')
        ->and($batches[0]->lot_number)->toStartWith('MP-')
        ->and($batches[1]->expiry_date->toDateString())->toBe('2027-06-01')
        ->and($batches[1]->supplier_id)->toBeNull()
        ->and(InventoryBatch::query()->pluck('warehouse_id')->unique()->all())->toBe([$this->factory->id])
        ->and(InventoryMovement::query()->where('notes', BaseDataImporter::BATCH_NOTE)->count())->toBe(3)
        ->and($material->is_controlled_substance)->toBeTrue()
        ->and(RawMaterial::query()->where('code', 'ENV-MET-GTD')->sole()->is_controlled_substance)->toBeFalse()
        // Sin control de inventario: sin lotes y con su precio de referencia a mano.
        ->and(RawMaterial::query()->where('code', 'AGUA')->sole()->current_price)->toBe('1000.0000')
        ->and(Activity::query()->where('subject_type', RawMaterial::class)->where('subject_id', $material->id)->value('causer_id'))
        ->toBe($this->user->id);
});

it('en simulación no guarda nada', function () {
    importTemplate(canonicalTemplate(fullTemplateRows()), ['--dry-run' => true])
        ->expectsOutputToContain('Simulación correcta')
        ->assertSuccessful();

    expect(RawMaterialFamily::query()->count())->toBe(0)
        ->and(RawMaterial::query()->count())->toBe(0)
        ->and(InventoryBatch::query()->count())->toBe(0);
});

it('con un error no guarda nada y dice hoja y fila', function () {
    $rows = fullTemplateRows();
    $rows['Lotes iniciales'][] = ['ABS - 99', '5', '1000', '2026-10-01', '', ''];
    $rows['Lotes iniciales'][] = ['ENV-MET-GTD', '-3', '5000', '2026-10-01', '', ''];

    importTemplate(canonicalTemplate($rows))
        ->expectsOutputToContain('Lotes iniciales, fila 5: La materia prima no existe')
        ->expectsOutputToContain('Lotes iniciales, fila 6:')
        ->expectsOutputToContain('no se guardó nada')
        ->assertFailed();

    expect(RawMaterialFamily::query()->count())->toBe(0)
        ->and(InventoryBatch::query()->count())->toBe(0);
});

it('se puede volver a correr: no duplica nada ni carga lotes a una MP que ya tiene', function () {
    $path = canonicalTemplate(fullTemplateRows());
    importTemplate($path)->assertSuccessful();

    importTemplate($path)->assertSuccessful();

    expect(RawMaterialFamily::query()->count())->toBe(2)
        ->and(RawMaterialCategory::query()->count())->toBe(3)
        ->and(Supplier::query()->count())->toBe(2)
        ->and(RawMaterial::query()->count())->toBe(3)
        ->and(InventoryBatch::query()->count())->toBe(3);
});

it('rechaza lotes de una MP sin control de inventario y precios a mano en una que sí controla', function () {
    $rows = fullTemplateRows();
    $rows['Materias primas'][0][7] = '500';
    $rows['Lotes iniciales'][] = ['AGUA', '10', '1000', '2026-10-01', '', ''];

    importTemplate(canonicalTemplate($rows))
        ->expectsOutputToContain('Materias primas, fila 2:')
        ->expectsOutputToContain('La materia prima no controla inventario: no lleva lotes.')
        ->assertFailed();
});

it('exige una sola fábrica activa para los lotes', function () {
    Warehouse::factory()->factory()->create();

    importTemplate(canonicalTemplate(fullTemplateRows()))
        ->expectsOutputToContain('Debe haber exactamente una bodega de tipo fábrica activa')
        ->assertFailed();
});

it('falla si falta una hoja o el usuario no existe', function () {
    $book = new Spreadsheet;
    $path = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
    (new Xlsx($book))->save($path);

    importTemplate($path)->expectsOutputToContain('Falta la hoja «Familias».')->assertFailed();
    $this->artisan('import:base-data', ['file' => $path, '--user' => 'nadie@pintech.test'])->assertFailed();
});

it('carga el mismo nombre de categoría en dos familias y la MP la elige por familia y nombre', function () {
    $rows = fullTemplateRows();
    $rows['Familias'][] = ['RESINA', ''];
    $rows['Familias'][] = ['SOLVENTE', ''];
    $rows['Categorias'][] = ['BASE AGUA', 'RESINA', 'chemical'];
    $rows['Categorias'][] = ['BASE AGUA', 'SOLVENTE', 'chemical'];
    $rows['Materias primas'][] = ['ABA - 5', 'SOLVENTE', 'BASE AGUA', 'kg', '0', '90', 'SI', ''];

    importTemplate(canonicalTemplate($rows))->assertSuccessful();

    expect(RawMaterialCategory::query()->where('name', 'BASE AGUA')->count())->toBe(2)
        ->and(RawMaterial::query()->where('code', 'ABA - 5')->sole()->category->family->name)->toBe('SOLVENTE');
});

it('carga la tolerancia de consumo de cada familia si la plantilla trae la columna, y vacía como el general', function () {
    $rows = fullTemplateRows();
    $rows['Familias'] = [['ADITIVO', '', ''], ['ENVASE Y EMPAQUE', '', ''], ['RESINA', '', '10']];

    importTemplate(canonicalTemplate($rows, ['Familias' => ['tolerancia_consumo']]))->assertSuccessful();

    expect(RawMaterialFamily::query()->where('name', 'RESINA')->sole()->consumption_tolerance_percentage)->toBe('10.00')
        ->and(RawMaterialFamily::query()->where('name', 'ADITIVO')->sole()->consumption_tolerance_percentage)->toBeNull();
});

it('rechaza una tolerancia de familia fuera de rango', function () {
    $rows = fullTemplateRows();
    $rows['Familias'] = [['ADITIVO', '', '150'], ['ENVASE Y EMPAQUE', '', '']];

    importTemplate(canonicalTemplate($rows, ['Familias' => ['tolerancia_consumo']]))
        ->expectsOutputToContain('Familias, fila 2')
        ->assertFailed();

    expect(RawMaterialFamily::query()->count())->toBe(0);
});

it('acepta precio de referencia 0 en una MP sin control de inventario, como la pantalla, pero no vacío', function () {
    $rows = fullTemplateRows();
    $rows['Materias primas'][2] = ['AGUA', 'ADITIVO', 'AGUA', 'kg', '0', '90', 'NO', ''];

    importTemplate(canonicalTemplate($rows))
        ->expectsOutputToContain('Materias primas, fila 4:')
        ->assertFailed();

    expect(RawMaterial::query()->count())->toBe(0);

    $rows['Materias primas'][2][7] = '0';

    importTemplate(canonicalTemplate($rows))->assertSuccessful();

    expect(RawMaterial::query()->where('code', 'AGUA')->sole()->current_price)->toBe('0.0000');
});

it('rechaza una tolerancia con formato de porcentaje de Excel en vez de cargar 0,1 %', function () {
    $rows = fullTemplateRows();
    $rows['Familias'] = [['ADITIVO', '', ''], ['ENVASE Y EMPAQUE', '', '']];
    $path = canonicalTemplate($rows, ['Familias' => ['tolerancia_consumo']]);

    // Quien escribe «10%» en Excel deja 0,1 en la celda, con formato de porcentaje.
    $book = IOFactory::load($path);
    $sheet = $book->getSheetByName('Familias');
    $sheet->setCellValue('C2', 0.1);
    $sheet->getStyle('C2')->getNumberFormat()->setFormatCode('0%');
    (new Xlsx($book))->save($path);

    importTemplate($path)
        ->expectsOutputToContain('Familias, fila 2: Trae «10%» con formato de porcentaje')
        ->assertFailed();

    expect(RawMaterialFamily::query()->count())->toBe(0);
});

it('avisa del stock bajo de una MP que llega sin lotes', function () {
    $rows = fullTemplateRows();
    $rows['Materias primas'][] = ['S-8', 'ADITIVO', 'SECANTE', 'kg', '180', '90', 'SI', ''];

    importTemplate(canonicalTemplate($rows))->assertSuccessful();

    $material = RawMaterial::query()->where('code', 'S-8')->sole();
    expect(Alert::query()->where('type', AlertType::LowStock)->where('is_resolved', false)->pluck('raw_material_id')->all())
        ->toBe([$material->id])
        // Una plantilla sin la columna `precio_referencia` sigue cargando.
        ->and($material->current_price)->toBeNull();
});

it('rechaza un precio de referencia en una MP que no controla inventario', function () {
    $rows = fullTemplateRows();
    $rows['Materias primas'] = [['AGUA', 'ADITIVO', 'AGUA', 'kg', '0', '90', 'NO', '1000', '', '500']];
    $rows['Lotes iniciales'] = [];

    importTemplate(canonicalTemplate($rows, ['Materias primas' => ['precio_referencia']]))
        ->expectsOutputToContain('Materias primas, fila 2')
        ->assertFailed();
});
