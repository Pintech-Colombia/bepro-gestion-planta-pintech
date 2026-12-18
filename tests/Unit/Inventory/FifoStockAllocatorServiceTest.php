<?php

declare(strict_types=1);

use App\Models\Formula;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\RawMaterial;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\FifoStockAllocatorService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();

    $this->unitOfMeasure = UnitOfMeasure::create([
        'code' => 'L-FIFO',
        'name' => 'Litro FIFO',
        'symbol' => 'L',
    ]);

    $category = ProductCategory::create(['name' => 'Pinturas FIFO']);

    $this->product = Product::create([
        'name' => 'Producto FIFO',
        'category_id' => $category->id,
        'unit_of_measure_id' => $this->unitOfMeasure->id,
        'current_cost' => 10,
        'cif_percentage' => 20,
        'current_price' => 12,
        'price_threshold' => 5,
    ]);

    $this->formula = Formula::create([
        'product_id' => $this->product->id,
        'version' => 1,
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    $this->warehouse = Warehouse::create([
        'name' => 'Planta FIFO',
        'city' => 'Cali',
        'type' => 'factory',
        'is_active' => true,
    ]);

    $this->order = ProductionOrder::create([
        'order_number' => 'OP-FIFO-SVC',
        'lot_number' => fake()->unique()->numberBetween(100000, 999999),
        'product_id' => $this->product->id,
        'formula_id' => $this->formula->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 100,
        'status' => 'pending',
        'planned_date' => now(),
        'created_by' => $this->user->id,
    ]);
});

test('it only consumes from the warehouse of the order, even if another factory has older stock', function () {
    $rawMaterial = createFifoRawMaterial($this);
    $otherFactory = Warehouse::create(['name' => 'Planta vecina', 'city' => 'Neiva', 'type' => 'factory', 'is_active' => true]);
    $otherBatch = createFifoBatch($rawMaterial, $otherFactory, 100, 4, now()->subDays(10));
    $ownBatch = createFifoBatch($rawMaterial, $this->warehouse, 20, 6, now()->subDay());
    $consume = fn (int $quantity): string => app(FifoStockAllocatorService::class)->consumeRawMaterialForProduction(
        order: $this->order,
        rawMaterialId: $rawMaterial->id,
        requiredQuantity: $quantity,
        userId: $this->user->id,
        errorKey: 'ingredients'
    );

    // 15 × 6, el precio del lote propio.
    expect($consume(15))->toBe('90.0000')
        ->and($ownBatch->refresh()->remaining_quantity)->toBe('5.0000')
        ->and($otherBatch->refresh()->remaining_quantity)->toBe('100.0000');

    // Lo que falta en la bodega de la orden no se completa con lo de la otra.
    expect(fn () => $consume(6))->toThrow(ValidationException::class, 'faltante: 1 L');
    expect($otherBatch->refresh()->remaining_quantity)->toBe('100.0000');
});

test('it consumes tracked raw material across fifo batches', function () {
    $rawMaterial = createFifoRawMaterial($this);
    $oldestBatch = createFifoBatch($rawMaterial, $this->warehouse, 50, 4, now()->subDays(2));
    $newestBatch = createFifoBatch($rawMaterial, $this->warehouse, 50, 6, now()->subDay());

    $cost = app(FifoStockAllocatorService::class)->consumeRawMaterialForProduction(
        order: $this->order,
        rawMaterialId: $rawMaterial->id,
        requiredQuantity: 75,
        userId: $this->user->id,
        errorKey: 'ingredients'
    );

    expect($cost)->toBe('350.0000')
        ->and($oldestBatch->refresh()->remaining_quantity)->toBe('0.0000')
        ->and($newestBatch->refresh()->remaining_quantity)->toBe('25.0000');

    expect(InventoryMovement::query()->where('raw_material_id', $rawMaterial->id)->count())->toBe(2);
});

