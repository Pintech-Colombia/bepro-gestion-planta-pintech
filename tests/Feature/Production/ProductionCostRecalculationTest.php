<?php

declare(strict_types=1);

use App\Enums\NumberType;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionCost;
use App\Models\ProductionOrder;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\Pricing\ProductionCostRecalculationService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    if (Role::count() === 0) {
        $this->seed(RolePermissionSeeder::class);
    }

    $this->admin = User::factory()->create([
        'email_verified_at' => now(),
    ]);
    $this->admin->assignRole('admin');
    $this->actingAs($this->admin);

    $this->unit = UnitOfMeasure::create([
        'code' => 'kg',
        'name' => 'Kilogramo',
        'symbol' => 'kg',
    ]);

    $this->category = ProductCategory::create([
        'name' => 'Pinturas',
    ]);
    $this->rawMaterialCategory = RawMaterialCategory::create([
        'name' => 'Materia Prima Test',
        'is_active' => true,
    ]);

    $this->product = Product::create([
        'name' => 'Pintura Recalculo',
        'category_id' => $this->category->id,
        'unit_of_measure_id' => $this->unit->id,
        'current_cost' => null,
        'cif_percentage' => 25,
        'current_price' => null,
        'price_threshold' => 3,
        'is_active' => true,
    ]);

    $this->rawMaterialOne = RawMaterial::create([
        'code' => 'RM-REC-01',
        'category_id' => $this->rawMaterialCategory->id,
        'unit_of_measure_id' => $this->unit->id,
        'current_price' => 10,
        'previous_price' => null,
        'minimum_stock' => 0,
        'alert_days_before_expiry' => 30,
        'is_active' => true,
    ]);

    $this->rawMaterialTwo = RawMaterial::create([
        'code' => 'RM-REC-02',
        'category_id' => $this->rawMaterialCategory->id,
        'unit_of_measure_id' => $this->unit->id,
        'current_price' => 5,
        'previous_price' => null,
        'minimum_stock' => 0,
        'alert_days_before_expiry' => 30,
        'is_active' => true,
    ]);

    $this->packagingMaterial = RawMaterial::create([
        'code' => 'ENV-REC-01',
        'category_id' => $this->rawMaterialCategory->id,
        'unit_of_measure_id' => $this->unit->id,
        'current_price' => 8,
        'previous_price' => null,
        'minimum_stock' => 0,
        'alert_days_before_expiry' => 30,
        'is_active' => true,
    ]);
});

test('it recalculates and stores production cost when a formula is created', function () {
    $variantOne = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => '12345678',
        'presentation_label' => 'P-RECALC-01-1GL',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'current_cost' => null,
    ]);
    $variantFive = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => '123458789',
        'presentation_label' => 'P-RECALC-01-5GL',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 5,
        'current_cost' => null,
    ]);

    $response = $this->post(route('formulas.store'), [
        'product_id' => $this->product->id,
        'details' => [
            [
                'raw_material_id' => $this->rawMaterialOne->id,
                'quantity' => 2,
                'unit_of_measure_id' => $this->unit->id,
            ],
            [
                'raw_material_id' => $this->rawMaterialTwo->id,
                'quantity' => 3,
                'unit_of_measure_id' => $this->unit->id,
            ],
        ],
    ]);

    $response->assertRedirect(route('formulas.index'));

    $this->assertDatabaseHas('production_costs', [
        'product_id' => $this->product->id,
        'formula_id' => Formula::query()->where('product_id', $this->product->id)->value('id'),
        'production_order_id' => null,
        'cost' => 35,
        'unit_cost' => 35,
    ]);

    $this->product->refresh();
    expect($this->product->current_cost)->toBe('35.0000');
    expect($this->product->current_price)->toBe('43.7500');

    $variantOne->refresh();
    $variantFive->refresh();
    expect($variantOne->current_cost)->toBe('35.0000');
    expect($variantFive->current_cost)->toBe('175.0000');
    expect($variantOne->current_price)->toBe('43.7500');
    expect($variantFive->current_price)->toBe('218.7500');
});

test('it refreshes product price when current price is zero and there is no previous cost', function () {
    $this->product->update([
        'current_cost' => 0,
        'current_price' => 0,
    ]);

    $this->post(route('formulas.store'), [
        'product_id' => $this->product->id,
        'details' => [
            [
                'raw_material_id' => $this->rawMaterialOne->id,
                'quantity' => 2,
                'unit_of_measure_id' => $this->unit->id,
            ],
            [
                'raw_material_id' => $this->rawMaterialTwo->id,
                'quantity' => 3,
                'unit_of_measure_id' => $this->unit->id,
            ],
        ],
    ])->assertRedirect(route('formulas.index'));

    $this->product->refresh();

    expect($this->product->current_cost)->toBe('35.0000');
    expect($this->product->current_price)->toBe('43.7500');
});

