<?php

declare(strict_types=1);

use App\Enums\FinishedInventoryMovementReason;
use App\Enums\InventoryMovementType;
use App\Enums\SystemRole;
use App\Models\FinishedInventoryMovement;
use App\Models\FinishedProductBatch;
use App\Models\FinishedProductBatchStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductVariant;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\FinishedInventory\FinishedInventoryMovementService;
use Database\Seeders\RolePermissionSeeder;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

it('allows admin and produccion to access finished inventory movements index', function () {
    $admin = User::factory()->create()->assignRole('admin');
    $produccion = User::factory()->create()->assignRole(SystemRole::Production->value);

    actingAs($admin)
        ->get(route('finished-inventory-movements.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Inventory/FinishedMovements/Index')
            ->has('movements.data')
            ->where('can.create', true)
        );

    actingAs($produccion)
        ->get(route('finished-inventory-movements.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Inventory/FinishedMovements/Index')
            ->has('movements.data')
            ->where('can.create', true)
        );
});

it('forbids comercial from accessing finished inventory movements index', function () {
    $comercial = User::factory()->create()->assignRole(SystemRole::Commercial->value);

    actingAs($comercial)
        ->get(route('finished-inventory-movements.index'))
        ->assertForbidden();
});

it('allows comercial to access finished inventory index', function () {
    $comercial = User::factory()->create()->assignRole(SystemRole::Commercial->value);

    actingAs($comercial)
        ->get(route('finished-inventory.index'))
        ->assertOk();
});

it('allows operador to see finished inventory but not its movements', function () {
    $operador = User::factory()->create()->assignRole(SystemRole::Operator->value);

    actingAs($operador)
        ->get(route('finished-inventory.index'))
        ->assertOk();

    actingAs($operador)
        ->get(route('finished-inventory-movements.index'))
        ->assertForbidden();
});

it('exposes finished product batches from all warehouses for movement forms', function () {
    $admin = User::factory()->create()->assignRole('admin');
    $warehouseA = Warehouse::factory()->factory()->create();
    $warehouseB = Warehouse::factory()->storage()->create();
    $unit = UnitOfMeasure::factory()->create();
    $category = ProductCategory::create(['name' => 'PT']);
    $product = Product::create([
        'name' => 'Producto terminado',
        'unit_of_measure_id' => $unit->id,
        'category_id' => $category->id,
        'is_active' => true,
    ]);

    $batchInCurrentWarehouse = FinishedProductBatch::create([
        'product_id' => $product->id,
        'production_order_id' => ProductionOrder::factory()->create(['product_id' => $product->id])->id,
        'product_variant_id' => ProductVariant::factory()->create(['product_id' => $product->id])->id,
        'initial_quantity' => '10',
        'entry_date' => now()->subDay()->toDateString(),
    ]);
    $batchInOtherWarehouse = FinishedProductBatch::create([
        'product_id' => $product->id,
        'production_order_id' => ProductionOrder::factory()->create(['product_id' => $product->id])->id,
        'product_variant_id' => ProductVariant::factory()->create(['product_id' => $product->id])->id,
        'initial_quantity' => '20',
        'entry_date' => now()->toDateString(),
    ]);

    FinishedProductBatchStock::create([
        'finished_product_batch_id' => $batchInCurrentWarehouse->id,
        'warehouse_id' => $warehouseA->id,
        'quantity' => '10',
    ]);
    FinishedProductBatchStock::create([
        'finished_product_batch_id' => $batchInOtherWarehouse->id,
        'warehouse_id' => $warehouseB->id,
        'quantity' => '20',
    ]);

    $response = $this
        ->withSession(['current_warehouse_id' => $warehouseA->id])
        ->actingAs($admin)
        ->get(route('finished-inventory-movements.index'));

    $response->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Inventory/FinishedMovements/Index')
            ->where('currentWarehouseId', $warehouseA->id)
            ->reloadOnly('batches', fn (AssertableInertia $reload) => $reload
                ->has('batches', 2)
                ->where('batches.0.id', $batchInCurrentWarehouse->id)
                ->where('batches.0.stocks.0.warehouse_id', $warehouseA->id)
                ->where('batches.1.id', $batchInOtherWarehouse->id)
                ->where('batches.1.stocks.0.warehouse_id', $warehouseB->id)
            )
        );
});