// B54: sin fecha, el consumo lleva la de hoy en la planta, no la UTC (`movement_date` es una fecha).
test('a consumption without date takes the plant date, not the UTC one', function () {
    $rawMaterial = createFifoRawMaterial($this);
    createFifoBatch($rawMaterial, $this->warehouse, 50, 4, now()->subDays(2));
    // 01:30 UTC del 5 de octubre = 20:30 del 4 de octubre en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-10-05 01:30:00', 'UTC'));

    app(FifoStockAllocatorService::class)->consumeRawMaterialForProduction(
        order: $this->order,
        rawMaterialId: $rawMaterial->id,
        requiredQuantity: 10,
        userId: $this->user->id,
        errorKey: 'ingredients'
    );

    expect(InventoryMovement::query()->where('raw_material_id', $rawMaterial->id)->sole()->movement_date->toDateString())
        ->toBe('2026-10-04');
});

test('it consumes untracked raw material without requiring batches', function () {
    $rawMaterial = createFifoRawMaterial($this, [
        'code' => 'RM-FIFO-NOTRACK',
        'current_price' => 8,
        'tracks_inventory' => false,
    ]);

    $cost = app(FifoStockAllocatorService::class)->consumeRawMaterialForProduction(
        order: $this->order,
        rawMaterialId: $rawMaterial->id,
        requiredQuantity: 12.5,
        userId: $this->user->id,
        errorKey: 'ingredients'
    );

    expect($cost)->toBe('100.0000');

    $movement = InventoryMovement::query()->where('raw_material_id', $rawMaterial->id)->sole();

    expect($movement->batch_id)->toBeNull()
        ->and($movement->quantity)->toBe('12.5000')
        ->and($movement->cost_price)->toBe('8.0000');
});

// Sin una transacción de quien llama: los lotes que sí alcanzaban no pueden quedar descontados.
test('it rejects fifo consumption when tracked stock is insufficient and leaves every batch as it was', function () {
    $rawMaterial = createFifoRawMaterial($this, ['code' => 'RM-FIFO-SHORT']);
    $oldestBatch = createFifoBatch($rawMaterial, $this->warehouse, 6, 5, now()->subDays(2));
    $newestBatch = createFifoBatch($rawMaterial, $this->warehouse, 4, 5, now()->subDay());

    expect(fn () => app(FifoStockAllocatorService::class)->consumeRawMaterialForProduction(
        order: $this->order,
        rawMaterialId: $rawMaterial->id,
        requiredQuantity: 15,
        userId: $this->user->id,
        errorKey: 'ingredients'
    ))->toThrow(ValidationException::class, 'faltante: 5 L');

    expect((string) $oldestBatch->fresh()->remaining_quantity)->toBe('6.0000')
        ->and((string) $newestBatch->fresh()->remaining_quantity)->toBe('4.0000')
        ->and(InventoryMovement::query()->where('raw_material_id', $rawMaterial->id)->count())->toBe(0);
});

test('it estimates weighted average unit cost from available fifo batches', function () {
    $rawMaterial = createFifoRawMaterial($this);
    createFifoBatch($rawMaterial, $this->warehouse, 50, 4, now()->subDays(2));
    createFifoBatch($rawMaterial, $this->warehouse, 50, 6, now()->subDay());

    $cost = app(FifoStockAllocatorService::class)->estimateMaterialUnitCostForPlanning(
        rawMaterialId: $rawMaterial->id,
        warehouseId: $this->warehouse->id,
        requiredQuantity: 75
    );

    // (50 × 4 + 25 × 6) ÷ 75 = 4,66666…: redondea, no trunca.
    expect($cost)->toBe('4.6667');
});

/**
 * @param  array<string, mixed>  $overrides
 */
function createFifoRawMaterial(object $context, array $overrides = []): RawMaterial
{
    return RawMaterial::create(array_merge([
        'code' => 'RM-FIFO',
        'unit_of_measure_id' => $context->unitOfMeasure->id,
        'current_price' => 5,
        'tracks_inventory' => true,
        'is_active' => true,
    ], $overrides));
}

function createFifoBatch(
    RawMaterial $rawMaterial,
    Warehouse $warehouse,
    float $quantity,
    float $unitPrice,
    CarbonInterface $entryDate
): InventoryBatch {
    return InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $warehouse->id,
        'initial_quantity' => $quantity,
        'remaining_quantity' => $quantity,
        'unit_price' => $unitPrice,
        'entry_date' => $entryDate,
    ]);
}
