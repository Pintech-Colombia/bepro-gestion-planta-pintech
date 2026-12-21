<?php

declare(strict_types=1);

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\SystemRole;
use App\Enums\WarehouseType;
use App\Models\Alert;
use App\Models\InventoryBatch;
use App\Models\RawMaterial;
use App\Models\Warehouse;
use App\Services\TimezoneService;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * La campana del encabezado lee `unresolvedAlertsCount` y `recentAlerts` en cualquier pantalla, no solo en el dashboard.
 */
beforeEach(function (): void {
    $this->alert = Alert::factory()->create([
        'type' => AlertType::LowStock,
        'raw_material_id' => RawMaterial::factory()->create(['code' => 'MP-BELL-01'])->id,
        'severity' => AlertSeverity::High,
        'message' => 'MP-BELL-01: stock bajo (1 / mínimo 5)',
    ]);
});

it('entrega las alertas pendientes a quien tiene alerts.view', function () {
    actingAsRole(SystemRole::Production);

    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('unresolvedAlertsCount', 1)
            ->has('recentAlerts', 1, fn (Assert $alert) => $alert
                ->where('id', $this->alert->id)
                ->where('severity', AlertSeverity::High->value)
                ->where('message', 'MP-BELL-01: stock bajo (1 / mínimo 5)')
                ->etc()));
});

it('no entrega alertas a quien no tiene alerts.view', function () {
    actingAsRole(SystemRole::Operator);

    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('unresolvedAlertsCount', 0)
            ->where('recentAlerts', []));
});

it('muestra las cinco más nuevas y cuenta solo las pendientes que el usuario ve', function () {
    $newer = Alert::factory()->count(5)->create(['type' => AlertType::LowStock]);
    Alert::factory()->resolved()->create(['type' => AlertType::LowStock]);
    Alert::factory()->create(['type' => AlertType::PriceVariation]);
    actingAsRole(SystemRole::Production);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('unresolvedAlertsCount', 6)
            ->where('recentAlerts', fn ($alerts) => collect($alerts)->pluck('id')->all() === $newer->pluck('id')->reverse()->values()->all())
            ->where('alerts.low_stock', 6)
            ->where('alerts.price_variation', 0));
});

it('cuenta en el tablero las alertas pendientes de cada tipo', function () {
    // Cada tipo con un conteo distinto: uno en 0, o puesto en la casilla de otro, se nota.
    $this->alert->delete();
    $expected = [];

    foreach (AlertType::cases() as $index => $type) {
        Alert::factory()->count($index + 1)->create(['type' => $type]);
        $expected[$type->value] = $index + 1;
    }

    actingAsRole(SystemRole::Admin);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('alerts', $expected));
});

it('avisa en pantalla una sola vez de la alerta que se acaba de crear', function () {
    $batch = InventoryBatch::factory()->create([
        'raw_material_id' => RawMaterial::factory()->create(['code' => 'MP-NEW-01', 'minimum_stock' => '5'])->id,
        'warehouse_id' => Warehouse::factory()->create(['type' => WarehouseType::Factory])->id,
        'entry_date' => '2026-01-01',
        'initial_quantity' => '10',
        'remaining_quantity' => '10',
    ]);
    actingAsRole(SystemRole::Admin);

    $this->post(route('inventory-movements.store'), [
        'raw_material_id' => $batch->raw_material_id,
        'warehouse_id' => $batch->warehouse_id,
        'batch_id' => $batch->id,
        'type' => 'exit',
        'quantity' => '6',
        'movement_date' => app(TimezoneService::class)->todayInPlant(),
        'notes' => 'Salida de prueba',
    ])->assertSessionHasNoErrors();

    $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page
        ->has('newAlerts', 1)
        ->where('newAlerts.0.message', 'MP-NEW-01: stock bajo (4 / mínimo 5)'));
    $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('newAlerts', []));
});
