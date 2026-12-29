<?php

declare(strict_types=1);

use App\Actions\Products\UpdateProductAction;
use App\Enums\FormulaLineCostingBasis;
use App\Enums\ProductionOrderStatus;
use App\Jobs\RecalculateProductDependentCosts;
use App\Models\FinishedProductBatch;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderDetail;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\ProductionRemnant;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

/*
 * Un producto que se fabrica y se vende en kilos (las pastas): la fórmula es por 1 kg, la OP en kg y sus kilos por unidad
 * son los de la unidad (1), nunca los que se digiten. Con eso el rendimiento, el saldo y el lote quedan en kilos.
 */
beforeEach(function () {
    test()->seed(RolePermissionSeeder::class);
    $this->user = User::factory()->create([
        'email_verified_at' => now(),
        'job_title' => 'Analista de Calidad',
        'signature_path' => 'signatures/test.png',
    ]);
    $this->user->assignRole('admin');
    $this->actingAs($this->user);

    $this->kg = UnitOfMeasure::create(['code' => 'kg', 'name' => 'Kilogramo', 'symbol' => 'kg', 'to_kg_conversion' => 1]);
    $this->gallon = UnitOfMeasure::create(['code' => 'gl', 'name' => 'Galón', 'symbol' => 'gal', 'to_liter_conversion' => '3.7854']);
    $this->category = ProductCategory::create(['name' => 'Pastas']);

    $this->paste = Product::create([
        'name' => 'PASTA NEGRA HS 2K',
        'category_id' => $this->category->id,
        'unit_of_measure_id' => $this->kg->id,
        'cif_percentage' => 20,
        'price_threshold' => 3,
    ]);

    $this->formula = Formula::create(['product_id' => $this->paste->id, 'version' => 1, 'is_active' => true, 'created_by' => $this->user->id]);
    $material = RawMaterial::create(['code' => 'R-5', 'unit_of_measure_id' => $this->kg->id, 'current_price' => 11900]);
    FormulaDetail::create(['formula_id' => $this->formula->id, 'raw_material_id' => $material->id, 'quantity' => 1, 'unit_of_measure_id' => $this->kg->id]);

    $this->warehouse = Warehouse::create(['name' => 'Planta', 'city' => 'Cali', 'type' => 'factory', 'is_active' => true]);
    $batch = InventoryBatch::create([
        'raw_material_id' => $material->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => 500,
        'remaining_quantity' => 500,
        'unit_price' => 11900,
        'entry_date' => now(),
    ]);

    $this->order = ProductionOrder::create([
        'order_number' => 'OP-KG-0001',
        'lot_number' => 991001,
        'product_id' => $this->paste->id,
        'formula_id' => $this->formula->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 105,
        'status' => ProductionOrderStatus::InProgress->value,
        'planned_date' => now(),
        'created_by' => $this->user->id,
    ]);

    $this->detail = ProductionOrderDetail::create([
        'production_order_id' => $this->order->id,
        'raw_material_id' => $material->id,
        'batch_id' => $batch->id,
        'planned_quantity' => 105,
        'unit_cost' => 11900,
        'total_cost' => 1249500,
    ]);

    $this->bucket = ProductVariant::create([
        'product_id' => $this->paste->id,
        'code' => 'PASTA-25',
        'unit_of_measure_id' => $this->kg->id,
        'presentation_value' => 25,
        'presentation_label' => 'Cuñete 25 kg',
        'is_active' => true,
    ]);
    $this->plan = ProductionOrderPackagingPlan::create([
        'production_order_id' => $this->order->id,
        'product_variant_id' => $this->bucket->id,
        'planned_units' => 4,
    ]);
});

function kilogramOrderPayload(object $test, array $overrides = []): array
{
    return array_merge([
        'remnant_quantity_kg' => 5,
        'quality_responsible_user_id' => $test->user->id,
        'line_adjustment_ids' => [],
        'remnant_consumption_ids' => [],
        'ingredients' => [['id' => $test->detail->id, 'actual_quantity' => 105]],
        'packaging' => [['id' => $test->plan->id, 'actual_units' => 4]],
    ], $overrides);
}

