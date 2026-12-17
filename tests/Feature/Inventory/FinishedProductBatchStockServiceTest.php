<?php

declare(strict_types=1);

use App\Exceptions\InsufficientStockException;
use App\Models\FinishedProductBatch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductVariant;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use App\Services\DecimalCalculator;
use App\Services\FinishedInventory\FinishedProductBatchStockService;

beforeEach(function () {
    $this->service = new FinishedProductBatchStockService(new DecimalCalculator);
});

function finishedBatchForStockTest(): FinishedProductBatch
{
    $unit = UnitOfMeasure::factory()->create();
    $category = ProductCategory::create(['name' => 'Cat Test']);

    $product = Product::create([
        'name' => 'Producto Test',
        'unit_of_measure_id' => $unit->id,
        'category_id' => $category->id,
        'is_active' => true,
    ]);

    return FinishedProductBatch::create([
        'product_id' => $product->id,
        'production_order_id' => ProductionOrder::factory()->create(['product_id' => $product->id])->id,
        'product_variant_id' => ProductVariant::factory()->create(['product_id' => $product->id])->id,
        'initial_quantity' => '100',
        'entry_date' => now(),
    ]);
}

it('throws exception when decrementing stock that does not exist', function () {
    $warehouse = Warehouse::factory()->create();
    $batch = finishedBatchForStockTest();

    // No stock record exists for this batch in this warehouse yet
    expect(fn () => $this->service->decrementStock($batch->id, $warehouse->id, '10'))
        ->toThrow(InsufficientStockException::class);
});

it('rejects a decrement larger than the stock row and leaves the row as it was', function () {
    $warehouse = Warehouse::factory()->create();
    $batch = finishedBatchForStockTest();
    $this->service->incrementStock($batch->id, $warehouse->id, '5');

    expect(fn () => $this->service->decrementStock($batch->id, $warehouse->id, '10'))
        ->toThrow(InsufficientStockException::class);

    expect($this->service->getAvailableStock($batch->id, $warehouse->id))->toBe('5');
});

it('rejects a decrement that is not greater than zero and leaves the row as it was', function (string $quantity) {
    $warehouse = Warehouse::factory()->create();
    $batch = finishedBatchForStockTest();
    $this->service->incrementStock($batch->id, $warehouse->id, '5');

    // Restar una cantidad negativa sumaría saldo.
    expect(fn () => $this->service->decrementStock($batch->id, $warehouse->id, $quantity))
        ->toThrow(DomainException::class, 'La cantidad para operaciones de stock debe ser estrictamente mayor a 0.');

    expect($this->service->getAvailableStock($batch->id, $warehouse->id))->toBe('5');
})->with(['cero' => '0', 'negativa' => '-3']);

it('decrements the whole stock row down to zero', function () {
    $warehouse = Warehouse::factory()->create();
    $batch = finishedBatchForStockTest();
    $this->service->incrementStock($batch->id, $warehouse->id, '5');

    $this->service->decrementStock($batch->id, $warehouse->id, '5');

    expect($this->service->getAvailableStock($batch->id, $warehouse->id))->toBe('0');
});

it('reports the shortage with clean numbers', function () {
    expect(InsufficientStockException::insufficientQuantity('1250.5000', '2000.0000')->errors()['quantity'][0])
        ->toBe('Stock insuficiente en bodega. Disponible: 1.250,5, Solicitado: 2.000.');
});