test('it refreshes product price when current price is negative', function () {
    $this->product->update([
        'current_cost' => 0,
        'current_price' => -1,
    ]);

    $this->post(route('formulas.store'), [
        'product_id' => $this->product->id,
        'details' => [
            [
                'raw_material_id' => $this->rawMaterialOne->id,
                'quantity' => 2,
                'unit_of_measure_id' => $this->unit->id,
            ],
            [
                'raw_material_id' => $this->rawMaterialTwo->id,
                'quantity' => 3,
                'unit_of_measure_id' => $this->unit->id,
            ],
        ],
    ])->assertRedirect(route('formulas.index'));

    $this->product->refresh();

    expect($this->product->current_cost)->toBe('35.0000');
    expect($this->product->current_price)->toBe('43.7500');
});

test('it recalculates production costs when a raw material price changes', function () {
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => '12345678',
        'presentation_label' => 'P-RECALC-01-1GL-RAW-UP',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'current_cost' => null,
        'current_price' => null,
    ]);

    $this->post(route('formulas.store'), [
        'product_id' => $this->product->id,
        'details' => [
            [
                'raw_material_id' => $this->rawMaterialOne->id,
                'quantity' => 2,
                'unit_of_measure_id' => $this->unit->id,
            ],
            [
                'raw_material_id' => $this->rawMaterialTwo->id,
                'quantity' => 3,
                'unit_of_measure_id' => $this->unit->id,
            ],
        ],
    ])->assertRedirect(route('formulas.index'));

    $this->rawMaterialOne->update(['current_price' => 12]);
    $recalculated = app(ProductionCostRecalculationService::class)
        ->recalculateForRawMaterial((int) $this->rawMaterialOne->id);
    expect($recalculated)->toBe(1);

    $latestCost = ProductionCost::query()
        ->where('product_id', $this->product->id)
        ->whereNull('production_order_id')
        ->latest('id')
        ->first();

    expect($latestCost)->not->toBeNull();
    expect($latestCost->cost)->toBe('39.0000');
    expect($latestCost->unit_cost)->toBe('39.0000');
    // Float precision tolerance: variation_percentage should be ~11.4286
    expect($latestCost->variation_percentage)->toBe('11.4286');

    $this->product->refresh();
    expect($this->product->current_cost)->toBe('39.0000');
    expect($this->product->current_price)->toBe('48.7500');

    $variant->refresh();
    expect($variant->current_cost)->toBe('39.0000');
    expect($variant->current_price)->toBe('48.7500');
});

test('the cost variation compares against the previous list cost, not the cost of an order', function () {
    $formula = Formula::factory()->create(['product_id' => $this->product->id, 'is_price_reference' => true]);
    FormulaDetail::create(['formula_id' => $formula->id, 'raw_material_id' => $this->rawMaterialOne->id, 'quantity' => 1, 'unit_of_measure_id' => $this->unit->id, 'step_order' => 1]);
    $service = app(ProductionCostRecalculationService::class);
    $service->recalculateForProduct((int) $this->product->id);

    // Una OP más reciente, con un costo muy distinto.
    ProductionCost::create([
        'product_id' => $this->product->id,
        'formula_id' => $formula->id,
        'production_order_id' => ProductionOrder::factory()->create(['product_id' => $this->product->id, 'formula_id' => $formula->id])->id,
        'cost' => '100',
        'unit_cost' => '100',
        'calculated_at' => now()->addMinute(),
    ]);
    $this->rawMaterialOne->update(['current_price' => 12]);

    // De 10 a 12: sube 20 %. Contra la OP daría -88 %.
    expect($service->recalculateForProduct((int) $this->product->id)?->variation_percentage)->toBe('20.0000');
});