it('completa en kilos: 4 cuñetes de 25 kg y 5 kg de saldo, aunque se digite otro peso por unidad', function () {
    $this->post(route('production-orders.complete', inReview($this->order)), kilogramOrderPayload($this, ['kg_per_product_unit' => '1.35']))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $order = $this->order->fresh();
    $remnant = ProductionRemnant::query()->sole();

    expect($order->status)->toBe(ProductionOrderStatus::Completed)
        ->and($order->kg_per_product_unit)->toBe('1.0000')
        ->and($order->actual_quantity)->toBe('105.0000')
        ->and($remnant->original_quantity_kg)->toBe('5.0000')
        ->and($remnant->original_quantity)->toBe('5.0000')
        ->and($remnant->kg_per_product_unit)->toBe('1.0000')
        // Cada cuñete del lote pesa lo que dice su presentación.
        ->and(FinishedProductBatch::query()->sole()->kgPerUnit())->toBe('25.0000');
});

// En galones sí se encola (FinishedBatchTransferCostTest): el lote nuevo puede cambiar el peso por unidad. En kilos es fijo.
it('al completar no recalcula los productos que lo llevan en su fórmula', function () {
    $formula = Formula::factory()->create(['is_price_reference' => true, 'created_by' => $this->user->id]);
    FormulaDetail::create([
        'formula_id' => $formula->id,
        'product_id' => $this->paste->id,
        'costing_basis' => FormulaLineCostingBasis::Bulk,
        'quantity' => 1,
        'unit_of_measure_id' => $this->kg->id,
    ]);
    Queue::fake();

    $this->post(route('production-orders.complete', inReview($this->order)), kilogramOrderPayload($this))->assertSessionHasNoErrors();

    expect($this->order->fresh()->status)->toBe(ProductionOrderStatus::Completed);
    Queue::assertNotPushed(RecalculateProductDependentCosts::class);
});

it('no pide el peso por unidad para registrar el saldo de un producto en kilos', function () {
    $this->post(route('production-orders.submit-for-review', $this->order), kilogramOrderPayload($this, [
        'packaging' => [['id' => $this->plan->id, 'actual_units' => 0]],
    ]))->assertSessionHasNoErrors();

    expect($this->order->fresh()->remnant_quantity)->toBe('5.0000');
});

it('la vista previa reparte el costo por kilo con el saldo en kilos', function () {
    $this->postJson(route('production-orders.preview-costs', $this->order), kilogramOrderPayload($this))
        ->assertOk()
        ->assertJsonPath('summary.yield_quantity', '105.0000')
        ->assertJsonPath('summary.remnant.quantity', '5.0000');
});

it('en galones sigue usando el peso por galón digitado', function () {
    $this->paste->update(['unit_of_measure_id' => $this->gallon->id]);
    $this->bucket->update(['unit_of_measure_id' => $this->gallon->id, 'presentation_value' => 4]);

    $this->post(route('production-orders.complete', inReview($this->order)), kilogramOrderPayload($this, [
        'kg_per_product_unit' => '5',
        'remnant_quantity_kg' => 10,
        'packaging' => [['id' => $this->plan->id, 'actual_units' => 20]],
    ]))->assertSessionHasNoErrors();

    expect($this->order->fresh()->kg_per_product_unit)->toBe('5.0000')
        ->and(ProductionRemnant::query()->sole()->original_quantity)->toBe('2.0000');
});

// --- La unidad del producto ---

function kilogramProductPayload(Product $product, array $overrides = []): array
{
    return array_merge([
        'name' => $product->name,
        'category_id' => $product->category_id,
        'unit_of_measure_id' => $product->unit_of_measure_id,
        'cif_percentage' => '20',
        'price_threshold' => '3',
        'reference_kg_per_product_unit' => null,
        'is_active' => true,
    ], $overrides);
}

it('un producto en kilos no lleva peso de referencia', function () {
    $this->put(route('products.update', $this->paste), kilogramProductPayload($this->paste, ['reference_kg_per_product_unit' => '1.3']))
        ->assertSessionHasErrors('reference_kg_per_product_unit');
});

