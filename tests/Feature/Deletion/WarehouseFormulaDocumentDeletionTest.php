<?php

declare(strict_types=1);

use App\Enums\QrDocumentType;
use App\Enums\RemnantStatus;
use App\Enums\SystemRole;
use App\Models\FinishedInventory;
use App\Models\Formula;
use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductionOrder;
use App\Models\ProductionRemnant;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Bodegas, fórmulas y documentos de producto (docs/POLITICA_ELIMINACION.md §3.1 y §3.4).
 */

/**
 * @return array<string, mixed>
 */
function warehouseUpdatePayload(Warehouse $warehouse, bool $isActive): array
{
    return [
        'name' => $warehouse->name,
        'city' => $warehouse->city ?? 'Bogotá',
        'address' => $warehouse->address,
        'is_active' => $isActive,
    ];
}

it('elimina una bodega sin historial y rechaza una con lotes', function () {
    actingAsRole(SystemRole::SuperAdmin);
    $unused = Warehouse::factory()->create();
    $withBatches = Warehouse::factory()->create();
    InventoryBatch::factory()->create(['warehouse_id' => $withBatches->id]);

    $this->delete(route('warehouses.destroy', $unused))->assertRedirect(route('warehouses.index'));
    $this->assertDatabaseMissing('warehouses', ['id' => $unused->id]);

    $this->delete(route('warehouses.destroy', $withBatches))->assertInertiaFlash('error');
    $this->assertDatabaseHas('warehouses', ['id' => $withBatches->id]);
});

it('no desactiva una bodega con stock de materia prima', function () {
    actingAsRole(SystemRole::Admin);
    $warehouse = Warehouse::factory()->create();
    InventoryBatch::factory()->create(['warehouse_id' => $warehouse->id, 'remaining_quantity' => 10, 'initial_quantity' => 10]);

    $this->put(route('warehouses.update', $warehouse), warehouseUpdatePayload($warehouse, false))->assertInertiaFlash('error');

    expect($warehouse->fresh()->is_active)->toBeTrue();
});

it('no desactiva una bodega con órdenes en curso y sí una sin stock ni órdenes', function () {
    actingAsRole(SystemRole::Admin);
    $order = ProductionOrder::factory()->pending()->create();
    $busy = $order->warehouse;
    $idle = Warehouse::factory()->create();

    $this->put(route('warehouses.update', $busy), warehouseUpdatePayload($busy, false))->assertInertiaFlash('error');
    expect($busy->fresh()->is_active)->toBeTrue();

    $this->put(route('warehouses.update', $idle), warehouseUpdatePayload($idle, false))->assertRedirect(route('warehouses.index'));
    expect($idle->fresh()->is_active)->toBeFalse();
});

it('no desactiva una bodega con saldos de producción disponibles, pero sí con saldos consumidos', function () {
    $admin = actingAsRole(SystemRole::Admin);
    $order = ProductionOrder::factory()->completed()->create();
    $warehouse = $order->warehouse;
    $remnant = ProductionRemnant::factory()->create([
        'source_order_id' => $order->id,
        'product_id' => $order->product_id,
        'warehouse_id' => $warehouse->id,
        'created_by' => $admin->id,
    ]);

    $this->put(route('warehouses.update', $warehouse), warehouseUpdatePayload($warehouse, false))->assertInertiaFlash('error');
    expect($warehouse->fresh()->is_active)->toBeTrue();

    $remnant->update([
        'available_quantity' => 0,
        'available_quantity_kg' => 0,
        'status' => RemnantStatus::Consumed,
    ]);

    $this->put(route('warehouses.update', $warehouse), warehouseUpdatePayload($warehouse, false))
        ->assertRedirect(route('warehouses.index'));
    expect($warehouse->fresh()->is_active)->toBeFalse();
});

