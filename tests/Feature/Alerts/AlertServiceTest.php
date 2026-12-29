<?php

declare(strict_types=1);

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\SystemRole;
use App\Jobs\RecalculateRawMaterialReferencePrice;
use App\Models\Alert;
use App\Models\InventoryBatch;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Alerts\AlertService;
use App\Services\Inventory\ManualInventoryMovementService;
use App\Services\RawMaterials\RawMaterialReferencePriceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);

    $this->unit = UnitOfMeasure::create([
        'code' => 'KG',
        'name' => 'Kilogramo',
        'symbol' => 'kg',
        'is_active' => true,
    ]);

    $this->category = RawMaterialCategory::create([
        'name' => 'Categoría alertas',
        'is_active' => true,
    ]);

    $this->warehouse = Warehouse::create([
        'name' => 'Bodega Alertas',
        'city' => 'Cali',
        'type' => 'factory',
        'is_active' => true,
    ]);

    $this->admin = User::factory()->create(['email_verified_at' => now()]);
    $this->admin->assignRole('admin');

    $this->productionUser = User::factory()->create(['email_verified_at' => now()]);
    $this->productionUser->assignRole(SystemRole::Production->value);

    $this->alertService = app(AlertService::class);
});

function createRawMaterialForAlerts(array $overrides = []): RawMaterial
{
    return RawMaterial::create([
        'code' => 'RM-ALERT-'.fake()->unique()->numerify('###'),
        'category_id' => test()->category->id,
        'unit_of_measure_id' => test()->unit->id,
        'current_price' => 100,
        'previous_price' => null,
        'minimum_stock' => 10,
        'alert_days_before_expiry' => 30,
        'price_variation_threshold' => null,
        'tracks_inventory' => true,
        'is_active' => true,
        ...$overrides,
    ]);
}

test('it creates a low stock alert when available stock is at or below minimum', function (): void {
    $rawMaterial = createRawMaterialForAlerts(['minimum_stock' => 2000]);

    InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => '1200.5',
        'remaining_quantity' => '1200.5',
        'unit_price' => 10,
        'entry_date' => now()->toDateString(),
    ]);

    $this->alertService->evaluateLowStock((int) $rawMaterial->id);

    $alert = Alert::query()->first();

    expect($alert)->not->toBeNull()
        ->and($alert->type)->toBe(AlertType::LowStock)
        ->and($alert->severity)->toBe(AlertSeverity::Medium)
        ->and($alert->message)->toBe("{$rawMaterial->code}: stock bajo (1.200,5 / mínimo 2.000)");
});

test('it raises the low stock alert from the minimum down, and as high when nothing is left', function (string $minimum, string $stock, ?AlertSeverity $severity): void {
    $rawMaterial = createRawMaterialForAlerts(['minimum_stock' => $minimum]);
    InventoryBatch::factory()->create([
        'raw_material_id' => $rawMaterial->id,
        'initial_quantity' => '20',
        'remaining_quantity' => $stock,
    ]);

    $this->alertService->evaluateLowStock((int) $rawMaterial->id);

    expect(Alert::query()->first()?->severity)->toBe($severity);
})->with([
    'apenas por encima del mínimo' => ['10', '10.0001', null],
    'justo en el mínimo' => ['10', '10', AlertSeverity::Medium],
    'sin existencias' => ['10', '0', AlertSeverity::High],
    'sin mínimo definido no avisa' => ['0', '0', null],
]);

