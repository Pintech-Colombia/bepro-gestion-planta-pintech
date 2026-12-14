<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\Client;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\RawMaterial;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommitsTestData;
use Tests\Support\Concurrency;

/*
 * Consecutivos pedidos a la vez: cada documento recibe su propio número y no queda ningún hueco. El lote automático de
 * materia prima (MP-AAAA-NNNN) sale del mismo generador que el número de la OP y se prueba en InventoryMovementRaceTest.
 */

uses(CommitsTestData::class);

const RACE_DOCUMENTS = 4;

beforeEach(function (): void {
    if (($reason = Concurrency::unsupportedReason()) !== null) {
        $this->markTestSkipped($reason);
    }

    Queue::fake();
    $this->admin = userWithRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $this->unit = UnitOfMeasure::create(['code' => 'L', 'name' => 'Litro', 'symbol' => 'L']);
    $this->product = Product::create([
        'name' => 'Pintura consecutivo',
        'category_id' => ProductCategory::create(['name' => 'General'])->id,
        'unit_of_measure_id' => $this->unit->id,
        'current_cost' => 10,
        'cif_percentage' => 0,
        'current_price' => 1000,
        'sales_margin' => 25,
        'price_threshold' => 0,
        'is_active' => true,
    ]);
});

/**
 * Los números deben ser todos distintos y seguidos.
 *
 * @param  list<int>  $numbers
 */
function expectConsecutive(array $numbers): void
{
    sort($numbers);

    expect($numbers)->toHaveCount(RACE_DOCUMENTS)
        ->and($numbers)->toBe(range($numbers[0], $numbers[0] + RACE_DOCUMENTS - 1));
}

it('gives each production order created at once its own consecutive number and lot', function (): void {
    $formula = Formula::create(['product_id' => $this->product->id, 'version' => 1, 'is_active' => true, 'created_by' => $this->admin->id]);
    FormulaDetail::create([
        'formula_id' => $formula->id,
        'raw_material_id' => RawMaterial::create(['code' => 'RM-SEQ', 'unit_of_measure_id' => $this->unit->id, 'current_price' => 5000])->id,
        'quantity' => 0.5,
        'unit_of_measure_id' => $this->unit->id,
    ]);
    $payload = [
        'product_id' => $this->product->id,
        'formula_id' => $formula->id,
        'warehouse_id' => Warehouse::factory()->factory()->create()->id,
        'quantity' => 100,
        'planned_date' => now()->addDay()->toDateString(),
        'confirm_stock_shortage' => true,
    ];
    $create = fn (): array => Concurrency::describe($this->actingAs($this->admin)->post(route('production-orders.store'), $payload));

    $results = Concurrency::run(array_fill(0, RACE_DOCUMENTS, $create));

    expect($results)->each(fn ($result) => $result->exception->toBeNull()->status->toBe(302)->errors->toBe([]));

    $orders = ProductionOrder::query()->get(['order_number', 'lot_number']);
    expectConsecutive($orders->map(fn (ProductionOrder $order): int => (int) substr($order->order_number, strrpos($order->order_number, '-') + 1))->all());
    expectConsecutive($orders->map(fn (ProductionOrder $order): int => (int) $order->lot_number)->all());
});

it('gives each quotation created at once its own consecutive number', function (): void {
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'V-SEQ',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'presentation_label' => 'GAL',
        'current_price' => 1000,
        'is_active' => true,
    ]);
    $payload = [
        'client_id' => Client::factory()->create()->id,
        'quotation_date' => plantToday(),
        'validity_days' => 30,
        'payment_method' => 'cash',
        'iva_percentage' => '19',
        'items' => [[
            'product_id' => $this->product->id,
            'product_variant_id' => $variant->id,
            'type' => 'primer',
            'description' => 'Esmalte',
            'quantity' => '3',
            'price_adjustment_pct' => '0',
        ]],
    ];
    $create = fn (): array => Concurrency::describe($this->actingAs($this->admin)->post(route('quotations.store'), $payload));

    $results = Concurrency::run(array_fill(0, RACE_DOCUMENTS, $create));

    expect($results)->each(fn ($result) => $result->exception->toBeNull()->status->toBe(302)->errors->toBe([]));

    expectConsecutive(Quotation::query()->pluck('quotation_number')->map(fn ($number): int => (int) $number)->all());
});
