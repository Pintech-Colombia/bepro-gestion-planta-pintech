<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\FinishedInventory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $this->unit = UnitOfMeasure::create([
        'code' => 'und',
        'name' => 'Unidad',
        'symbol' => 'und',
    ]);

    $this->category = ProductCategory::create([
        'name' => 'Categoría PT',
    ]);

    $this->product = Product::create([
        'name' => 'Esmalte PT',
        'category_id' => $this->category->id,
        'unit_of_measure_id' => $this->unit->id,
        'is_active' => true,
    ]);

    $this->variant = ProductVariant::create([
        'product_id' => $this->product->id,
        'code' => 'PT-001-GAL',
        'unit_of_measure_id' => $this->unit->id,
        'presentation_value' => 1,
        'presentation_label' => 'Galón',
        'is_active' => true,
    ]);

    $this->warehouseVisible = Warehouse::factory()->storage()->create(['name' => 'Bodega Norte']);
    $this->warehouseHidden = Warehouse::factory()->storage()->create(['name' => 'Bodega Sur']);

    FinishedInventory::create([
        'product_id' => $this->product->id,
        'product_variant_id' => $this->variant->id,
        'warehouse_id' => $this->warehouseVisible->id,
        'quantity' => 120,
    ]);

    FinishedInventory::create([
        'product_id' => $this->product->id,
        'product_variant_id' => $this->variant->id,
        'warehouse_id' => $this->warehouseHidden->id,
        'quantity' => 50,
    ]);

    $this->admin = User::factory()->create(['email_verified_at' => now()]);
    $this->admin->assignRole('admin');

    $this->comercial = User::factory()->create(['email_verified_at' => now()]);
    $this->comercial->assignRole(SystemRole::Commercial->value);
    $this->comercial->warehouses()->attach($this->warehouseVisible->id);

    $this->produccion = User::factory()->create(['email_verified_at' => now()]);
    $this->produccion->assignRole(SystemRole::Production->value);
});

it('allows admin to view finished inventory index with all stock rows', function (): void {
    $this->actingAs($this->admin)
        ->get(route('finished-inventory.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Inventory/FinishedInventory/Index')
            ->has('inventory.data', 2)
        );
});

it('shows the stock of every active warehouse, also the ones not assigned', function (): void {
    $this->actingAs($this->comercial)
        ->get(route('finished-inventory.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('inventory.data', 2)
            ->has('warehouseOptions', 2)
        );
});

it('forbids unauthenticated access to finished inventory', function (): void {
    $this->get(route('finished-inventory.index'))
        ->assertRedirect(route('login'));
});

it('no longer sends finished inventory rows on product show, only the permission to open the module', function (): void {
    // El stock vive en Inventario de PT; la ficha solo enlaza al módulo filtrado por el producto.
    $this->actingAs($this->comercial)
        ->get(route('products.show', $this->product))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('finishedInventory')
            ->where('can.viewFinishedInventory', true)
        );
});

it('shows the stock of every warehouse on the price list for comercial', function (): void {
    $this->actingAs($this->comercial)
        ->get(route('prices.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Prices/Index')
            ->has('products.data.0.variants', 1)
            ->where('products.data.0.variants.0.available_stock', 170)
        );
});

it('leaves the stock of an inactive warehouse out of the price list', function (): void {
    $this->warehouseHidden->update(['is_active' => false]);

    $this->actingAs($this->comercial)
        ->get(route('prices.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.data.0.variants.0.available_stock', 120)
        );
});

it('lists the newest rows first, 20 per page', function (): void {
    $variants = ProductVariant::factory()->count(20)->create([
        'product_id' => $this->product->id,
        'unit_of_measure_id' => $this->unit->id,
    ]);
    foreach ($variants as $variant) {
        FinishedInventory::create([
            'product_id' => $this->product->id,
            'product_variant_id' => $variant->id,
            'warehouse_id' => $this->warehouseVisible->id,
            'quantity' => 1,
        ]);
    }

    $ids = fn (int $page): array => array_column(
        $this->actingAs($this->admin)
            ->get(route('finished-inventory.index', ['page' => $page]))
            ->assertOk()
            ->viewData('page')['props']['inventory']['data'],
        'id',
    );
    $newestFirst = FinishedInventory::query()->pluck('id')->sortDesc()->values();

    expect($newestFirst)->toHaveCount(22)
        ->and($ids(1))->toBe($newestFirst->take(20)->all())
        ->and($ids(2))->toBe($newestFirst->skip(20)->values()->all());
});

it('filters the stock by a warehouse that is not assigned', function (): void {
    $this->actingAs($this->comercial)
        ->get(route('finished-inventory.index', [
            'warehouse_id' => $this->warehouseHidden->id,
        ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('inventory.data', 1)
            ->where('inventory.data.0.quantity', 50)
        );
});

it('allows produccion to view finished inventory index', function (): void {
    $this->produccion->warehouses()->attach($this->warehouseVisible->id);

    $this->actingAs($this->produccion)
        ->get(route('finished-inventory.index'))
        ->assertOk();
});
