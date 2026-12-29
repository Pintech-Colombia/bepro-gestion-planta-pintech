<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $this->unit = UnitOfMeasure::create([
        'code' => 'gl',
        'name' => 'Galón',
        'symbol' => 'gl',
    ]);

    $this->category = ProductCategory::create([
        'name' => 'Categoría Test',
    ]);

    $this->adminUser = User::factory()->create(['email_verified_at' => now()]);
    $this->adminUser->assignRole('admin');

    $this->productionUser = User::factory()->create(['email_verified_at' => now()]);
    $this->productionUser->assignRole(SystemRole::Production->value);

    $this->comercialUser = User::factory()->create(['email_verified_at' => now()]);
    $this->comercialUser->assignRole(SystemRole::Commercial->value);

    $this->product = Product::create([
        'name' => 'Producto Test',
        'category_id' => $this->category->id,
        'unit_of_measure_id' => $this->unit->id,
        'current_cost' => 80.0000,
        'cif_percentage' => 15.00,
        'current_price' => 92.0000,
        'sales_margin' => 25.00,
        'is_active' => true,
    ]);

    $rmCategory = RawMaterialCategory::create([
        'name' => 'Envase Metal',
        'is_active' => true,
    ]);

    $rawMaterial = RawMaterial::create([
        'code' => 'ENV-001',
        'category_id' => $rmCategory->id,
        'unit_of_measure_id' => $this->unit->id,
        'current_price' => 5.00,
        'minimum_stock' => 1,
        'alert_days_before_expiry' => 30,
        'is_active' => true,
    ]);

    $this->variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'VAR-001',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 5.00,
        'presentation_label' => 'Cubeta',
        'current_cost' => 400.0000,
        'current_price' => 460.0000,
        'package_raw_material_id' => $rawMaterial->id,
        'is_active' => true,
    ]);
});

it('allows admin to view price list with variants and sales prices', function () {
    $this->actingAs($this->adminUser)
        ->get(route('prices.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Prices/Index')
            ->has('products.data', 1)
            ->where('products.data.0.id', $this->product->id)
            ->where('products.data.0.name', 'PRODUCTO TEST')
            ->where('products.data.0.sales_margin', '25.00')
            // 92 / 0.75 = 122.6667 → 123 (redondea hacia arriba)
            ->where('products.data.0.sales_price', 123)
            ->has('products.data.0.variants', 1)
            ->where('products.data.0.variants.0.id', $this->variant->id)
            ->where('products.data.0.variants.0.presentation_label', 'Cubeta')
            ->missing('products.data.0.variants.0.name')
            // 460 / 0.75 = 613.3333 → 613 (redondea hacia abajo)
            ->where('products.data.0.variants.0.sales_price', 613)
            ->where('can.view_costs', true)
            ->where('can.view_prices', true)
            ->where('can.update_margin', true)
        );
});