it('offers exits only the batches with stock and entries any batch of the chosen presentation', function () {
    $admin = User::factory()->create()->assignRole(SystemRole::Admin->value);
    $warehouse = Warehouse::factory()->factory()->create();
    $product = Product::factory()->create(['is_active' => true]);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
    $inactiveVariant = ProductVariant::factory()->create(['product_id' => $product->id, 'is_active' => false]);
    ProductVariant::factory()->create(['product_id' => $product->id]);

    $batch = fn (ProductVariant $presentation, string $entryDate) => FinishedProductBatch::create([
        'product_id' => $product->id,
        'production_order_id' => ProductionOrder::factory()->create(['product_id' => $product->id])->id,
        'product_variant_id' => $presentation->id,
        'initial_quantity' => '10',
        'entry_date' => $entryDate,
    ]);
    $inStock = $batch($variant, '2026-09-01');
    // Agotado: ya salió todo. Una devolución puede volver a él.
    $depleted = $batch($variant, '2026-09-02');
    $batch($inactiveVariant, '2026-09-03');

    FinishedProductBatchStock::create(['finished_product_batch_id' => $inStock->id, 'warehouse_id' => $warehouse->id, 'quantity' => '10']);
    FinishedProductBatchStock::create(['finished_product_batch_id' => $depleted->id, 'warehouse_id' => $warehouse->id, 'quantity' => '0']);

    actingAs($admin)->get(route('finished-inventory-movements.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('entryBatches')
            ->reloadOnly(['batches', 'entryVariants'], fn (AssertableInertia $reload) => $reload
                ->has('batches', 1)
                ->where('batches.0.id', $inStock->id)
                // Solo presentaciones activas con algún lote: ni la inactiva ni la que nunca se produjo.
                ->has('entryVariants', 1)
                ->where('entryVariants.0.variant.id', $variant->id)
                ->where('entryVariants.0.product.id', $product->id)
                ->missing('entryVariants.0.variant.presentation_value')));

    actingAs($admin)->get(route('finished-inventory-movements.index', ['entry_variant_id' => $variant->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            // No es un filtro del historial.
            ->where('filters', [])
            ->reloadOnly('entryBatches', fn (AssertableInertia $reload) => $reload
                ->has('entryBatches', 2)
                ->where('entryBatches.0.id', $inStock->id)
                ->where('entryBatches.1.id', $depleted->id)));

    // Sin presentación elegida, el cajón de entradas no recibe lotes.
    actingAs($admin)->get(route('finished-inventory-movements.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->reloadOnly('entryBatches', fn (AssertableInertia $reload) => $reload->has('entryBatches', 0)));
});

it('shows finished inventory movement costs only to users with costs.view', function () {
    $admin = User::factory()->create()->assignRole('admin');
    $produccion = User::factory()->create()->assignRole(SystemRole::Production->value);
    $warehouse = Warehouse::factory()->create();
    $produccion->warehouses()->attach($warehouse->id);
    $unit = UnitOfMeasure::factory()->create();
    $category = ProductCategory::create(['name' => 'PT costos']);
    $product = Product::create([
        'name' => 'Producto con costo',
        'unit_of_measure_id' => $unit->id,
        'category_id' => $category->id,
        'is_active' => true,
    ]);
    $batch = FinishedProductBatch::create([
        'product_id' => $product->id,
        'production_order_id' => ProductionOrder::factory()->create(['product_id' => $product->id])->id,
        'product_variant_id' => ProductVariant::factory()->create(['product_id' => $product->id])->id,
        'initial_quantity' => '10',
        'entry_date' => now()->toDateString(),
    ]);
    $movement = FinishedInventoryMovement::create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'finished_product_batch_id' => $batch->id,
        'type' => InventoryMovementType::Entry,
        'reason' => FinishedInventoryMovementReason::Production,
        'quantity' => '10',
        'cost_price' => '12.5',
        'movement_date' => now()->toDateString(),
        'created_by' => $admin->id,
    ]);

    actingAs($produccion)
        ->get(route('finished-inventory-movements.show', $movement))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('movement.cost_price')
            ->where('can.viewCosts', false));

    actingAs($produccion)
        ->get(route('finished-inventory-movements.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('movements.data', 1)
            ->missing('movements.data.0.cost_price'));

    actingAs($admin)
        ->get(route('finished-inventory-movements.show', $movement))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('movement.cost_price')
            ->where('can.viewCosts', true));
});

/**
 * Un lote con 20 unidades en la fábrica y 20 en el almacén, y el usuario de Producción con solo la fábrica asignada.
 *
 * @return array{0: User, 1: Warehouse, 2: Warehouse, 3: FinishedProductBatch}
 */
function assignedWarehouseFixture(): array
{
    $own = Warehouse::factory()->factory()->create();
    $other = Warehouse::factory()->storage()->create();
    $production = User::factory()->create()->assignRole(SystemRole::Production->value);
    $production->warehouses()->attach($own->id);
    $product = Product::factory()->create();
    $batch = FinishedProductBatch::create([
        'product_id' => $product->id,
        'production_order_id' => ProductionOrder::factory()->create(['product_id' => $product->id])->id,
        'product_variant_id' => ProductVariant::factory()->create(['product_id' => $product->id])->id,
        'initial_quantity' => '40',
        'entry_date' => '2026-09-01',
    ]);

    foreach ([$own, $other] as $warehouse) {
        app(FinishedInventoryMovementService::class)->registerEntry($batch->id, $warehouse->id, '20', FinishedInventoryMovementReason::Production, $production->id);
    }

    return [$production, $own, $other, $batch];
}

it('shows only the movements of the assigned warehouses, also the inactive ones', function () {
    [$production, $own, $other] = assignedWarehouseFixture();
    $foreign = FinishedInventoryMovement::query()->where('warehouse_id', $other->id)->firstOrFail();
    $mine = FinishedInventoryMovement::query()->where('warehouse_id', $own->id)->firstOrFail();

    actingAs($production)->get(route('finished-inventory-movements.show', $foreign))->assertForbidden();
    actingAs($production)->get(route('finished-inventory-movements.show', $mine))->assertOk();
    actingAs($production)->get(route('finished-inventory-movements.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('movements.data', 1)
            ->where('movements.data.0.id', $mine->id)
            ->has('warehouseOptions', 1)
            ->where('currentWarehouseId', $own->id)
            ->reloadOnly(['batches', 'warehouses', 'destinationWarehouses'], fn (AssertableInertia $reload) => $reload
                ->has('batches.0.stocks', 1)
                ->where('batches.0.stocks.0.warehouse_id', $own->id)
                ->has('warehouses', 1)
                ->has('destinationWarehouses', Warehouse::query()->active()->count())));

    // Desactivada, conserva su historial, pero ya no se registra en ella.
    $own->update(['is_active' => false]);
    actingAs($production)->get(route('finished-inventory-movements.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('movements.data', 1)
            ->where('currentWarehouseId', null)
            ->reloadOnly('warehouses', fn (AssertableInertia $reload) => $reload->has('warehouses', 0)));
});

it('registers only in the assigned warehouses, with any active warehouse as the transfer destination', function () {
    [$production, $own, $other, $batch] = assignedWarehouseFixture();
    $send = fn (Warehouse $warehouse, array $data) => actingAs($production)->post(route('finished-inventory-movements.store'), [
        'finished_product_batch_id' => $batch->id,
        'warehouse_id' => $warehouse->id,
        'quantity' => '5',
        'movement_date' => now()->subDay()->toDateString(),
        ...$data,
    ]);
    $message = ['warehouse_id' => 'Solo puedes registrar movimientos en tus bodegas asignadas.'];

    $send($other, ['type' => 'exit', 'reason' => 'sale'])->assertSessionHasErrors($message);
    $send($other, ['type' => 'entry', 'reason' => 'adjustment'])->assertSessionHasErrors($message);
    $send($other, ['type' => 'exit', 'reason' => 'transfer', 'destination_warehouse_id' => $own->id])->assertSessionHasErrors($message);
    expect(FinishedInventoryMovement::query()->count())->toBe(2);

    $send($own, ['type' => 'exit', 'reason' => 'transfer', 'destination_warehouse_id' => $other->id])->assertSessionHasNoErrors();
    expect(FinishedProductBatchStock::query()->where('warehouse_id', $other->id)->value('quantity'))->toBe(25);
});