test('a repeated alert is updated instead of duplicated, and a resolved one is not reopened', function (): void {
    $rawMaterial = createRawMaterialForAlerts(['minimum_stock' => 10]);
    $batch = InventoryBatch::factory()->create([
        'raw_material_id' => $rawMaterial->id,
        'initial_quantity' => '20',
        'remaining_quantity' => '8',
    ]);
    $this->alertService->evaluateLowStock((int) $rawMaterial->id);

    $batch->update(['remaining_quantity' => '0']);
    $this->alertService->evaluateLowStock((int) $rawMaterial->id);

    $alert = Alert::query()->sole();
    expect($alert->severity)->toBe(AlertSeverity::High)
        ->and($alert->message)->toBe("{$rawMaterial->code}: stock bajo (0 / mínimo 10)");

    // Alguien la resolvió y el problema sigue: se avisa de nuevo y la resuelta queda como estaba.
    $this->alertService->resolve($alert, (int) $this->admin->id);
    $batch->update(['remaining_quantity' => '3']);
    $this->alertService->evaluateLowStock((int) $rawMaterial->id);

    expect($alert->fresh()->message)->toBe("{$rawMaterial->code}: stock bajo (0 / mínimo 10)")
        ->and(Alert::query()->where('is_resolved', false)->sole()->message)->toBe("{$rawMaterial->code}: stock bajo (3 / mínimo 10)");
});

test('it auto resolves low stock alert when stock recovers', function (): void {
    $rawMaterial = createRawMaterialForAlerts(['minimum_stock' => 10]);

    $batch = InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => 8,
        'remaining_quantity' => 8,
        'unit_price' => 10,
        'entry_date' => now()->toDateString(),
    ]);

    $this->alertService->evaluateLowStock((int) $rawMaterial->id);
    expect(Alert::query()->where('is_resolved', false)->count())->toBe(1);

    $batch->update(['initial_quantity' => 20, 'remaining_quantity' => 20]);
    $this->alertService->evaluateLowStock((int) $rawMaterial->id);

    expect(Alert::query()->where('is_resolved', false)->count())->toBe(0)
        ->and(Alert::query()->where('is_resolved', true)->count())->toBe(1);
});

test('it creates expiry alerts for batches within alert window', function (): void {
    Carbon::setTestNow('2026-06-11');

    $rawMaterial = createRawMaterialForAlerts(['alert_days_before_expiry' => 30]);

    $batch = InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => 5,
        'remaining_quantity' => 5,
        'unit_price' => 10,
        'entry_date' => now()->toDateString(),
        'expiry_date' => now()->addDays(10)->toDateString(),
        'lot_number' => 'LOT-EXP-01',
    ]);

    $this->alertService->evaluateBatchExpiry((int) $batch->id);

    $alert = Alert::query()->first();

    expect($alert)->not->toBeNull()
        ->and($alert->type)->toBe(AlertType::UpcomingExpiration)
        ->and($alert->batch_id)->toBe($batch->id)
        ->and($alert->message)->toContain('vence el');

    Carbon::setTestNow();
});

// D-PV3: a las 20:30 del 13-oct en Bogotá ya es 14-oct en UTC. El umbral se cuenta desde el día de la planta, como día
// de calendario: con el «hoy» en UTC, un lote que vence hoy saldría vencido y el umbral llegaría un día más lejos.
test('it measures the expiry window from the plant day', function (string $expiryDate, ?AlertSeverity $severity, ?string $message): void {
    Carbon::setTestNow(Carbon::parse('2026-10-14 01:30:00', 'UTC'));

    $rawMaterial = createRawMaterialForAlerts(['alert_days_before_expiry' => 15]);

    $batch = InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => 5,
        'remaining_quantity' => 5,
        'unit_price' => 10,
        'entry_date' => '2026-10-01',
        'expiry_date' => $expiryDate,
        'lot_number' => 'LOT-BORDE',
    ]);

    $this->alertService->evaluateBatchExpiry((int) $batch->id);

    $alert = Alert::query()->where('type', AlertType::UpcomingExpiration)->where('is_resolved', false)->first();

    if ($severity === null) {
        expect($alert)->toBeNull();
    } else {
        expect($alert)->not->toBeNull()
            ->and($alert->severity)->toBe($severity)
            ->and($alert->message)->toContain($message);
    }

    Carbon::setTestNow();
})->with([
    'venció ayer' => ['2026-10-12', AlertSeverity::High, 'vencido desde 12/10/2026'],
    'vence hoy' => ['2026-10-13', AlertSeverity::Medium, 'vence el 13/10/2026'],
    'vence justo en el umbral' => ['2026-10-28', AlertSeverity::Medium, 'vence el 28/10/2026'],
    'un día después del umbral' => ['2026-10-29', null, null],
]);