it('leaves inactive products and inactive presentations out of the list', function () {
    $presentation = fn (Product $product, string $code, bool $active) => ProductVariant::create([
        'product_id' => $product->id,
        'code' => $code,
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'presentation_label' => 'Galón',
        'current_cost' => 80,
        'current_price' => 92,
        'is_active' => $active,
    ]);
    $presentation($this->product, 'VAR-INACTIVA', false);

    $inactiveProduct = $this->product->replicate()->fill(['name' => 'Producto Descontinuado', 'is_active' => false]);
    $inactiveProduct->save();
    $presentation($inactiveProduct, 'VAR-DESCONTINUADA', true);

    $this->actingAs($this->adminUser)
        ->get(route('prices.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('products.data', 1)
            ->where('products.data.0.id', $this->product->id)
            ->has('products.data.0.variants', 1)
            ->where('products.data.0.variants.0.id', $this->variant->id)
        );
});

it('allows comercial to view price list without cost data', function () {
    $this->actingAs($this->comercialUser)
        ->get(route('prices.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Prices/Index')
            ->has('products.data', 1)
            ->where('can.view_costs', false)
            ->where('can.view_prices', true)
            ->where('can.update_margin', false)
            // Solo estos campos: uno de más hace fallar la prueba. Con el precio de venta y el margen se despeja el precio
            // interno, y al revés: el margen, el precio interno y el CIF también son costo.
            ->has('products.data.0', fn (AssertableInertia $product) => $product
                ->where('id', $this->product->id)
                ->where('name', 'PRODUCTO TEST')
                ->where('sales_price', 123)
                ->has('variants', 1, fn (AssertableInertia $variant) => $variant
                    ->where('id', $this->variant->id)
                    ->where('code', 'VAR-001')
                    ->where('presentation_label', 'Cubeta')
                    ->where('presentation_value', '5.0000')
                    ->where('sales_price', 613)
                    ->where('is_costed', true)
                    ->where('available_stock', 0)
                )
            )
        );
});

it('forbids produccion to view price list', function () {
    $this->actingAs($this->productionUser)
        ->get(route('prices.index'))
        ->assertForbidden();
});

it('requires authentication', function () {
    $this->get(route('prices.index'))
        ->assertRedirect(route('login'));
});

it('has no sales price while the product has no margin, and says the variant is costed', function () {
    $this->product->update(['sales_margin' => null]);

    $this->actingAs($this->adminUser)
        ->get(route('prices.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.data.0.sales_price', null)
            ->where('products.data.0.variants.0.sales_price', null)
            ->where('products.data.0.variants.0.is_costed', true)
        );
});

it('filters by search term', function () {
    Product::create([
        'name' => 'Otro Producto',
        'category_id' => $this->category->id,
        'unit_of_measure_id' => $this->unit->id,
        'is_active' => true,
    ]);

    $this->actingAs($this->adminUser)
        ->get(route('prices.index', ['search' => 'Cubeta']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('products.data', 1)
            ->where('products.data.0.id', $this->product->id)
        );
});

it('lists the products by name, 15 per page', function () {
    // Creados al revés: el orden sale del nombre, no del id.
    foreach (range(16, 1) as $number) {
        Product::factory()->create([
            'name' => sprintf('Esmalte %02d', $number),
            'category_id' => $this->category->id,
            'unit_of_measure_id' => $this->unit->id,
        ]);
    }

    $names = fn (int $page): array => array_column(
        $this->actingAs($this->adminUser)
            ->get(route('prices.index', ['page' => $page]))
            ->assertOk()
            ->viewData('page')['props']['products']['data'],
        'name',
    );

    expect($names(1))->toBe(array_map(fn (int $number): string => sprintf('ESMALTE %02d', $number), range(1, 15)))
        ->and($names(2))->toBe(['ESMALTE 16', 'PRODUCTO TEST']);
});

it('builds the page with a fixed number of queries', function () {
    $visit = fn () => $this->actingAs($this->adminUser)->get(route('prices.index'))->assertOk();
    $countQueries = function () use ($visit): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $visit();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    // Primera visita aparte: la caché de permisos no entra en la cuenta.
    $visit();
    $oneProduct = $countQueries();

    // 14 productos más con tres presentaciones cada uno: 15 en la página.
    Product::factory()
        ->count(14)
        ->create(['category_id' => $this->category->id, 'unit_of_measure_id' => $this->unit->id])
        ->each(fn (Product $product) => ProductVariant::factory()->count(3)->create([
            'product_id' => $product->id,
            'unit_of_measure_id' => $this->unit->id,
        ]));

    expect($visit()->viewData('page')['props']['products']['data'])->toHaveCount(15)
        ->and($countQueries())->toBe($oneProduct);
});

describe('updateMargin', function () {
    it('allows admin to update sales_margin and audits the change', function () {
        $this->actingAs($this->adminUser)
            ->patch(route('prices.margin.update', $this->product), [
                'sales_margin' => '29.32',
            ])
            ->assertRedirect()
            ->assertInertiaFlash('success');

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'sales_margin' => '29.32',
        ]);

        $activity = Activity::query()
            ->where('subject_type', Product::class)
            ->where('subject_id', $this->product->id)
            ->where('event', 'updated')
            ->latest('id')
            ->first();

        expect($activity)->not->toBeNull();
        expect($activity->properties['old']['sales_margin'] ?? null)->toBe('25.00');
        expect($activity->properties['attributes']['sales_margin'] ?? null)->toBe('29.32');
    });

    it('keeps the exact same whole-peso price across reloads after saving margin', function () {
        $this->product->update(['current_price' => '1766902.5000']);
        $this->variant->update(['current_price' => '1766902.5000']);

        $this->actingAs($this->adminUser)
            ->patch(route('prices.margin.update', $this->product), [
                'sales_margin' => '29.32',
            ])
            ->assertRedirect();

        // 1766902.5 / (1 - 0.2932) = 2499862.0543... → 2499862 en lecturas repetidas.
        foreach ([1, 2] as $_attempt) {
            $this->actingAs($this->adminUser)
                ->get(route('prices.index'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('products.data.0.sales_margin', '29.32')
                    ->where('products.data.0.sales_price', 2499862)
                    ->where('products.data.0.variants.0.sales_price', 2499862)
                );
        }
    });

    it('allows admin to clear sales_margin to null', function () {
        $this->actingAs($this->adminUser)
            ->patch(route('prices.margin.update', $this->product), [
                'sales_margin' => null,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'sales_margin' => null,
        ]);
    });

    it('does not clear sales_margin when the field is missing', function () {
        $this->actingAs($this->adminUser)
            ->patch(route('prices.margin.update', $this->product), [])
            ->assertSessionHasErrors('sales_margin');

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'sales_margin' => '25.00',
        ]);
    });

    it('allows sales_margin up to 99.99', function () {
        $this->actingAs($this->adminUser)
            ->patch(route('prices.margin.update', $this->product), [
                'sales_margin' => '99.99',
            ])
            ->assertRedirect()
            ->assertInertiaFlash('success');

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'sales_margin' => '99.99',
        ]);
    });

    it('rejects invalid sales_margin values', function (mixed $invalidMargin) {
        $this->actingAs($this->adminUser)
            ->patch(route('prices.margin.update', $this->product), [
                'sales_margin' => $invalidMargin,
            ])
            ->assertSessionHasErrors('sales_margin');
    })->with([
        'no numérico' => ['not-a-number'],
        'negativo' => [-1],
        'igual a 100' => [100],
        'tres decimales' => ['12.345'],
    ]);

    it('allows admin to set sales_margin to zero distinct from null', function () {
        $this->actingAs($this->adminUser)
            ->patch(route('prices.margin.update', $this->product), [
                'sales_margin' => '0',
            ])
            ->assertRedirect()
            ->assertInertiaFlash('success');

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'sales_margin' => '0.00',
        ]);
    });

    it('does not record a duplicate audit entry when saving the same margin', function () {
        $initialCount = Activity::query()
            ->where('subject_type', Product::class)
            ->where('subject_id', $this->product->id)
            ->where('event', 'updated')
            ->count();

        $this->actingAs($this->adminUser)
            ->patch(route('prices.margin.update', $this->product), [
                'sales_margin' => '25.00',
            ])
            ->assertRedirect();

        $afterCount = Activity::query()
            ->where('subject_type', Product::class)
            ->where('subject_id', $this->product->id)
            ->where('event', 'updated')
            ->count();

        expect($afterCount)->toBe($initialCount);
    });

    it('requires authentication to update sales_margin', function () {
        $this->patch(route('prices.margin.update', $this->product), [
            'sales_margin' => '30.00',
        ])->assertRedirect(route('login'));
    });

    it('forbids produccion and comercial from updating sales_margin', function (string $roleProp) {
        $this->actingAs($this->{$roleProp})
            ->patch(route('prices.margin.update', $this->product), [
                'sales_margin' => '30.00',
            ])
            ->assertForbidden();
    })->with([
        'producción' => ['productionUser'],
        'comercial' => ['comercialUser'],
    ]);
});