test('it keeps current price when cost variation is below threshold', function () {
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'P-RECALC-01-1GL-BELOW-THRESHOLD',
        'presentation_label' => 'P-RECALC-01-1GL-BELOW-THRESHOLD',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'current_cost' => null,
        'current_price' => null,
    ]);

    $this->post(route('formulas.store'), [
        'product_id' => $this->product->id,
        'details' => [
            [
                'raw_material_id' => $this->rawMaterialOne->id,
                'quantity' => 2,
                'unit_of_measure_id' => $this->unit->id,
            ],
            [
                'raw_material_id' => $this->rawMaterialTwo->id,
                'quantity' => 3,
                'unit_of_measure_id' => $this->unit->id,
            ],
        ],
    ])->assertRedirect(route('formulas.index'));

    $this->product->refresh();
    expect($this->product->current_price)->toBe('43.7500');
    $variant->refresh();
    expect($variant->current_price)->toBe('43.7500');

    $this->rawMaterialOne->update(['current_price' => 10.1]);
    $recalculated = app(ProductionCostRecalculationService::class)
        ->recalculateForRawMaterial((int) $this->rawMaterialOne->id);
    expect($recalculated)->toBe(1);

    $this->product->refresh();
    expect($this->product->current_cost)->toBe('35.2000');
    expect($this->product->current_price)->toBe('43.7500');

    $variant->refresh();
    expect($variant->current_cost)->toBe('35.2000');
    expect($variant->current_price)->toBe('43.7500');
});

test('a formula with an unpriced raw material keeps the product cost until it has a price', function () {
    $formula = Formula::factory()->create(['product_id' => $this->product->id, 'is_price_reference' => true]);
    foreach ([$this->rawMaterialOne, $this->rawMaterialTwo] as $step => $material) {
        FormulaDetail::create(['formula_id' => $formula->id, 'raw_material_id' => $material->id, 'quantity' => 1, 'unit_of_measure_id' => $this->unit->id, 'step_order' => $step + 1]);
    }
    $this->product->update(['current_cost' => '50', 'current_price' => '62.5']);
    $this->rawMaterialTwo->update(['current_price' => null]);
    $service = app(ProductionCostRecalculationService::class);

    expect($service->recalculateForProductOrLog((int) $this->product->id))->toBeNull()
        ->and($this->product->fresh()->current_cost)->toBe('50.0000');
    $this->get(route('formulas.show', $formula))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('unpricedMaterials', ['RM-REC-02']));

    // Un 0 escrito a propósito sí es un precio.
    $this->rawMaterialTwo->update(['current_price' => 0]);
    $service->recalculateForProduct((int) $this->product->id);

    expect($this->product->fresh()->current_cost)->toBe('10.0000');
});

test('a presentation whose packaging has no price keeps its cost', function () {
    $this->product->update(['current_cost' => '30']);
    $this->packagingMaterial->update(['current_price' => null]);
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'P-RECALC-SIN-PRECIO',
        'presentation_label' => 'Galón',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'package_raw_material_id' => $this->packagingMaterial->id,
        'current_cost' => '35',
        'current_price' => '40',
    ]);

    app(ProductionCostRecalculationService::class)->repriceVariantsOfProduct($this->product);

    expect($variant->fresh()->current_cost)->toBe('35.0000')
        ->and($variant->fresh()->unpricedMaterialCodes())->toBe([$this->packagingMaterial->code]);
});

test('a presentation with unpriced packaging loses its cost when edited and follows a new CIF when not', function () {
    $this->product->update(['current_cost' => '30']);
    $this->packagingMaterial->update(['current_price' => null]);
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'P-RECALC-EDIT',
        'presentation_label' => 'Galón',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'package_raw_material_id' => $this->packagingMaterial->id,
        'current_cost' => '40',
        'current_price' => '50',
    ]);
    $service = app(ProductionCostRecalculationService::class);

    $this->product->update(['cif_percentage' => 50]);
    $service->repriceProductWithoutFormula($this->product);
    expect($variant->fresh()->current_cost)->toBe('40.0000')
        ->and($variant->fresh()->current_price)->toBe('60.0000');

    $variant->refresh()->update(['presentation_label' => 'Galón corregido']);
    $service->repriceEditedVariant($this->product, $variant);
    expect($variant->fresh()->current_cost)->toBe('40.0000');

    $variant->update(['presentation_value' => 5]);
    $service->repriceEditedVariant($this->product, $variant);
    expect($variant->fresh()->current_cost)->toBeNull()
        ->and($variant->fresh()->current_price)->toBeNull();
});