it('rechaza una unidad de peso cuya equivalencia no cabe en el peso por unidad', function () {
    $milligram = UnitOfMeasure::create(['code' => 'mg', 'name' => 'Miligramo', 'symbol' => 'mg', 'to_kg_conversion' => '0.000001']);

    $this->post(route('products.store'), kilogramProductPayload($this->paste, ['name' => 'PASTA NUEVA', 'unit_of_measure_id' => $milligram->id]))
        ->assertSessionHasErrors('unit_of_measure_id');
});

it('no cambia la unidad de un producto con historial', function () {
    $this->put(route('products.update', $this->paste), kilogramProductPayload($this->paste, ['unit_of_measure_id' => $this->gallon->id]))
        ->assertSessionHasErrors(['unit_of_measure_id' => Product::UNIT_LOCKED_MESSAGE]);

    expect($this->paste->fresh()->unit_of_measure_id)->toBe($this->kg->id);
});

it('no cambia la unidad si el historial aparece después de validar el formulario', function () {
    $product = Product::factory()->create(['name' => 'PASTA ROJA', 'unit_of_measure_id' => $this->gallon->id]);
    // Lo que vio la petición: todavía sin historial. La fórmula llega después.
    expect($product->unitLocked())->toBeFalse();
    Formula::factory()->create(['product_id' => $product->id]);

    expect(fn () => app(UpdateProductAction::class)->execute($product, ['name' => 'PASTA VERDE', 'unit_of_measure_id' => $this->kg->id]))
        ->toThrow(ValidationException::class, Product::UNIT_LOCKED_MESSAGE);

    expect($product->fresh())
        ->unit_of_measure_id->toBe($this->gallon->id)
        ->name->toBe('PASTA ROJA');
});

it('sin historial cambia la unidad y sus presentaciones la siguen', function () {
    $fresh = Product::create([
        'name' => 'PASTA AZUL',
        'category_id' => $this->category->id,
        'unit_of_measure_id' => $this->gallon->id,
        'cif_percentage' => 20,
        'price_threshold' => 3,
    ]);
    $variant = ProductVariant::create([
        'product_id' => $fresh->id,
        'code' => 'AZUL-1',
        'unit_of_measure_id' => $this->gallon->id,
        'presentation_value' => 1,
        'presentation_label' => 'Tarro',
        'is_active' => true,
    ]);
    // Una inactiva también la sigue: al reactivarla, su contenido debe estar en la unidad del producto.
    $inactive = ProductVariant::create([
        'product_id' => $fresh->id,
        'code' => 'AZUL-2',
        'unit_of_measure_id' => $this->gallon->id,
        'presentation_value' => 5,
        'presentation_label' => 'Cuñete',
        'is_active' => false,
    ]);

    $this->put(route('products.update', $fresh), kilogramProductPayload($fresh, ['unit_of_measure_id' => $this->kg->id]))
        ->assertSessionHasNoErrors();

    expect($fresh->fresh()->unit_of_measure_id)->toBe($this->kg->id)
        ->and($variant->fresh()->unit_of_measure_id)->toBe($this->kg->id)
        ->and($inactive->fresh()->unit_of_measure_id)->toBe($this->kg->id);
});

it('la edición del producto avisa que la unidad está bloqueada y trae los kilos fijos de cada unidad', function () {
    $this->get(route('products.edit', $this->paste))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('unitLocked', true)
            ->where('units', fn ($units) => collect($units)->firstWhere('id', $this->kg->id)['kg_per_unit'] === '1.0000'
                && collect($units)->firstWhere('id', $this->gallon->id)['kg_per_unit'] === null));
});

it('la OP y la lista de costos mandan la unidad del producto para nombrar sus cantidades', function () {
    $this->get(route('production-orders.show', $this->order))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.product.unit.symbol', 'kg')
            ->where('order.product.unit.kg_per_unit', '1.0000'));

    $this->get(route('admin.costs.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.data', fn ($rows) => collect($rows)->firstWhere('id', $this->paste->id)['unit_name'] === 'Kilogramo'));
});