it('dice por qué no desactiva una bodega y no guarda nada de lo demás', function (Closure $busyWarehouse, string $message) {
    actingAsRole(SystemRole::Admin);
    $warehouse = $busyWarehouse();
    $before = $warehouse->fresh()->only(['name', 'city', 'is_active']);

    $this->put(route('warehouses.update', $warehouse), [
        ...warehouseUpdatePayload($warehouse, false),
        'name' => 'BODEGA RENOMBRADA',
        'city' => 'Neiva',
    ])->assertInertiaFlash('error', $message);

    expect($before['is_active'])->toBeTrue()
        ->and($warehouse->fresh()->only(['name', 'city', 'is_active']))->toBe($before);
})->with([
    'stock de materia prima' => [
        fn (): Warehouse => InventoryBatch::factory()->create(['initial_quantity' => 10, 'remaining_quantity' => 10])->warehouse,
        'No se puede desactivar la bodega: tiene stock de materia prima o de producto terminado.',
    ],
    'stock de producto terminado' => [
        fn (): Warehouse => FinishedInventory::factory()->create(['quantity' => 5])->warehouse,
        'No se puede desactivar la bodega: tiene stock de materia prima o de producto terminado.',
    ],
    'saldos disponibles' => [
        function (): Warehouse {
            $order = ProductionOrder::factory()->completed()->create();

            return ProductionRemnant::factory()->create([
                'source_order_id' => $order->id,
                'product_id' => $order->product_id,
                'warehouse_id' => $order->warehouse_id,
                'created_by' => $order->created_by,
            ])->warehouse;
        },
        'No se puede desactivar la bodega: tiene saldos de producción disponibles.',
    ],
    'órdenes en curso' => [
        fn (): Warehouse => ProductionOrder::factory()->pending()->create()->warehouse,
        'No se puede desactivar la bodega: tiene órdenes de producción en curso.',
    ],
]);

it('edita una bodega con stock mientras no la desactive', function (bool $isActive, array $status) {
    actingAsRole(SystemRole::Admin);
    $warehouse = Warehouse::factory()->create(['is_active' => $isActive]);
    InventoryBatch::factory()->create(['warehouse_id' => $warehouse->id, 'initial_quantity' => 10, 'remaining_quantity' => 10]);

    $this->put(route('warehouses.update', $warehouse), ['name' => 'BODEGA RENOMBRADA', 'city' => 'Neiva', ...$status])
        ->assertRedirect(route('warehouses.index'))
        ->assertInertiaFlash('success', 'Bodega actualizada exitosamente.');

    expect($warehouse->fresh()->only(['name', 'city', 'is_active']))
        ->toBe(['name' => 'BODEGA RENOMBRADA', 'city' => 'Neiva', 'is_active' => $isActive]);
})->with([
    'activa que sigue activa' => [true, ['is_active' => true]],
    'activa, sin enviar el estado' => [true, []],
    'inactiva que sigue inactiva' => [false, ['is_active' => false]],
]);

it('bloquea la bodega antes de revisar si se puede desactivar', function () {
    actingAsRole(SystemRole::Admin);
    $warehouse = Warehouse::factory()->create();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $this->put(route('warehouses.update', $warehouse), warehouseUpdatePayload($warehouse, false));

    $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "warehouses"') && str_contains($sql, 'for update'));
    $check = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "inventory_batches"'));

    expect($lock)->not->toBeFalse()
        ->and($check)->toBeGreaterThan($lock);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'SQLite no tiene bloqueo de filas: solo se mide en PostgreSQL.');

it('elimina una fórmula sin historial con sus ingredientes y rechaza una usada en una orden', function () {
    actingAsRole(SystemRole::SuperAdmin);
    // Una segunda versión: la primera del producto es la de referencia de precio, que no se borra (PR 9, P9-2).
    $reference = Formula::factory()->create();
    $unused = Formula::factory()->for($reference->product)->create();
    $used = ProductionOrder::factory()->create()->formula;

    $this->delete(route('formulas.destroy', $unused))->assertRedirect(route('formulas.index'));
    $this->assertDatabaseMissing('formulas', ['id' => $unused->id]);

    $this->delete(route('formulas.destroy', $used))->assertInertiaFlash('error');
    $this->assertDatabaseHas('formulas', ['id' => $used->id]);
});

it('elimina un documento de producto con su archivo y lo registra en la auditoría', function () {
    $admin = actingAsRole(SystemRole::Admin);
    $product = Product::factory()->create();
    Storage::disk('local')->put('product-documents/ficha.pdf', 'pdf');
    $document = ProductDocument::create([
        'product_id' => $product->id,
        'document_type' => QrDocumentType::cases()[0],
        'file_name' => 'ficha.pdf',
        'file_path' => 'product-documents/ficha.pdf',
        'file_size' => 3,
        'mime_type' => 'application/pdf',
        'version' => 1,
        'is_current' => true,
        'uploaded_by' => $admin->id,
    ]);

    $this->delete(route('products.documents.destroy', $document))->assertRedirect();

    $this->assertDatabaseMissing('product_documents', ['id' => $document->id]);
    Storage::disk('local')->assertMissing('product-documents/ficha.pdf');
    $this->assertDatabaseHas('activity_logs', [
        'subject_type' => ProductDocument::class,
        'subject_id' => $document->id,
        'event' => 'deleted',
    ]);
});
