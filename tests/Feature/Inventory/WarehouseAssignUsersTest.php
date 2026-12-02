<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
});

test('admin can view assign users page and it only lists active users', function () {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(SystemRole::Admin->value);

    $activeUser = User::factory()->create(['name' => 'Activo User', 'is_active' => true]);
    $inactiveUser = User::factory()->create(['name' => 'Inactivo User', 'is_active' => false]);
    $warehouse = Warehouse::factory()->create();

    $this->actingAs($admin)
        ->get(route('warehouses.assign-users.form', $warehouse))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Inventory/Warehouses/AssignUsers')
            ->has('users', 2) // $admin + $activeUser (both active)
            ->where('users', fn ($users) => collect($users)->contains('id', $activeUser->id)
                && ! collect($users)->contains('id', $inactiveUser->id)
            )
        );
});

test('admin can assign active users to a warehouse', function () {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(SystemRole::Admin->value);

    $user1 = User::factory()->create(['is_active' => true]);
    $user2 = User::factory()->create(['is_active' => true]);
    $warehouse = Warehouse::factory()->create();

    $this->actingAs($admin)
        ->post(route('warehouses.assign-users', $warehouse), [
            'users' => [
                ['user_id' => $user1->id, 'is_default' => true],
                ['user_id' => $user2->id, 'is_default' => false],
            ],
        ])
        ->assertRedirect(route('warehouses.show', $warehouse));

    expect($warehouse->fresh()->users)->toHaveCount(2);
});

test('non admin user cannot access assign users page or submit assignments', function () {
    $comercial = User::factory()->create();
    $comercial->assignRole(SystemRole::Commercial->value);
    $warehouse = Warehouse::factory()->create();

    $this->actingAs($comercial)
        ->get(route('warehouses.assign-users.form', $warehouse))
        ->assertForbidden();

    $this->actingAs($comercial)
        ->post(route('warehouses.assign-users', $warehouse), [
            'users' => [
                ['user_id' => $comercial->id],
            ],
        ])
        ->assertForbidden();
});

test('saving assignments keeps the warehouses of inactive users, including their default one', function () {
    $admin = userWithRole(SystemRole::Admin);
    $active = User::factory()->create(['is_active' => true]);
    $inactive = User::factory()->create(['is_active' => true]);
    $warehouse = Warehouse::factory()->create();
    $warehouse->users()->attach($inactive->id, ['is_default' => true]);
    $inactive->update(['is_active' => false]);

    // El formulario no lista al inactivo, así que nunca lo envía.
    $this->actingAs($admin)
        ->post(route('warehouses.assign-users', $warehouse), [
            'users' => [['user_id' => $active->id, 'is_default' => false]],
        ])
        ->assertRedirect(route('warehouses.show', $warehouse));

    $assigned = $warehouse->fresh()->users->keyBy('id');
    expect($assigned->keys()->sort()->values()->all())->toBe(collect([$active->id, $inactive->id])->sort()->values()->all())
        ->and((bool) $assigned[$inactive->id]->pivot->is_default)->toBeTrue();
});

test('assigning users leaves who entered, who left and the default warehouse in the audit', function () {
    $admin = userWithRole(SystemRole::Admin);
    $ana = User::factory()->create(['name' => 'Ana', 'is_active' => true]);
    $beto = User::factory()->create(['name' => 'Beto', 'is_active' => true]);
    $warehouse = Warehouse::factory()->create();
    $other = Warehouse::factory()->create();
    $warehouse->users()->attach($ana->id, ['is_default' => true]);
    $other->users()->attach($beto->id, ['is_default' => true]);

    $this->actingAs($admin)
        ->post(route('warehouses.assign-users', $warehouse), [
            'users' => [['user_id' => $beto->id, 'is_default' => true]],
        ])
        ->assertRedirect();

    $logs = Activity::query()->where('event', 'users_assigned')->get()->keyBy('subject_id');

    expect($logs)->toHaveCount(2)
        ->and($logs[$warehouse->id]->causer_id)->toBe($admin->id)
        ->and($logs[$warehouse->id]->log_name)->toBe('bodegas')
        ->and($logs[$warehouse->id]->properties->all())->toBe([
            'added_users' => "Beto ({$beto->email})",
            'removed_users' => "Ana ({$ana->email})",
            'default_users' => "Beto ({$beto->email})",
            // Ana la tenía por defecto y salió: también queda que la perdió.
            'no_longer_default_users' => "Ana ({$ana->email})",
        ])
        // La bodega por defecto anterior de Beto: se la quitó esta asignación.
        ->and($logs[$other->id]->properties->all())->toBe([
            'added_users' => null,
            'removed_users' => null,
            'default_users' => null,
            'no_longer_default_users' => "Beto ({$beto->email})",
        ])
        ->and((bool) $other->users()->sole()->pivot->is_default)->toBeFalse();
});

test('removing the default mark of a user that stays assigned is audited', function () {
    $admin = userWithRole(SystemRole::Admin);
    $ana = User::factory()->create(['name' => 'Ana', 'is_active' => true]);
    $warehouse = Warehouse::factory()->create();
    $warehouse->users()->attach($ana->id, ['is_default' => true]);

    $this->actingAs($admin)
        ->post(route('warehouses.assign-users', $warehouse), [
            'users' => [['user_id' => $ana->id, 'is_default' => false]],
        ]);

    expect(Activity::query()->where('event', 'users_assigned')->sole()->properties['no_longer_default_users'])->toBe("Ana ({$ana->email})");
});

test('saving the same assignments leaves nothing in the audit', function () {
    $admin = userWithRole(SystemRole::Admin);
    $ana = User::factory()->create(['is_active' => true]);
    $warehouse = Warehouse::factory()->create();
    $warehouse->users()->attach($ana->id, ['is_default' => true]);

    $this->actingAs($admin)
        ->post(route('warehouses.assign-users', $warehouse), [
            'users' => [['user_id' => $ana->id, 'is_default' => true]],
        ])
        ->assertRedirect();

    expect(Activity::query()->where('event', 'users_assigned')->exists())->toBeFalse();
});

test('saving assignments locks the warehouse and then the users before reading them', function () {
    $admin = userWithRole(SystemRole::Admin);
    $ana = User::factory()->create(['is_active' => true]);
    $warehouse = Warehouse::factory()->create();
    $tables = [];
    DB::listen(function ($query) use (&$tables): void {
        if (str_contains(strtolower($query->sql), 'for update') && preg_match('/from "(warehouses|users)"/', $query->sql, $match) === 1) {
            $tables[] = $match[1];
        }
    });

    $this->actingAs($admin)->post(route('warehouses.assign-users', $warehouse), [
        'users' => [['user_id' => $ana->id, 'is_default' => true]],
    ])->assertSessionHasNoErrors();

    expect($tables)->toBe(['warehouses', 'users']);
})->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'SQLite no tiene bloqueo de filas: solo se mide en PostgreSQL.');
