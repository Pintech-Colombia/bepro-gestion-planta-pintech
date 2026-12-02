<?php

declare(strict_types=1);

namespace Tests\Feature\Products;

use App\Actions\Products\UpdateProductVariantAction;
use App\Enums\SystemRole;
use App\Models\FinishedInventory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function setupVariantManagementDependencies(): array
{
    test()->seed(RolePermissionSeeder::class);

    $user = User::factory()->create();
    $user->assignRole('admin');

    $category = ProductCategory::factory()->create(['name' => 'Arquitectura']);
    $uom = UnitOfMeasure::factory()->create(['code' => 'GAL', 'name' => 'Galón', 'symbol' => 'gal']);

    $product = Product::factory()->create([
        'name' => 'Vinil Base',
        'category_id' => $category->id,
        'unit_of_measure_id' => $uom->id,
        'price_threshold' => 3,
    ]);

    return [$user, $product, $uom];
}

test('admin can create a product variant', function () {
    [$user, $product, $uom] = setupVariantManagementDependencies();

    actingAs($user)
        ->post(route('products.variants.store', $product), [
            'code' => '12345678',
            'unit_of_measure_id' => $uom->id,
            'presentation_value' => 1,
            'presentation_label' => '1 gal',
            'is_active' => true,
        ])
        ->assertRedirect(route('products.show', $product));

    $this->assertDatabaseHas('product_variants', [
        'product_id' => $product->id,
        'code' => '12345678',
        'presentation_label' => '1 gal',
    ]);
});

test('admin can update a product variant', function () {
    [$user, $product, $uom] = setupVariantManagementDependencies();

    $variant = ProductVariant::factory()->create([
        'product_id' => $product->id,
        'code' => '12345678',
        'unit_of_measure_id' => $uom->id,
        'presentation_value' => 1,
        'presentation_label' => '1 gal',
        'is_active' => true,
    ]);

    actingAs($user)
        ->patch(route('products.variants.update', [$product, $variant]), [
            'code' => '87654321',
            'unit_of_measure_id' => $uom->id,
            'presentation_value' => 1,
            'presentation_label' => '1 gal',
            'is_active' => true,
        ])
        ->assertRedirect(route('products.show', $product));

    $variant->refresh();

    expect($variant->code)->toBe('87654321');
});

test('the content of a presentation with history does not change, the rest does', function () {
    [$user, $product, $uom] = setupVariantManagementDependencies();
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'unit_of_measure_id' => $uom->id, 'presentation_value' => null, 'presentation_label' => '1 gal', 'current_cost' => '40', 'package_raw_material_id' => RawMaterial::factory()->create(['current_price' => null, 'category_id' => RawMaterialCategory::factory()->container()])->id]);
    $edit = fn (string $content, string $label) => actingAs($user)->patch(route('products.variants.update', [$product, $variant]), [
        'code' => $variant->code,
        'unit_of_measure_id' => $uom->id,
        'presentation_value' => $content,
        'presentation_label' => $label,
        'package_raw_material_id' => $variant->package_raw_material_id,
    ]);
    $stock = FinishedInventory::create(['product_id' => $product->id, 'product_variant_id' => $variant->id, 'warehouse_id' => Warehouse::factory()->create()->id, 'quantity' => 0]);

    $edit('5', 'Galón')->assertSessionHasErrors(['presentation_value' => UpdateProductVariantAction::HISTORY_LOCKS_CONTENT_MESSAGE]);
    expect($variant->fresh()->presentation_label)->toBe('1 gal');
    actingAs($user)->get(route('products.show', $product))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('product.variants.0.content_locked', false));

    // Sin valor cuenta 1 galón: escribirlo no cambia el contenido, ni borra el costo aunque el envase no tenga precio.
    $edit('1', 'Galón')->assertSessionHasNoErrors();
    expect($variant->fresh()->presentation_label)->toBe('Galón')
        ->and($variant->fresh()->current_cost)->toBe('40.0000');
    actingAs($user)->get(route('products.show', $product))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('product.variants.0.content_locked', true));

    $stock->delete();
    $edit('5', 'Cuñete')->assertSessionHasNoErrors();
    expect((float) $variant->fresh()->presentation_value)->toBe(5.0);
});

test('admin can delete a product variant', function () {
    [$user, $product, $uom] = setupVariantManagementDependencies();

    $variant = ProductVariant::factory()->create([
        'product_id' => $product->id,
        'code' => '12345678',
        'unit_of_measure_id' => $uom->id,
        'presentation_value' => 1,
        'presentation_label' => '1 gal',
        'is_active' => true,
    ]);

    actingAs($user)
        ->delete(route('products.variants.destroy', [$product, $variant]))
        ->assertRedirect(route('products.show', $product));

    $this->assertDatabaseMissing('product_variants', [
        'id' => $variant->id,
    ]);
});

test('produccion can manage variants but comercial cannot', function () {
    [, $product] = setupVariantManagementDependencies();

    // Producción supera la autorización y llega a la validación (payload vacío).
    actingAs(userWithRole(SystemRole::Production))
        ->post(route('products.variants.store', $product), [])
        ->assertSessionHasErrors();

    actingAs(userWithRole(SystemRole::Commercial))
        ->post(route('products.variants.store', $product), [])
        ->assertForbidden();
});

// Auditoría 3.6, PR 5: PRD-02 · P5-2. Una presentación cabe hasta 1.000 galones, la unidad del producto.
test('the presentation size is capped at 1000 gallons', function (string $value, bool $valid) {
    [$user, $product, $uom] = setupVariantManagementDependencies();
    $existing = ProductVariant::factory()->create(['product_id' => $product->id, 'unit_of_measure_id' => $uom->id]);
    $payload = ['unit_of_measure_id' => $uom->id, 'presentation_value' => $value];

    $created = actingAs($user)->post(route('products.variants.store', $product), ['code' => 'GRANDE-1', 'presentation_label' => 'Presentación grande', ...$payload]);
    $updated = actingAs($user)->put(route('products.variants.update', [$product, $existing]), ['code' => $existing->code, 'presentation_label' => $existing->presentation_label, ...$payload]);

    foreach ([$created, $updated] as $response) {
        $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('presentation_value');
    }
})->with([
    'el tope' => ['1000', true],
    'por encima del tope' => ['1000.0001', false],
    '100 millones (antes, 500 en PostgreSQL)' => ['100000000', false],
]);
