<?php

declare(strict_types=1);

use App\Enums\AlertType;
use App\Enums\SystemRole;
use App\Models\Alert;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderConsumptionReason;
use App\Models\ProductionOrderDetail;
use App\Models\RawMaterial;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Alerts\AlertService;
use App\Services\RawMaterials\RawMaterialUsageService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;

/**
 * @property Warehouse $warehouse
 * @property UnitOfMeasure $unit
 * @property RawMaterial $rawMaterial
 * @property User $admin
 */
uses(RefreshDatabase::class);

describe('Raw Material Destroy', function () {
    beforeEach(function () {
        if (Role::count() === 0) {
            $this->seed(RolePermissionSeeder::class);
        }

        $this->warehouse = Warehouse::create([
            'name' => 'Test Warehouse',
            'city' => 'Test City',
            'type' => 'factory',
        ]);

        $this->unit = UnitOfMeasure::create([
            'code' => 'kg',
            'name' => 'Kilogramo',
            'symbol' => 'kg',
        ]);

        $this->rawMaterial = RawMaterial::create([
            'code' => 'MP001',
            'unit_of_measure_id' => $this->unit->id,
            'current_price' => 100.00,
            'minimum_stock' => 10,
            'alert_days_before_expiry' => 30,
            'is_active' => true,
        ]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    });

    it('deactivates raw material without activity when the user cannot delete permanently', function () {
        // Admin tiene raw_materials.deactivate pero no raw_materials.delete (docs/MATRIZ_RBAC.md).
        $response = $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect(route('raw-materials.index'));
        $response->assertInertiaFlash('success', 'Materia prima desactivada exitosamente (conserva historial).');
        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->rawMaterial->id,
            'is_active' => false,
        ]);
    });

    it('resolves the low stock alert when deactivating and raises it again when reactivating', function () {
        // Sin saldo y con mínimo 10: activa le corresponde la alerta; inactiva, ninguna.
        app(AlertService::class)->evaluateLowStock($this->rawMaterial->id);
        $openAlerts = fn (): int => Alert::query()
            ->where('type', AlertType::LowStock)
            ->where('raw_material_id', $this->rawMaterial->id)
            ->where('is_resolved', false)
            ->count();
        expect($openAlerts())->toBe(1);

        $this->actingAs($this->admin)->delete(route('raw-materials.destroy', $this->rawMaterial));
        expect($this->rawMaterial->fresh()->is_active)->toBeFalse()
            ->and($openAlerts())->toBe(0);

        $this->actingAs($this->admin)->patch(route('raw-materials.reactivate', $this->rawMaterial));
        expect($this->rawMaterial->fresh()->is_active)->toBeTrue()
            ->and($openAlerts())->toBe(1);
    });

    it('allows super-admin to physically delete raw material without activity', function () {
        $superAdmin = userWithRole(SystemRole::SuperAdmin);

        $response = $this->actingAs($superAdmin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect(route('raw-materials.index'));
        $response->assertInertiaFlash('success', 'Materia prima eliminada físicamente exitosamente.');
        $this->assertDatabaseMissing('raw_materials', ['id' => $this->rawMaterial->id]);
    });

    it('blocks deletion if raw material has batches with remaining_quantity > 0', function () {
        // Crear un batch con stock disponible
        InventoryBatch::create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'initial_quantity' => 100,
            'remaining_quantity' => 50, // > 0
            'unit_price' => 10.00,
            'entry_date' => now()->subDays(10),
        ]);

        $response = $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect();
        $response->assertInertiaFlash('error');

        // Verificar que NO fue eliminado ni desactivado
        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->rawMaterial->id,
            'is_active' => true,
        ]);
    });

    it('allows deactivation if all batches have remaining_quantity = 0', function () {
        // Crear batches agotados
        InventoryBatch::create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'initial_quantity' => 100,
            'remaining_quantity' => 0, // Agotado
            'unit_price' => 10.00,
            'entry_date' => now()->subDays(30),
        ]);

        InventoryBatch::create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'initial_quantity' => 50,
            'remaining_quantity' => 0, // Agotado
            'unit_price' => 12.00,
            'entry_date' => now()->subDays(15),
        ]);

        $response = $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect(route('raw-materials.index'));

        // Verificar desactivación
        $this->assertFalse((bool) $this->rawMaterial->fresh()->is_active);
    });

    it('blocks deletion if at least one batch has remaining_quantity > 0', function () {
        // Batch agotado
        InventoryBatch::create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'initial_quantity' => 100,
            'remaining_quantity' => 0,
            'unit_price' => 10.00,
            'entry_date' => now()->subDays(30),
        ]);

        // Batch con stock
        InventoryBatch::create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'initial_quantity' => 50,
            'remaining_quantity' => 25, // > 0
            'unit_price' => 12.00,
            'entry_date' => now()->subDays(15),
        ]);

        $response = $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect();
        $response->assertInertiaFlash('error');

        // Verificar que NO fue eliminado ni desactivado
        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->rawMaterial->id,
            'is_active' => true,
        ]);
    });

    it('forbids non-admin to delete raw materials', function () {
        $user = User::factory()->create();
        $user->assignRole(SystemRole::Production->value);

        $response = $this->actingAs($user)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertForbidden();
    });

    it('allows deactivation when raw material has inventory movements', function () {
        InventoryMovement::create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => 'entry',
            'quantity' => 100,
            'cost_price' => 10.00,
            'movement_date' => now()->subDays(10),
            'created_by' => $this->admin->id,
        ]);

        $response = $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect(route('raw-materials.index'));
        $response->assertInertiaFlash('success', 'Materia prima desactivada exitosamente (conserva historial).');
        $this->assertFalse((bool) $this->rawMaterial->fresh()->is_active);
    });

    it('allows deactivation when raw material has formula details', function () {
        $productCategory = ProductCategory::create(['name' => 'Test Category']);

        $product = Product::create([
            'name' => 'Test Product',
            'category_id' => $productCategory->id,
            'unit_of_measure_id' => $this->unit->id,
            'is_active' => true,
        ]);

        $formula = Formula::create([
            'product_id' => $product->id,
            'version' => 1,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        FormulaDetail::create([
            'formula_id' => $formula->id,
            'raw_material_id' => $this->rawMaterial->id,
            'quantity' => 50,
            'unit_of_measure_id' => $this->unit->id,
            'step_order' => 1,
        ]);

        $response = $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect(route('raw-materials.index'));
        $response->assertInertiaFlash('success', 'Materia prima desactivada exitosamente (conserva historial).');
        $this->assertFalse((bool) $this->rawMaterial->fresh()->is_active);
    });

    it('deactivates instead of deleting when raw material has production order details', function () {
        $productCategory = ProductCategory::create(['name' => 'Test Category']);

        $product = Product::create([
            'name' => 'Test Product 2',
            'category_id' => $productCategory->id,
            'unit_of_measure_id' => $this->unit->id,
            'is_active' => true,
        ]);

        $formula = Formula::create([
            'product_id' => $product->id,
            'version' => 1,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $productionOrder = ProductionOrder::create([
            'order_number' => 'OP-001',
            'lot_number' => fake()->unique()->numberBetween(100000, 999999),
            'product_id' => $product->id,
            'formula_id' => $formula->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity' => 100,
            'status' => 'pending',
            'planned_date' => now()->addDays(5),
            'created_by' => $this->admin->id,
        ]);

        ProductionOrderDetail::create([
            'production_order_id' => $productionOrder->id,
            'raw_material_id' => $this->rawMaterial->id,
            'step_order' => 1,
            'planned_quantity' => 50,
            'unit_cost' => 10.00,
            'total_cost' => 500.00,
        ]);

        $response = $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect(route('raw-materials.index'));
        $response->assertInertiaFlash('success', 'Materia prima desactivada exitosamente (conserva historial).');
        $this->assertFalse((bool) $this->rawMaterial->fresh()->is_active);
    });

    it('blocks action when raw material is already inactive', function () {
        InventoryMovement::create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => 'entry',
            'quantity' => 100,
            'cost_price' => 10.00,
            'movement_date' => now()->subDays(10),
            'created_by' => $this->admin->id,
        ]);

        $this->rawMaterial->update(['is_active' => false]);

        $response = $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial));

        $response->assertRedirect();
        $response->assertInertiaFlash('error');

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->rawMaterial->id,
            'is_active' => false,
        ]);
    });

    it('deactivates when the foreign key rejects a deletion the usage list did not foresee', function () {
        // Un motivo de sobreconsumo apunta a la materia prima, pero no está en la lista de usos: solo lo frena la base.
        ProductionOrderConsumptionReason::create([
            'production_order_id' => ProductionOrder::factory()->create()->id,
            'raw_material_id' => $this->rawMaterial->id,
            'reason' => 'Se derramó',
            'created_by' => $this->admin->id,
        ]);
        expect(app(RawMaterialUsageService::class)->hasActivity($this->rawMaterial->fresh()))->toBeFalse();

        $this->actingAs(userWithRole(SystemRole::SuperAdmin))
            ->delete(route('raw-materials.destroy', $this->rawMaterial))
            ->assertRedirect(route('raw-materials.index'))
            ->assertInertiaFlash('success', 'Materia prima desactivada exitosamente (conserva historial).');

        expect($this->rawMaterial->fresh()?->is_active)->toBeFalse();
    });

    it('tells an inactive raw material with history apart from one that is only inactive', function () {
        $this->rawMaterial->update(['is_active' => false]);

        $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial))
            ->assertInertiaFlash('error', 'La materia prima ya se encuentra inactiva.');

        InventoryBatch::factory()->create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'remaining_quantity' => 0,
        ]);

        $this->actingAs($this->admin)
            ->delete(route('raw-materials.destroy', $this->rawMaterial))
            ->assertInertiaFlash('error', 'La materia prima tiene historial: no se puede eliminar y ya se encuentra inactiva.');

        expect($this->rawMaterial->fresh()?->is_active)->toBeFalse();
    });

    it('explains that a batch with stock blocks both deactivating and deleting', function (SystemRole $role) {
        InventoryBatch::factory()->create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'remaining_quantity' => 50,
        ]);

        $this->actingAs(userWithRole($role))
            ->delete(route('raw-materials.destroy', $this->rawMaterial))
            ->assertInertiaFlash('error', 'No se puede desactivar ni eliminar la materia prima porque tiene lotes activos con stock disponible.');

        expect($this->rawMaterial->fresh()?->is_active)->toBeTrue();
    })->with([SystemRole::Admin, SystemRole::SuperAdmin]);

    it('keeps the state when the low stock review fails', function (bool $isActive, string $method, string $route) {
        $this->rawMaterial->update(['is_active' => $isActive]);
        $this->mock(AlertService::class)
            ->shouldReceive('evaluateLowStock')->once()->andThrow(new RuntimeException('Falló la alerta'));

        expect(fn () => $this->withoutExceptionHandling()->actingAs($this->admin)->{$method}(route($route, $this->rawMaterial)))
            ->toThrow(RuntimeException::class, 'Falló la alerta');

        expect($this->rawMaterial->fresh()->is_active)->toBe($isActive);
    })->with([
        'deactivating' => [true, 'delete', 'raw-materials.destroy'],
        'reactivating' => [false, 'patch', 'raw-materials.reactivate'],
    ]);

    it('only warns when reactivating a raw material that is already active', function () {
        $this->actingAs($this->admin)
            ->patch(route('raw-materials.reactivate', $this->rawMaterial))
            ->assertInertiaFlash('error', 'La materia prima ya se encuentra activa.');

        // Sin saldo y con mínimo 10, revisar la alerta la habría creado.
        expect($this->rawMaterial->fresh()->is_active)->toBeTrue()
            ->and(Alert::query()->where('raw_material_id', $this->rawMaterial->id)->exists())->toBeFalse();
    });

    // Carrera: otra persona cambia el estado después de que la petición leyó la materia prima y antes de que la bloquee.
    it('decides with the locked row and not with what the request read', function (bool $isActive, string $method, string $route, string $message) {
        $this->rawMaterial->update(['is_active' => $isActive]);
        $changed = false;
        RawMaterial::retrieved(function (RawMaterial $read) use (&$changed, $isActive): void {
            if (! $changed) {
                $changed = true;
                DB::table('raw_materials')->where('id', $read->id)->update(['is_active' => ! $isActive]);
            }
        });

        $this->actingAs($this->admin)
            ->{$method}(route($route, $this->rawMaterial))
            ->assertInertiaFlash('error', $message);

        expect($this->rawMaterial->fresh()->is_active)->toBe(! $isActive);
    })->with([
        'deactivating' => [true, 'delete', 'raw-materials.destroy', 'La materia prima ya se encuentra inactiva.'],
        'reactivating' => [false, 'patch', 'raw-materials.reactivate', 'La materia prima ya se encuentra activa.'],
    ]);

    it('locks the raw material before checking its batches and history', function () {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->actingAs($this->admin)->delete(route('raw-materials.destroy', $this->rawMaterial));

        $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "raw_materials"') && str_contains($sql, 'for update'));
        $check = collect($queries)->search(fn (string $sql): bool => str_contains($sql, '"inventory_batches"'));

        expect($lock)->not->toBeFalse()
            ->and($check)->toBeGreaterThan($lock);
    })->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'SQLite no tiene bloqueo de filas: solo se mide en PostgreSQL.');

    it('locks the raw material when reactivating it', function () {
        $this->rawMaterial->update(['is_active' => false]);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->actingAs($this->admin)->patch(route('raw-materials.reactivate', $this->rawMaterial));

        $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "raw_materials"') && str_contains($sql, 'for update'));
        $update = collect($queries)->search(fn (string $sql): bool => str_starts_with($sql, 'update "raw_materials"'));

        expect($lock)->not->toBeFalse()
            ->and($update)->toBeGreaterThan($lock);
    })->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'SQLite no tiene bloqueo de filas: solo se mide en PostgreSQL.');

    it('index correctly computes has_available_stock and has_activity under different conditions', function () {
        // 1. Sin actividad
        $response = $this->actingAs($this->admin)
            ->get(route('raw-materials.index'));

        $response->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Inventory/RawMaterials/Index')
                ->where('rawMaterials.data.0.has_available_stock', false)
                ->where('rawMaterials.data.0.has_activity', false)
            );

        // 2. Con stock disponible (> 0)
        $batch = InventoryBatch::factory()->create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'remaining_quantity' => 50,
        ]);

        $responseWithStock = $this->actingAs($this->admin)
            ->get(route('raw-materials.index'));

        $responseWithStock->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Inventory/RawMaterials/Index')
                ->where('rawMaterials.data.0.has_available_stock', true)
                ->where('rawMaterials.data.0.has_activity', true)
            );

        // 3. Con lote agotado (stock = 0, pero conserva historial)
        $batch->update(['remaining_quantity' => 0]);

        $responseExhausted = $this->actingAs($this->admin)
            ->get(route('raw-materials.index'));

        $responseExhausted->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Inventory/RawMaterials/Index')
                ->where('rawMaterials.data.0.has_available_stock', false)
                ->where('rawMaterials.data.0.has_activity', true)
            );
    });

    it('show correctly computes hasAvailableStock and hasActivity under different conditions', function () {
        // 1. Sin actividad
        $response = $this->actingAs($this->admin)
            ->get(route('raw-materials.show', $this->rawMaterial));

        $response->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Inventory/RawMaterials/Show')
                ->where('hasAvailableStock', false)
                ->where('hasActivity', false)
            );

        // 2. Con stock disponible (> 0)
        $batch = InventoryBatch::factory()->create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'remaining_quantity' => 50,
        ]);

        $responseWithStock = $this->actingAs($this->admin)
            ->get(route('raw-materials.show', $this->rawMaterial));

        $responseWithStock->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Inventory/RawMaterials/Show')
                ->where('hasAvailableStock', true)
                ->where('hasActivity', true)
            );

        // 3. Con lote agotado (stock = 0, pero conserva historial)
        $batch->update(['remaining_quantity' => 0]);

        $responseExhausted = $this->actingAs($this->admin)
            ->get(route('raw-materials.show', $this->rawMaterial));

        $responseExhausted->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Inventory/RawMaterials/Show')
                ->where('hasAvailableStock', false)
                ->where('hasActivity', true)
            );
    });

    it('tells apart deactivating from deleting permanently in the index and the show page', function () {
        // Admin desactiva pero no borra: sin historial, «eliminar» la desactivaría, así que la pantalla debe decir «Desactivar».
        $this->actingAs($this->admin)
            ->get(route('raw-materials.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rawMaterials.data.0.has_activity', false)
                ->where('rawMaterials.data.0.can.delete', true)
                ->where('rawMaterials.data.0.can.deletePermanently', false)
            );

        $this->actingAs($this->admin)
            ->get(route('raw-materials.show', $this->rawMaterial))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.delete', true)
                ->where('can.deletePermanently', false)
            );

        // Super-admin borra solo lo que nunca se usó.
        $superAdmin = userWithRole(SystemRole::SuperAdmin);

        $this->actingAs($superAdmin)
            ->get(route('raw-materials.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rawMaterials.data.0.can.deletePermanently', true));

        $this->actingAs($superAdmin)
            ->get(route('raw-materials.show', $this->rawMaterial))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.deletePermanently', true));

        InventoryBatch::factory()->create([
            'raw_material_id' => $this->rawMaterial->id,
            'warehouse_id' => $this->warehouse->id,
            'remaining_quantity' => 0,
        ]);

        $this->actingAs($superAdmin)
            ->get(route('raw-materials.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rawMaterials.data.0.can.deletePermanently', false));

        $this->actingAs($superAdmin)
            ->get(route('raw-materials.show', $this->rawMaterial))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.deletePermanently', false));
    });
});