test('several cost rises below the threshold move the price once they add up to it', function () {
    $formula = Formula::factory()->create(['product_id' => $this->product->id, 'is_price_reference' => true]);
    FormulaDetail::create(['formula_id' => $formula->id, 'raw_material_id' => $this->rawMaterialOne->id, 'quantity' => 1, 'unit_of_measure_id' => $this->unit->id, 'step_order' => 1]);
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'P-RECALC-ACUM',
        'presentation_label' => 'Galón',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
    ]);
    $priceAt = function (string $materialPrice) use ($variant): array {
        $this->rawMaterialOne->update(['current_price' => $materialPrice]);
        app(ProductionCostRecalculationService::class)->recalculateForProduct((int) $this->product->id);

        return [$this->product->fresh()->current_price, $variant->fresh()->current_price];
    };

    // CIF 25 %, umbral 3 %: cada paso sube menos de 3 % frente al anterior.
    expect($priceAt('100'))->toBe(['125.0000', '125.0000'])
        ->and($priceAt('102'))->toBe(['125.0000', '125.0000'])
        ->and($priceAt('104'))->toBe(['130.0000', '130.0000'])
        ->and($priceAt('106'))->toBe(['130.0000', '130.0000'])
        // 133,90 frente a 130: justo 3 %. En el umbral también cambia.
        ->and($priceAt('107.12'))->toBe(['133.9000', '133.9000']);
});

test('a CIF with decimals enters whole in the price of the product and its presentations', function () {
    $this->product->update(['cif_percentage' => '12.75']);
    $formula = Formula::factory()->create(['product_id' => $this->product->id, 'is_price_reference' => true]);
    FormulaDetail::create(['formula_id' => $formula->id, 'raw_material_id' => $this->rawMaterialOne->id, 'quantity' => 10, 'unit_of_measure_id' => $this->unit->id, 'step_order' => 1]);
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'P-RECALC-CIF',
        'presentation_label' => 'Cuñete',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 5,
    ]);

    app(ProductionCostRecalculationService::class)->recalculateForProduct((int) $this->product->id);

    // 10 × 10 = 100 de granel: 100 × 1,1275, y 500 × 1,1275.
    expect($this->product->fresh()->current_price)->toBe('112.7500')
        ->and($variant->fresh()->current_price)->toBe('563.7500');
});

test('it includes package cost in variant cost and auto price on recalculation', function () {
    ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'P-RECALC-01-ENV',
        'presentation_label' => 'P-RECALC-01-ENV',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'package_raw_material_id' => $this->packagingMaterial->id,
        'current_cost' => null,
        'current_price' => null,
    ]);

    $this->post(route('formulas.store'), [
        'product_id' => $this->product->id,
        'details' => [
            [
                'raw_material_id' => $this->rawMaterialOne->id,
                'quantity' => 2,
                'unit_of_measure_id' => $this->unit->id,
            ],
            [
                'raw_material_id' => $this->rawMaterialTwo->id,
                'quantity' => 3,
                'unit_of_measure_id' => $this->unit->id,
            ],
        ],
    ])->assertRedirect(route('formulas.index'));

    $variant = ProductVariant::query()
        ->where('code', 'P-RECALC-01-ENV')
        ->first();

    expect($variant)->not->toBeNull();
    expect($variant->current_cost)->toBe('43.0000'); // 35 bulk + 8 envase
    expect($variant->current_price)->toBe('53.7500'); // +25%
});

test('it refreshes product and variant prices when profit margin is updated', function () {
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'P-RECALC-01-1GL-MARGIN-UPD',
        'presentation_label' => 'P-RECALC-01-1GL-MARGIN-UPD',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'current_cost' => null,
        'current_price' => null,
    ]);

    $this->post(route('formulas.store'), [
        'product_id' => $this->product->id,
        'details' => [
            [
                'raw_material_id' => $this->rawMaterialOne->id,
                'quantity' => 2,
                'unit_of_measure_id' => $this->unit->id,
            ],
            [
                'raw_material_id' => $this->rawMaterialTwo->id,
                'quantity' => 3,
                'unit_of_measure_id' => $this->unit->id,
            ],
        ],
    ])->assertRedirect(route('formulas.index'));

    $this->product->refresh();
    $variant->refresh();
    expect($this->product->current_cost)->toBe('35.0000');
    expect($this->product->current_price)->toBe('43.7500');
    expect($variant->current_price)->toBe('43.7500');

    $this->patch(route('products.update', $this->product), [
        'code' => $this->product->code,
        'name' => $this->product->name,
        'category_id' => $this->product->category_id,
        'unit_of_measure_id' => $this->product->unit_of_measure_id,
        'cif_percentage' => 40,
        'price_threshold' => $this->product->price_threshold,
        'is_active' => true,
    ])->assertRedirect(route('products.index'));

    $this->product->refresh();
    $variant->refresh();
    expect($this->product->current_cost)->toBe('35.0000');
    expect($this->product->current_price)->toBe('49.0000');
    expect($variant->current_cost)->toBe('35.0000');
    expect($variant->current_price)->toBe('49.0000');
});