test('it closes the expiry alert when the reason is gone', function (Closure $change): void {
    $rawMaterial = createRawMaterialForAlerts(['alert_days_before_expiry' => 30]);
    $batch = InventoryBatch::factory()->create([
        'raw_material_id' => $rawMaterial->id,
        'expiry_date' => now()->addDays(10)->toDateString(),
    ]);
    $this->alertService->evaluateBatchExpiry((int) $batch->id);
    expect(Alert::query()->sole()->is_resolved)->toBeFalse();

    $change($rawMaterial, $batch);
    $this->artisan('alerts:check-expiry')->assertSuccessful();

    expect(Alert::query()->sole()->is_resolved)->toBeTrue();
})->with([
    'se corrige la fecha del lote' => [fn (RawMaterial $rawMaterial, InventoryBatch $batch) => $batch->update(['expiry_date' => now()->addDays(60)->toDateString()])],
    'se desactiva la materia prima' => [fn (RawMaterial $rawMaterial, InventoryBatch $batch) => $rawMaterial->update(['is_active' => false])],
]);

test('it does not create price variation alert when threshold is not configured', function (): void {
    $rawMaterial = createRawMaterialForAlerts([
        'price_variation_threshold' => null,
        'current_price' => 120,
        'previous_price' => 100,
    ]);

    $this->alertService->evaluatePriceVariation($rawMaterial, '100', '120');

    expect(Alert::count())->toBe(0);
});

test('it creates price variation alert only for materials with configured threshold', function (string $newPrice, string $variation): void {
    $rawMaterial = createRawMaterialForAlerts(['price_variation_threshold' => 5]);

    $this->alertService->evaluatePriceVariation($rawMaterial, '1250.5000', $newPrice);

    $alert = Alert::query()->first();

    expect($alert)->not->toBeNull()
        ->and($alert->type)->toBe(AlertType::PriceVariation)
        ->and($alert->message)->toBe("{$rawMaterial->code}: {$variation}");
})->with([
    'sube' => ['1500.6000', '+20% ($1.250,5 → $1.500,6)'],
    'baja' => ['1000.4000', '-20% ($1.250,5 → $1.000,4)'],
]);

test('it alerts of a price variation above the threshold, and as high from twice the threshold', function (string $newPrice, ?AlertSeverity $severity): void {
    $rawMaterial = createRawMaterialForAlerts(['price_variation_threshold' => 5]);

    $this->alertService->evaluatePriceVariation($rawMaterial, '100', $newPrice);

    expect(Alert::query()->first()?->severity)->toBe($severity);
})->with([
    'justo en el umbral' => ['105', null],
    'apenas por encima' => ['105.01', AlertSeverity::Medium],
    'apenas por debajo del doble' => ['109.99', AlertSeverity::Medium],
    'justo en el doble' => ['110', AlertSeverity::High],
    'baja al doble' => ['90', AlertSeverity::High],
]);

test('it creates price variation alert via async job when reference price changes', function (): void {
    $rawMaterial = createRawMaterialForAlerts([
        'price_variation_threshold' => 5,
        'current_price' => 100,
        'previous_price' => null,
        'tracks_inventory' => true,
    ]);

    InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => 10,
        'remaining_quantity' => 10,
        'unit_price' => 100,
        'entry_date' => now()->toDateString(),
    ]);

    InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => 10,
        'remaining_quantity' => 10,
        'unit_price' => 150,
        'entry_date' => now()->toDateString(),
    ]);

    $job = new RecalculateRawMaterialReferencePrice((int) $rawMaterial->id);
    $job->handle(
        app(RawMaterialReferencePriceService::class),
        app(AlertService::class),
    );

    expect(Alert::query()
        ->where('type', AlertType::PriceVariation)
        ->where('is_resolved', false)
        ->exists())->toBeTrue();
});