describe('previewMargin', function () {
    it('returns whole-peso preview prices without saving the margin', function () {
        $this->actingAs($this->adminUser)
            ->postJson(route('prices.margin.preview', $this->product), [
                'sales_margin' => '20.00',
            ])
            ->assertOk()
            ->assertExactJson([
                'product_sales_price' => 115,
                'variants' => [
                    [
                        'id' => $this->variant->id,
                        'sales_price' => 575,
                    ],
                ],
            ]);

        // No modifica el margen guardado.
        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'sales_margin' => '25.00',
        ]);
    });

    it('previews with null margin, null prices, and excludes inactive variants', function () {
        $inactiveVariant = ProductVariant::create([
            'product_id' => $this->product->id,
            'code' => 'VAR-INACT',
            'unit_of_measure_id' => $this->unit->id,
            'presentation_value' => 1.00,
            'presentation_label' => 'Galón',
            'current_cost' => 80.0000,
            'current_price' => 100.0000,
            'package_raw_material_id' => $this->variant->package_raw_material_id,
            'is_active' => false,
        ]);

        $noPriceVariant = ProductVariant::create([
            'product_id' => $this->product->id,
            'code' => 'VAR-NOPRICE',
            'unit_of_measure_id' => $this->unit->id,
            'presentation_value' => 10.00,
            'presentation_label' => 'Tambor',
            'current_cost' => null,
            'current_price' => null,
            'package_raw_material_id' => $this->variant->package_raw_material_id,
            'is_active' => true,
        ]);

        $this->product->update(['current_price' => null]);

        $this->actingAs($this->adminUser)
            ->postJson(route('prices.margin.preview', $this->product), [
                'sales_margin' => '0',
            ])
            ->assertOk()
            ->assertExactJson([
                'product_sales_price' => null,
                'variants' => [
                    [
                        'id' => $this->variant->id,
                        'sales_price' => 460,
                    ],
                    [
                        'id' => $noPriceVariant->id,
                        'sales_price' => null,
                    ],
                ],
            ]);

        expect($inactiveVariant->is_active)->toBeFalse();
    });

    it('validates sales_margin on preview', function () {
        $this->actingAs($this->adminUser)
            ->postJson(route('prices.margin.preview', $this->product), [
                'sales_margin' => '100',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sales_margin');
    });

    it('requires authentication to preview margin', function () {
        $this->postJson(route('prices.margin.preview', $this->product), [
            'sales_margin' => '20.00',
        ])->assertUnauthorized();
    });

    it('forbids produccion and comercial from previewing margin', function (string $roleProp) {
        $this->actingAs($this->{$roleProp})
            ->postJson(route('prices.margin.preview', $this->product), [
                'sales_margin' => '20.00',
            ])
            ->assertForbidden();
    })->with([
        'producción' => ['productionUser'],
        'comercial' => ['comercialUser'],
    ]);
});