test('editing the CIF or the threshold recalculates the cost and moves the price even below the threshold', function (string $cif, string $threshold, string $expectedPrice) {
    $formula = Formula::factory()->create(['product_id' => $this->product->id, 'is_price_reference' => true]);
    FormulaDetail::create(['formula_id' => $formula->id, 'raw_material_id' => $this->rawMaterialOne->id, 'quantity' => 10, 'unit_of_measure_id' => $this->unit->id, 'step_order' => 1]);
    $variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'P-RECALC-FORZADO',
        'presentation_label' => 'Galón',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
    ]);
    // CIF 25 %, umbral 3 %: 100 de costo y 125 de precio. Después la materia prima sube 1 % y nadie ha recalculado.
    app(ProductionCostRecalculationService::class)->recalculateForProduct((int) $this->product->id);
    $this->rawMaterialOne->update(['current_price' => '10.1']);

    $this->put(route('products.update', $this->product), [
        'name' => $this->product->name,
        'category_id' => $this->product->category_id,
        'unit_of_measure_id' => $this->product->unit_of_measure_id,
        'cif_percentage' => $cif,
        'price_threshold' => $threshold,
    ])->assertSessionHasNoErrors();

    foreach ([$this->product->fresh(), $variant->fresh()] as $repriced) {
        expect($repriced->current_cost)->toBe('101.0000')
            ->and($repriced->current_price)->toBe($expectedPrice);
    }
})->with([
    // 101 × 1,26: 1,8 % más que 125.
    'cambia el CIF' => ['26', '3', '127.2600'],
    // 101 × 1,25: 1 % más que 125.
    'cambia el umbral' => ['25', '10', '126.2500'],
]);

/**
 * Crea la fórmula con las dos materias primas a un precio de relleno y luego le pone el precio real a la primera.
 */
function recalculateFromPlaceholderPrice(object $t, string $placeholderPrice): ProductionCost
{
    $t->rawMaterialOne->update(['current_price' => $placeholderPrice]);
    $t->rawMaterialTwo->update(['current_price' => $placeholderPrice]);

    $t->post(route('formulas.store'), [
        'product_id' => $t->product->id,
        'details' => [
            ['raw_material_id' => $t->rawMaterialOne->id, 'quantity' => 2, 'unit_of_measure_id' => $t->unit->id],
            ['raw_material_id' => $t->rawMaterialTwo->id, 'quantity' => 3, 'unit_of_measure_id' => $t->unit->id],
        ],
    ])->assertRedirect(route('formulas.index'));

    $t->rawMaterialOne->update(['current_price' => 50000]);
    app(ProductionCostRecalculationService::class)->recalculateForRawMaterial((int) $t->rawMaterialOne->id);

    return ProductionCost::query()
        ->where('product_id', $t->product->id)
        ->whereNull('production_order_id')
        ->latest('id')
        ->firstOrFail();
}

// ESQ-01 (PR 4 de 3.6): con precios de relleno en la carga inicial, la variación pasa de 9.999 % y el insert fallaba
// en PostgreSQL dentro del job asíncrono, sin que nadie lo viera.
test('it stores a cost variation above 9999 percent', function () {
    // Costo anterior 5 (2 × 1 + 3 × 1); nuevo 100.003 (2 × 50.000 + 3 × 1): +1.999.960 %.
    $latestCost = recalculateFromPlaceholderPrice($this, '1');

    expect(bccomp((string) $latestCost->cost, '100003', 4))->toBe(0)
        ->and(bccomp((string) $latestCost->variation_percentage, '1999960', 4))->toBe(0);
});

test('it caps a cost variation that does not fit its column', function () {
    // Costo anterior 0,0005; la variación real (casi +20.000.000.000 %) no cabe ni en 12,4: se guarda el tope y queda
    // un aviso en el log para corregir el precio de relleno.
    Log::spy();
    $latestCost = recalculateFromPlaceholderPrice($this, '0.0001');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'Variación de costo fuera de rango'))
        ->once();

    expect(bccomp((string) $latestCost->cost, '100000.0003', 4))->toBe(0)
        ->and((string) $latestCost->variation_percentage)->toBe(NumberType::ComputedPercentage->max());
});
