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
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use RuntimeException;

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

test('a new variant belongs to the product of the URL, not to the one sent', function () {
    [$user, $product] = setupVariantManagementDependencies();
    $other = Product::factory()->create();

    actingAs($user)
        ->post(route('products.variants.store', $product), [
            'product_id' => $other->id,
            'code' => '12345678',
            'presentation_value' => 1,
            'presentation_label' => '1 gal',
        ])
        ->assertSessionHasNoErrors();

    expect(ProductVariant::query()->where('code', '12345678')->sole()->product_id)->toBe($product->id);
});

test('a variant whose cost and price cannot be saved is not created', function () {
    [$user, $product] = setupVariantManagementDependencies();
    $product->update(['current_cost' => '10']);

    // Su costo y su precio se guardan después de crearla.
    $createdBeforeFailing = null;
    ProductVariant::updating(function () use (&$createdBeforeFailing): void {
        $createdBeforeFailing = ProductVariant::query()->count();

        throw new RuntimeException('falla al guardar el costo');
    });

    expect(fn () => $this->withoutExceptionHandling()->actingAs($user)->post(route('products.variants.store', $product), [
        'code' => '12345678',
        'presentation_value' => 1,
        'presentation_label' => '1 gal',
    ]))->toThrow(RuntimeException::class, 'falla al guardar el costo');

    expect($createdBeforeFailing)->toBe(1)
        ->and(ProductVariant::query()->count())->toBe(0);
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
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'unit_of_measure_id' => $uom->id, 'presentation_value' => 1, 'presentation_label' => '1 gal', 'current_cost' => '40', 'package_raw_material_id' => RawMaterial::factory()->create(['current_price' => null, 'category_id' => RawMaterialCategory::factory()->container()])->id]);
    $edit = fn (string $content, string $label) => actingAs($user)->patch(route('products.variants.update', [$product, $variant]), [
        'code' => $variant->code,
        'unit_of_measure_id' => $uom->id,
        'presentation_value' => $content,
        'presentation_label' => $label,
        'package_raw_material_id' => $variant->package_raw_material_id,
    ]);
    actingAs($user)->get(route('products.show', $product))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('product.variants.0.content_locked', false));

    $stock = FinishedInventory::create(['product_id' => $product->id, 'product_variant_id' => $variant->id, 'warehouse_id' => Warehouse::factory()->create()->id, 'quantity' => 0]);
    actingAs($user)->get(route('products.show', $product))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('product.variants.0.content_locked', true));

    $edit('5', 'Galón')->assertSessionHasErrors(['presentation_value' => UpdateProductVariantAction::HISTORY_LOCKS_CONTENT_MESSAGE]);
    expect($variant->fresh()->presentation_label)->toBe('1 gal');

    // El mismo contenido escrito de otra forma no lo cambia, ni borra el costo aunque el envase no tenga precio.
    $edit('1.0', 'Galón')->assertSessionHasNoErrors();
    expect($variant->fresh()->presentation_label)->toBe('Galón')
        ->and($variant->fresh()->current_cost)->toBe('40.0000');

    $stock->delete();
    $edit('5', 'Cuñete')->assertSessionHasNoErrors();
    expect((float) $variant->fresh()->presentation_value)->toBe(5.0);
});

test('the content does not change if the history appears after the form was validated', function () {
    [, $product, $uom] = setupVariantManagementDependencies();
    $created = ProductVariant::factory()->create(['product_id' => $product->id, 'unit_of_measure_id' => $uom->id, 'presentation_value' => 1, 'presentation_label' => '1 gal']);

    // Lo que vio la petición: todavía sin historial. El stock llega después.
    $validated = ProductVariant::query()->withExists(ProductVariant::HISTORY_RELATIONS)->findOrFail($created->id);
    expect($validated->contentChangeBlocked('5'))->toBeFalse();
    FinishedInventory::factory()->create(['product_variant_id' => $created->id]);

    expect(fn () => app(UpdateProductVariantAction::class)->execute($product, $validated, ['presentation_value' => '5', 'presentation_label' => 'Cuñete']))
        ->toThrow(ValidationException::class, UpdateProductVariantAction::HISTORY_LOCKS_CONTENT_MESSAGE);

    expect($created->fresh())
        ->presentation_value->toBe('1.0000')
        ->presentation_label->toBe('1 gal');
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