test('it generates low stock alert after inventory exit movement', function (): void {
    $rawMaterial = createRawMaterialForAlerts(['minimum_stock' => 10]);

    $batch = InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => 15,
        'remaining_quantity' => 15,
        'unit_price' => 10,
        'entry_date' => now()->toDateString(),
    ]);

    app(ManualInventoryMovementService::class)->storeMovement([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'batch_id' => $batch->id,
        'type' => 'exit',
        'quantity' => 6,
        'movement_date' => now()->toDateString(),
    ], (int) $this->admin->id);

    expect(Alert::query()
        ->where('type', AlertType::LowStock)
        ->where('is_resolved', false)
        ->exists())->toBeTrue();
});

test('admin can view alerts index and resolve an alert', function (): void {
    $rawMaterial = createRawMaterialForAlerts();

    $alert = Alert::factory()->create([
        'type' => AlertType::LowStock,
        'raw_material_id' => $rawMaterial->id,
        'severity' => AlertSeverity::Medium,
        'message' => 'Alerta de prueba',
    ]);

    $this->actingAs($this->admin)
        ->get(route('alerts.index'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Alerts/Index')
            ->has('alerts.data', 1)
            ->where('stats.unresolved_count', 1));

    $this->actingAs($this->admin)
        ->patch(route('alerts.resolve', $alert))
        ->assertRedirect();

    $resolved = $alert->fresh();

    expect($resolved->is_resolved)->toBeTrue()
        ->and($resolved->resolved_by)->toBe($this->admin->id)
        ->and($resolved->resolved_at)->not->toBeNull();

    // Otra persona con la pantalla sin actualizar: queda quien la resolvió primero, y cuándo.
    $this->travel(1)->hours();
    $this->actingAs($this->productionUser)
        ->patch(route('alerts.resolve', $alert))
        ->assertRedirect();

    expect($alert->fresh()->resolved_by)->toBe($this->admin->id)
        ->and($alert->fresh()->resolved_at->equalTo($resolved->resolved_at))->toBeTrue();
});

// Producción resuelve desde el 2026-12-01: marca como registrados los avisos de SICOQ.
test('produccion can view and resolve the alerts it sees', function (): void {
    $rawMaterial = createRawMaterialForAlerts();

    $alert = Alert::factory()->create([
        'type' => AlertType::LowStock,
        'raw_material_id' => $rawMaterial->id,
        'severity' => AlertSeverity::Medium,
        'message' => 'Alerta de prueba',
    ]);

    $this->actingAs($this->productionUser)
        ->get(route('alerts.index'))
        ->assertSuccessful();

    $this->actingAs($this->productionUser)
        ->patch(route('alerts.resolve', $alert))
        ->assertRedirect();

    expect($alert->fresh()->is_resolved)->toBeTrue();
});

test('comercial user cannot access alerts module', function (): void {
    $commercial = User::factory()->create(['email_verified_at' => now()]);
    $commercial->assignRole(SystemRole::Commercial->value);

    $this->actingAs($commercial)
        ->get(route('alerts.index'))
        ->assertForbidden();
});

test('expiry scan command processes batches', function (): void {
    Carbon::setTestNow('2026-06-11');

    $rawMaterial = createRawMaterialForAlerts(['alert_days_before_expiry' => 30]);

    InventoryBatch::create([
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => 5,
        'remaining_quantity' => 5,
        'unit_price' => 10,
        'entry_date' => now()->toDateString(),
        'expiry_date' => now()->addDays(5)->toDateString(),
    ]);

    $this->artisan('alerts:check-expiry')->assertSuccessful();

    expect(Alert::query()->where('type', AlertType::UpcomingExpiration)->count())->toBe(1);

    Carbon::setTestNow();
});
