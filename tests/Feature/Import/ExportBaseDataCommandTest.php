<?php

declare(strict_types=1);

use App\Enums\RawMaterialType;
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

// La plantilla canónica con las existencias de hoy (`php artisan export:base-data`), para cargar otra base vacía.

beforeEach(function () {
    Queue::fake();
    User::factory()->create(['email' => 'carga@pintech.test']);
    $this->factory = Warehouse::factory()->factory()->create();
    $this->kilo = UnitOfMeasure::factory()->create(['code' => 'kg']);

    $family = RawMaterialFamily::factory()->create([
        'name' => 'RESINA', 'description' => 'Resinas', 'consumption_tolerance_percentage' => '10', 'is_active' => true,
    ]);
    $this->category = RawMaterialCategory::factory()->create([
        'name' => 'EPOXI', 'family_id' => $family->id, 'type' => RawMaterialType::Chemical, 'is_active' => true,
    ]);
    // Inactivo, pero con un lote que todavía tiene saldo: sin él la plantilla no cargaría.
    $this->supplier = Supplier::factory()->create(['name' => 'PROVEEDOR UNO', 'notes' => 'Nota', 'is_active' => false]);
    Supplier::factory()->create(['name' => 'PROVEEDOR VIEJO', 'is_active' => false]);

    $this->resin = exportMaterial('R-5', ['minimum_stock' => '400', 'is_controlled_substance' => true]);
    exportLot($this->resin, '2026-11-01', '2000', '1600.1234', '11650.5', null);
    exportLot($this->resin, '2026-09-01', '1436.405', '1036.405', '11900', $this->supplier);
    exportLot($this->resin, '2026-08-01', '50', '0', '9999', $this->supplier);
    // Agotada: ningún lote con saldo lleva su último precio.
    $spent = exportMaterial('S-8', ['minimum_stock' => '180', 'current_price' => '8200.5']);
    exportLot($spent, '2026-08-01', '180', '0', '8200.5', $this->supplier);
    exportMaterial('AGUA', ['tracks_inventory' => false, 'current_price' => '0']);
    exportMaterial('VIEJA', ['is_active' => false]);
});

function exportMaterial(string $code, array $attributes = []): RawMaterial
{
    return RawMaterial::factory()->create([
        'code' => $code, 'category_id' => test()->category->id, 'unit_of_measure_id' => test()->kilo->id,
        'minimum_stock' => '0', 'alert_days_before_expiry' => 90, 'tracks_inventory' => true,
        'is_controlled_substance' => false, 'is_active' => true, ...$attributes,
    ]);
}

function exportLot(RawMaterial $material, string $date, string $initial, string $remaining, string $price, ?Supplier $supplier): void
{
    InventoryBatch::factory()->create([
        'raw_material_id' => $material->id, 'warehouse_id' => test()->factory->id, 'supplier_id' => $supplier?->id,
        'entry_date' => $date, 'expiry_date' => $supplier === null ? '2027-06-01' : null,
        'initial_quantity' => $initial, 'remaining_quantity' => $remaining, 'unit_price' => $price,
    ]);
}

/** @return array{path: string, rows: array<string, list<array<string, string>>>} */
function exportedRows(): array
{
    $path = sys_get_temp_dir().'/'.uniqid('export-', true).'.xlsx';
    test()->artisan('export:base-data', ['file' => $path])->assertSuccessful();

    return ['path' => $path, 'rows' => array_map(
        fn (array $rows): array => array_column($rows, 'data'),
        app(BaseDataImporter::class)->read($path),
    )];
}

it('writes what is left in each lot, and only what is in use', function () {
    ['rows' => $rows] = exportedRows();

    expect($rows['Lotes iniciales'])->toBe([
        ['codigo_mp' => 'R-5', 'cantidad' => '1036.405', 'precio' => '11900', 'fecha_entrada' => '2026-09-01', 'vencimiento' => '', 'proveedor' => 'PROVEEDOR UNO'],
        ['codigo_mp' => 'R-5', 'cantidad' => '1600.1234', 'precio' => '11650.5', 'fecha_entrada' => '2026-11-01', 'vencimiento' => '2027-06-01', 'proveedor' => ''],
    ])
        ->and(array_column($rows['Materias primas'], 'codigo'))->toBe(['AGUA', 'R-5', 'S-8'])
        ->and(array_column($rows['Materias primas'], 'precio_referencia', 'codigo'))->toBe(['AGUA' => '', 'R-5' => '', 'S-8' => '8200.5'])
        ->and(array_column($rows['Proveedores'], 'nombre'))->toBe(['PROVEEDOR UNO']);
});

it('loads into an empty database and gives back the same template', function () {
    ['path' => $path, 'rows' => $before] = exportedRows();

    foreach ([InventoryMovement::class, InventoryBatch::class, RawMaterial::class, RawMaterialCategory::class, RawMaterialFamily::class, Supplier::class] as $model) {
        $model::query()->delete();
    }

    $this->artisan('import:base-data', ['file' => $path, '--user' => 'carga@pintech.test'])->assertSuccessful();

    expect(exportedRows()['rows'])->toBe($before)
        ->and(RawMaterialFamily::query()->sole()->consumption_tolerance_percentage)->toBe('10.00')
        ->and(RawMaterial::query()->where('code', 'R-5')->sole()->is_controlled_substance)->toBeTrue()
        ->and(RawMaterial::query()->where('code', 'S-8')->sole()->current_price)->toBe('8200.5000');
});

it('does not overwrite a file', function () {
    $path = tempnam(sys_get_temp_dir(), 'export');

    $this->artisan('export:base-data', ['file' => $path])->assertFailed();

    expect(filesize($path))->toBe(0);
});
