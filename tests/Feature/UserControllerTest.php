<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\ProductionOrder;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Users\SignatureOptimizerService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

// ──────────────────────────────────────────────
// destroy()
// ──────────────────────────────────────────────

test('super-admin cannot delete their own account', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $this->actingAs($admin)
        ->delete(route('users.destroy', $admin))
        ->assertRedirect()
        ->assertInertiaFlash('error', 'No puedes eliminar tu propia cuenta.');

    $this->assertDatabaseHas('users', ['id' => $admin->id]);
});

test('super-admin cannot delete a user that has activity logs', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $target = User::factory()->create();
    $target->assignRole(SystemRole::Operator->value);

    activity('test')
        ->causedBy($target)
        ->log('Acción de prueba');

    $this->actingAs($admin)
        ->delete(route('users.destroy', $target))
        ->assertRedirect()
        ->assertInertiaFlash('error');

    $this->assertDatabaseHas('users', ['id' => $target->id]);
});

test('super-admin can delete a user with no activity', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $target = User::factory()->create();
    $target->assignRole(SystemRole::Operator->value);

    // Garantizar que no tiene ningún registro en el sistema
    Activity::where('causer_id', $target->id)->delete();

    $this->actingAs($admin)
        ->delete(route('users.destroy', $target))
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $this->assertDatabaseMissing('users', ['id' => $target->id]);
});

// Cada motivo dice qué pasa: con el de los registros asociados, nadie sabría que lo que lo impide es su actividad.
test('a refused deletion says whether it is the own account or the activity', function () {
    $admin = userWithRole(SystemRole::SuperAdmin);
    $target = userWithRole(SystemRole::Operator);

    foreach ([$admin, $target] as $user) {
        activity('test')->causedBy($user)->log('Acción de prueba');
    }

    $this->actingAs($admin)
        ->delete(route('users.destroy', $admin))
        ->assertInertiaFlash('error', 'No puedes eliminar tu propia cuenta.');

    $this->actingAs($admin)
        ->delete(route('users.destroy', $target))
        ->assertInertiaFlash('error', 'No se puede eliminar el usuario porque tiene actividad registrada en el sistema. Desactiva su cuenta en su lugar.');

    expect(User::query()->whereKey([$admin->id, $target->id])->count())->toBe(2);
});

// ──────────────────────────────────────────────
// store() + update() is_active
// ──────────────────────────────────────────────

test('admin can create user with is_active = true', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Usuario Activo',
            'email' => 'activo@test.com',
            'phone' => '3001234567',
            'job_title' => 'Operario de mezcla',
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Una-Clave-Nueva-2026',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $this->assertDatabaseHas('users', [
        'email' => 'activo@test.com',
        'phone' => '3001234567',
        'job_title' => 'Operario de mezcla',
        'is_active' => true,
    ]);
    $created = User::query()->where('email', 'activo@test.com')->sole();
    expect(Hash::check('Una-Clave-Nueva-2026', $created->password))->toBeTrue()
        // Lo crea un administrador, que responde por el correo.
        ->and($created->email_verified_at)->not->toBeNull();

    $log = Activity::query()->where('event', 'role_changed')->sole();

    expect($log->description)->toBe('Usuario creado con el rol Operador')
        ->and($log->subject_id)->toBe(User::query()->where('email', 'activo@test.com')->value('id'))
        ->and($log->causer_id)->toBe($admin->id)
        ->and($log->properties->all())->toBe(['old_role' => null, 'new_role' => SystemRole::Operator->value, 'source' => null]);
});

// El usuario, su rol y el registro van juntos: sin el registro no queda un usuario a medias, ni su firma en el disco.
test('a user whose role cannot be audited is not created', function () {
    $admin = userWithRole(SystemRole::Admin);
    failAuditOf('role_changed');

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Usuario Sin Rastro',
            'email' => 'sinrastro@test.com',
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Una-Clave-Nueva-2026',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
            'signature' => UploadedFile::fake()->image('firma.png', 200, 100),
        ])
        ->assertServerError();

    $this->assertDatabaseMissing('users', ['email' => 'sinrastro@test.com']);
    expect(Storage::disk('local')->allFiles('signatures'))->toBe([]);
});

test('the user created from the console is audited as such, and is not created without that record', function () {
    $create = fn (string $email) => $this->artisan('users:create-admin')
        ->expectsQuestion('Nombre completo', 'Soporte')
        ->expectsQuestion('Correo', $email)
        ->expectsQuestion('Contraseña', 'Una-Clave-Nueva-2026')
        ->expectsQuestion('Repite la contraseña', 'Una-Clave-Nueva-2026');

    $create('soporte@test.com')->assertSuccessful()->run();

    $log = Activity::query()->where('event', 'role_changed')->sole();
    expect($log->description)->toBe('Usuario creado por consola con el rol '.SystemRole::SuperAdmin->label())
        ->and($log->properties['source'])->toBe('console');

    failAuditOf('role_changed');

    expect(fn () => $create('sinrastro@test.com')->run())->toThrow(RuntimeException::class, 'auditoría caída');
    $this->assertDatabaseMissing('users', ['email' => 'sinrastro@test.com']);
});

test('a user is not created when the password confirmation does not match', function () {
    $this->actingAs(userWithRole(SystemRole::Admin))
        ->post(route('users.store'), [
            'name' => 'Usuario Sin Confirmar',
            'email' => 'sinconfirmar@test.com',
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Otra-Clave-2026',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
        ])
        ->assertSessionHasErrors('password');

    $this->assertDatabaseMissing('users', ['email' => 'sinconfirmar@test.com']);
});

test('admin can create user with is_active = false', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Usuario Inactivo',
            'email' => 'inactivo@test.com',
            'phone' => '3007654321',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => SystemRole::Operator->value,
            'is_active' => false,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $this->assertDatabaseHas('users', [
        'email' => 'inactivo@test.com',
        'phone' => '3007654321',
        'is_active' => false,
    ]);
});

test('admin can update user is_active from true to false', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create([
        'is_active' => true,
    ]);
    $target->assignRole(SystemRole::Operator->value);

    $this->actingAs($admin)
        ->put(route('users.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'phone' => '3001112222',
            'job_title' => 'Jefe de bodega',
            'role' => SystemRole::Operator->value,
            'is_active' => false,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $this->assertDatabaseHas('users', [
        'id' => $target->id,
        'phone' => '3001112222',
        'job_title' => 'Jefe de bodega',
        'is_active' => false,
    ]);
});

test('admin can update user is_active from false to true', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create([
        'is_active' => false,
    ]);
    $target->assignRole(SystemRole::Operator->value);

    $this->actingAs($admin)
        ->put(route('users.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'phone' => '3003334444',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $this->assertDatabaseHas('users', [
        'id' => $target->id,
        'phone' => '3003334444',
        'is_active' => true,
    ]);
});

// ──────────────────────────────────────────────
// signature
// ──────────────────────────────────────────────

test('admin can create user with signature', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $file = UploadedFile::fake()->image('signature.png', 200, 100);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Usuario Con Firma',
            'email' => 'firma@test.com',
            'phone' => '3001234567',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
            'signature' => $file,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $user = User::where('email', 'firma@test.com')->first();
    expect($user)->not->toBeNull();
    expect($user->signature_path)->not->toBeNull();
    Storage::disk('local')->assertExists($user->signature_path);
});

test('admin can update user signature', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create([
        'signature_path' => 'signatures/old.png',
    ]);
    $target->assignRole(SystemRole::Operator->value);
    Storage::disk('local')->put('signatures/old.png', 'old-content');

    $newFile = UploadedFile::fake()->image('new_signature.png', 200, 100);

    $this->actingAs($admin)
        ->post(route('users.update', $target), [
            '_method' => 'put',
            'name' => $target->name,
            'email' => $target->email,
            'role' => SystemRole::Operator->value,
            'is_active' => true,
            'signature' => $newFile,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $target->refresh();
    expect($target->signature_path)->not->toBe('signatures/old.png');
    Storage::disk('local')->assertMissing('signatures/old.png');
    Storage::disk('local')->assertExists($target->signature_path);
});

test('user creation fails gracefully when signature optimizer throws exception', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->mock(SignatureOptimizerService::class, function ($mock) {
        $mock->shouldReceive('optimizeAndStore')
            ->once()
            ->andThrow(ValidationException::withMessages([
                'signature' => 'No se pudo procesar la imagen de firma.',
            ]));
    });

    $file = UploadedFile::fake()->image('corrupt.png', 200, 100);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Usuario Fallido',
            'email' => 'fallido@test.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
            'signature' => $file,
        ])
        ->assertSessionHasErrors('signature');

    $this->assertDatabaseMissing('users', ['email' => 'fallido@test.com']);
});

test('user update preserves existing signature when optimizer throws exception', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create([
        'signature_path' => 'signatures/original.png',
    ]);
    $target->assignRole(SystemRole::Operator->value);
    Storage::disk('local')->put('signatures/original.png', 'original-content');

    $this->mock(SignatureOptimizerService::class, function ($mock) {
        $mock->shouldReceive('optimizeAndStore')
            ->once()
            ->andThrow(ValidationException::withMessages([
                'signature' => 'Corrupt image file',
            ]));
    });

    $newFile = UploadedFile::fake()->image('invalid.png', 200, 100);

    $this->actingAs($admin)
        ->post(route('users.update', $target), [
            '_method' => 'put',
            'name' => $target->name,
            'email' => $target->email,
            'role' => SystemRole::Operator->value,
            'is_active' => true,
            'signature' => $newFile,
        ])
        ->assertSessionHasErrors('signature');

    $target->refresh();
    expect($target->signature_path)->toBe('signatures/original.png');
    Storage::disk('local')->assertExists('signatures/original.png');
});

test('admin can remove user signature', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create([
        'signature_path' => 'signatures/old.png',
    ]);
    $target->assignRole(SystemRole::Operator->value);
    Storage::disk('local')->put('signatures/old.png', 'old-content');

    $this->actingAs($admin)
        ->put(route('users.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'role' => SystemRole::Operator->value,
            'is_active' => true,
            'remove_signature' => true,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $target->refresh();
    expect($target->signature_path)->toBeNull();
    Storage::disk('local')->assertMissing('signatures/old.png');
});

test('editing a user without a new signature or asking to remove it keeps the current one', function (array $extra) {
    $target = userWithRole(SystemRole::Operator, ['signature_path' => 'signatures/current.png']);
    Storage::disk('local')->put('signatures/current.png', 'content');

    $this->actingAs(userWithRole(SystemRole::Admin))
        ->put(route('users.update', $target), [
            'name' => 'Nombre nuevo',
            'email' => $target->email,
            'role' => SystemRole::Operator->value,
            'is_active' => true,
            ...$extra,
        ])
        ->assertRedirect(route('users.index'));

    expect($target->refresh()->name)->toBe('Nombre nuevo')
        ->and($target->signature_path)->toBe('signatures/current.png');
    Storage::disk('local')->assertExists('signatures/current.png');
})->with([
    'sin remove_signature' => [[]],
    'con remove_signature en falso' => [['remove_signature' => false]],
]);

test('signature file is deleted when user is deleted', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $target = User::factory()->create([
        'signature_path' => 'signatures/delete_me.png',
    ]);
    $target->assignRole(SystemRole::Operator->value);
    Storage::disk('local')->put('signatures/delete_me.png', 'content');

    // Sin logs de actividad
    Activity::where('causer_id', $target->id)->delete();

    $this->actingAs($admin)
        ->delete(route('users.destroy', $target))
        ->assertRedirect(route('users.index'));

    Storage::disk('local')->assertMissing('signatures/delete_me.png');
    $this->assertDatabaseMissing('users', ['id' => $target->id]);
});

test('orphaned signature file is cleaned up if database transaction fails during store', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $storedSignaturePath = null;

    $this->mock(SignatureOptimizerService::class, function ($mock) use (&$storedSignaturePath) {
        $mock->shouldReceive('optimizeAndStore')
            ->once()
            ->andReturnUsing(function ($file) use (&$storedSignaturePath) {
                $storedSignaturePath = 'signatures/mocked_orphan.png';
                Storage::disk('local')->put($storedSignaturePath, 'orphan-content');

                return $storedSignaturePath;
            });
    });

    $file = UploadedFile::fake()->image('signature.png', 200, 100);

    try {
        User::creating(function ($user) {
            if ($user->email === 'falla_bd@test.com') {
                throw new RuntimeException('Database failure simulation');
            }
        });

        $this->actingAs($admin)
            ->post(route('users.store'), [
                'name' => 'Falla BD',
                'email' => 'falla_bd@test.com',
                'password' => 'password',
                'password_confirmation' => 'password',
                'role' => SystemRole::Operator->value,
                'is_active' => true,
                'signature' => $file,
            ]);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('Database failure simulation');
    } finally {
        User::flushEventListeners();
        User::clearBootedModels();
        new User;
    }

    expect($storedSignaturePath)->not->toBeNull();
    Storage::disk('local')->assertMissing($storedSignaturePath);
});

test('signature file is preserved on disk if user deletion fails', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $target = User::factory()->create([
        'signature_path' => 'signatures/preserve_me.png',
    ]);
    $target->assignRole(SystemRole::Operator->value);
    Storage::disk('local')->put('signatures/preserve_me.png', 'preserve-content');

    // El usuario tiene actividad, por lo que destroy() aborta
    activity('test')
        ->causedBy($target)
        ->log('Cannot delete');

    $this->actingAs($admin)
        ->delete(route('users.destroy', $target))
        ->assertRedirect()
        ->assertInertiaFlash('error');

    Storage::disk('local')->assertExists('signatures/preserve_me.png');
    $this->assertDatabaseHas('users', ['id' => $target->id]);
});

test('orphaned signature file is cleaned up and database rolled back if transaction fails during update', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create([
        'signature_path' => 'signatures/keep_original.png',
    ]);
    $target->assignRole(SystemRole::Operator->value);
    Storage::disk('local')->put('signatures/keep_original.png', 'original-content');

    $storedSignaturePath = null;
    $this->mock(SignatureOptimizerService::class, function ($mock) use (&$storedSignaturePath) {
        $mock->shouldReceive('optimizeAndStore')
            ->once()
            ->andReturnUsing(function ($file) use (&$storedSignaturePath) {
                $storedSignaturePath = 'signatures/mocked_new_orphan.png';
                Storage::disk('local')->put($storedSignaturePath, 'new-content');

                return $storedSignaturePath;
            });
    });

    $file = UploadedFile::fake()->image('new.png', 200, 100);

    try {
        User::updating(function ($user) use ($target) {
            if ($user->id === $target->id) {
                throw new RuntimeException('Update failure simulation');
            }
        });

        $this->actingAs($admin)
            ->put(route('users.update', $target), [
                'name' => 'Falla Update',
                'email' => $target->email,
                'role' => SystemRole::Operator->value,
                'is_active' => true,
                'signature' => $file,
            ]);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('Update failure simulation');
    } finally {
        User::flushEventListeners();
        User::clearBootedModels();
        new User;
    }

    expect($storedSignaturePath)->not->toBeNull();
    Storage::disk('local')->assertMissing($storedSignaturePath);
    Storage::disk('local')->assertExists('signatures/keep_original.png');

    $target->refresh();
    expect($target->signature_path)->toBe('signatures/keep_original.png');
    expect($target->name)->not->toBe('Falla Update');
});

test('user creation normalizes uppercase email to lowercase', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Usuario Mayusculas',
            'email' => 'MAYUSCULAS@TEST.COM',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
        ])
        ->assertRedirect(route('users.index'));

    $this->assertDatabaseHas('users', ['email' => 'mayusculas@test.com']);
});

test('user update allows pre-existing uppercase email and normalizes it to lowercase', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create([
        'email' => 'Legacy.Admin@Pintech.com',
        'name' => 'Legacy Name',
    ]);
    $target->assignRole(SystemRole::Operator->value);

    $this->actingAs($admin)
        ->post(route('users.update', $target), [
            '_method' => 'put',
            'name' => 'Updated Name',
            'email' => 'Legacy.Admin@Pintech.com',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    $target->refresh();
    expect($target->name)->toBe('Updated Name')
        ->and($target->email)->toBe('legacy.admin@pintech.com');
});

test('admin cannot deactivate their own account in update', function () {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole('admin');

    $this->actingAs($admin)
        ->put(route('users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => 'admin',
            'is_active' => false,
        ])
        ->assertRedirect()
        ->assertInertiaFlash('error', 'No puedes desactivar tu propia cuenta de usuario.');

    expect($admin->fresh()->is_active)->toBeTrue();
});

test('users cannot change their own role in update', function () {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole('admin');

    $this->actingAs($admin)
        ->put(route('users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => SystemRole::Operator->value,
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertInertiaFlash('error', 'No puedes cambiar tu propio rol.');

    expect($admin->fresh()->hasRole('admin'))->toBeTrue();
});

test('a refused change to the own account saves nothing else, not even the signature', function (array $change) {
    $admin = userWithRole(SystemRole::Admin, ['name' => 'Nombre original', 'phone' => null]);
    // El aviso sale antes de guardar el archivo.
    $this->mock(SignatureOptimizerService::class)->shouldNotReceive('optimizeAndStore');

    $this->actingAs($admin)
        ->put(route('users.update', $admin), [
            'name' => 'Nombre nuevo',
            'email' => $admin->email,
            'phone' => '3001234567',
            'role' => SystemRole::Admin->value,
            'is_active' => true,
            'signature' => UploadedFile::fake()->image('firma.png', 200, 100),
            ...$change,
        ])
        ->assertInertiaFlash('error');

    $admin->refresh();
    expect($admin->name)->toBe('Nombre original')
        ->and($admin->phone)->toBeNull()
        ->and($admin->signature_path)->toBeNull();
})->with([
    'desactivarse' => [['is_active' => false]],
    'cambiarse el rol' => [['role' => SystemRole::Operator->value]],
]);

test('changing the own role without users.manage_roles is forbidden before any notice', function () {
    $editor = userWithPermissions(array_filter(Permission::cases(), fn (Permission $permission): bool => $permission !== Permission::UsersManageRoles));

    $this->actingAs($editor)
        ->put(route('users.update', $editor), [
            'name' => 'Nombre nuevo',
            'email' => $editor->email,
            'role' => SystemRole::Operator->value,
            'is_active' => false,
        ])
        ->assertForbidden();

    expect($editor->fresh()->name)->toBe($editor->name);
});

test('a user referenced by quotations, sales orders or as quality responsible cannot be deleted', function (string $relation) {
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(SystemRole::SuperAdmin->value);

    $target = User::factory()->create();
    $target->assignRole(SystemRole::Operator->value);

    // Sin actividad auditada: el borrado lo impide la clave foránea (docs/POLITICA_ELIMINACION.md §4).
    match ($relation) {
        'quotation' => Quotation::factory()->create(['created_by' => $target->id]),
        'sales_order' => SalesOrder::factory()->create(['created_by' => $target->id]),
        'quality_responsible' => ProductionOrder::factory()->create(['quality_responsible_user_id' => $target->id]),
    };
    Activity::where('causer_id', $target->id)->delete();

    $this->actingAs($superAdmin)
        ->delete(route('users.destroy', $target))
        ->assertInertiaFlash('error', 'No se puede eliminar el usuario porque tiene registros asociados en el sistema. Desactiva su cuenta en su lugar.');

    $this->assertDatabaseHas('users', ['id' => $target->id]);
})->with(['quotation', 'sales_order', 'quality_responsible']);

test('destroy catches QueryException with code 23503 and redirects back with error', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $target = User::factory()->create();
    $target->assignRole(SystemRole::Operator->value);

    try {
        User::deleting(function ($user) use ($target) {
            if ($user->id === $target->id) {
                $pdoException = new PDOException('FK violation', 23503);
                $pdoException->errorInfo = ['23503', 23503, 'FK violation'];

                throw new QueryException(
                    'pgsql',
                    'DELETE FROM users...',
                    [],
                    $pdoException
                );
            }
        });

        $this->actingAs($admin)
            ->delete(route('users.destroy', $target))
            ->assertRedirect()
            ->assertInertiaFlash('error', 'No se puede eliminar el usuario porque tiene registros asociados en el sistema. Desactiva su cuenta en su lugar.');
    } finally {
        User::flushEventListeners();
        User::clearBootedModels();
        new User;
    }

    $this->assertDatabaseHas('users', ['id' => $target->id]);
});

test('an admin can deactivate another admin: only the last super-admin is protected by role', function () {
    $admin1 = User::factory()->create(['is_active' => true]);
    $admin1->assignRole(SystemRole::Admin->value);

    $admin2 = User::factory()->create(['is_active' => true]);
    $admin2->assignRole(SystemRole::Admin->value);

    // Mismos permisos: la policy lo permite, y ya no hay una regla de "último administrador".
    $this->actingAs($admin1)
        ->put(route('users.update', $admin2), [
            'name' => $admin2->name,
            'email' => $admin2->email,
            'role' => SystemRole::Admin->value,
            'is_active' => false,
        ])
        ->assertRedirect(route('users.index'))
        ->assertInertiaFlash('success');

    expect($admin2->fresh()->is_active)->toBeFalse();
});

test('admin cannot delete users', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create();
    $target->assignRole(SystemRole::Operator->value);
    Activity::where('causer_id', $target->id)->delete();

    $this->actingAs($admin)
        ->delete(route('users.destroy', $target))
        ->assertForbidden();

    $this->assertDatabaseHas('users', ['id' => $target->id]);
});

test('admin cannot edit or update a super-admin user', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole('super-admin');

    $this->actingAs($admin)
        ->get(route('users.edit', $superAdmin))
        ->assertForbidden();

    $this->actingAs($admin)
        ->put(route('users.update', $superAdmin), [
            'name' => 'Intento',
            'email' => $superAdmin->email,
            'is_active' => false,
            'role' => 'admin',
        ])
        ->assertForbidden();

    expect($superAdmin->fresh()->hasRole('super-admin'))->toBeTrue()
        ->and((bool) $superAdmin->fresh()->is_active)->toBeTrue();
});

test('only users with audit_logs.view receive recent activity on the users index', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)
        ->get(route('users.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can.viewActivity', false)
            ->where('recentActivities', []));

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole('super-admin');

    $this->actingAs($superAdmin)
        ->get(route('users.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can.viewActivity', true)
            ->has('recentActivities'));
});

test('the users index only offers the row actions the policy allows', function () {
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(SystemRole::SuperAdmin->value);

    $admin = User::factory()->create();
    $admin->assignRole(SystemRole::Admin->value);

    $operator = User::factory()->create();
    $operator->assignRole(SystemRole::Operator->value);

    $rowCan = fn ($users, User $user) => collect($users)->firstWhere('id', $user->id)['can'];

    // Admin gestiona a cualquiera salvo a un SuperAdmin, y no tiene users.delete.
    $this->actingAs($admin)
        ->get(route('users.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->missing('can.delete')
            ->where('users.data', fn ($users) => $rowCan($users, $operator) === ['update' => true, 'delete' => false]
                && $rowCan($users, $superAdmin) === ['update' => false, 'delete' => false]));

    // SuperAdmin elimina a otros, nunca su propia cuenta.
    $this->actingAs($superAdmin)
        ->get(route('users.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('users.data', fn ($users) => $rowCan($users, $operator) === ['update' => true, 'delete' => true]
                && $rowCan($users, $superAdmin) === ['update' => true, 'delete' => false]));
});

test('editing a user without users.manage_roles cannot change the role', function () {
    $editor = userWithPermissions(array_filter(Permission::cases(), fn (Permission $permission): bool => $permission !== Permission::UsersManageRoles));
    $target = userWithRole(SystemRole::Operator);
    $update = fn (SystemRole $role) => $this->actingAs($editor)->put(route('users.update', $target), [
        'name' => 'Nombre nuevo',
        'email' => $target->email,
        'role' => $role->value,
        'is_active' => true,
    ]);

    $update(SystemRole::Production)->assertForbidden();
    expect($target->fresh()->getRoleNames()->all())->toBe([SystemRole::Operator->value])
        ->and($target->fresh()->name)->toBe($target->name);

    // Con el mismo rol sí guarda lo demás.
    $update(SystemRole::Operator)->assertRedirect(route('users.index'));
    expect($target->fresh()->name)->toBe('Nombre nuevo');
});

test('the last active super-admin cannot be deactivated or demoted', function () {
    $activeSuperAdmin = User::factory()->create(['is_active' => true]);
    $activeSuperAdmin->assignRole('super-admin');
    // Uno desactivado no cuenta: no puede entrar a recuperar el acceso.
    User::factory()->create(['is_active' => false])->assignRole(SystemRole::SuperAdmin->value);

    $this->actingAs(holderOfEveryPermission())
        ->put(route('users.update', $activeSuperAdmin), [
            'name' => $activeSuperAdmin->name,
            'email' => $activeSuperAdmin->email,
            'role' => 'admin',
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertInertiaFlash('error', 'No se puede desactivar o degradar al único super administrador activo del sistema.');

    expect($activeSuperAdmin->fresh()->isSuperAdmin())->toBeTrue();
});

test('a blocked super-admin demotion changes nothing and discards the uploaded signature', function () {
    $activeSuperAdmin = User::factory()->create(['is_active' => true, 'name' => 'Nombre original']);
    $activeSuperAdmin->assignRole(SystemRole::SuperAdmin->value);

    $this->mock(SignatureOptimizerService::class, function ($mock) {
        $mock->shouldReceive('optimizeAndStore')->once()->andReturnUsing(function () {
            Storage::disk('local')->put('signatures/blocked.png', 'new-content');

            return 'signatures/blocked.png';
        });
    });

    $this->actingAs(holderOfEveryPermission())
        ->put(route('users.update', $activeSuperAdmin), [
            'name' => 'Nombre nuevo',
            'email' => $activeSuperAdmin->email,
            'role' => SystemRole::SuperAdmin->value,
            'is_active' => false,
            'signature' => UploadedFile::fake()->image('firma.png', 200, 100),
        ])
        ->assertInertiaFlash('error', 'No se puede desactivar o degradar al único super administrador activo del sistema.');

    Storage::disk('local')->assertMissing('signatures/blocked.png');

    $activeSuperAdmin->refresh();
    expect($activeSuperAdmin->name)->toBe('Nombre original')
        ->and((bool) $activeSuperAdmin->is_active)->toBeTrue()
        ->and($activeSuperAdmin->signature_path)->toBeNull();
});

test('the last active super-admin cannot be deleted', function () {
    $activeSuperAdmin = User::factory()->create(['is_active' => true]);
    $activeSuperAdmin->assignRole(SystemRole::SuperAdmin->value);

    // Quien borra no es otro SuperAdmin (serían dos activos): es un rol propio con todos los permisos.
    Activity::where('causer_id', $activeSuperAdmin->id)->delete();

    $this->actingAs(holderOfEveryPermission())
        ->delete(route('users.destroy', $activeSuperAdmin))
        ->assertRedirect()
        ->assertInertiaFlash('error', 'No se puede eliminar al único super administrador activo del sistema.');

    $this->assertDatabaseHas('users', ['id' => $activeSuperAdmin->id]);
});

// Sin el bloqueo, dos SuperAdmins que se desactivan o eliminan a la vez verían al otro todavía activo y no quedaría ninguno.
// Comprobar antes de bloquear es lo mismo que no bloquear.
test('the super-admin role is locked before checking that another one stays active', function (string $method, array $change, array $expected) {
    $superAdmin = userWithRole(SystemRole::SuperAdmin);
    $target = userWithRole(SystemRole::SuperAdmin);
    $steps = [];
    DB::listen(function ($query) use (&$steps): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'for update') && preg_match('/from "(roles|users)"/', $sql, $match) === 1) {
            $steps[] = $match[1] === 'roles' ? "bloquea el rol {$query->bindings[0]}" : 'bloquea el usuario';
        } elseif (str_starts_with($sql, 'select exists') && str_contains($sql, '"is_active"')) {
            $steps[] = 'busca otro activo';
        }
    });

    $this->actingAs($superAdmin)
        ->{$method}(route("users.{$expected[0]}", $target), $change === [] ? [] : [
            'name' => $target->name,
            'email' => $target->email,
            'role' => SystemRole::SuperAdmin->value,
            'is_active' => true,
            ...$change,
        ])
        ->assertRedirect(route('users.index'));

    expect($steps)->toBe($expected[1]);
})->with([
    'desactivar' => ['put', ['is_active' => false], ['update', ['bloquea el rol super-admin', 'busca otro activo']]],
    'cambiar el rol' => ['put', ['role' => SystemRole::Admin->value], ['update', ['bloquea el rol super-admin', 'busca otro activo', 'bloquea el rol admin', 'bloquea el usuario']]],
    'eliminar' => ['delete', [], ['destroy', ['bloquea el rol super-admin', 'busca otro activo', 'bloquea el usuario']]],
])->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'SQLite no tiene bloqueo de filas: solo se mide en PostgreSQL.');

test('an inactive super-admin can be deleted while another one stays active', function () {
    $superAdmin = User::factory()->create(['is_active' => true]);
    $superAdmin->assignRole(SystemRole::SuperAdmin->value);

    $inactiveSuperAdmin = User::factory()->create(['is_active' => false]);
    $inactiveSuperAdmin->assignRole(SystemRole::SuperAdmin->value);
    Activity::where('causer_id', $inactiveSuperAdmin->id)->delete();

    $this->actingAs($superAdmin)
        ->delete(route('users.destroy', $inactiveSuperAdmin))
        ->assertRedirect(route('users.index'));

    $this->assertDatabaseMissing('users', ['id' => $inactiveSuperAdmin->id]);
});

test('a super-admin without activity can be deleted by another super-admin', function () {
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(SystemRole::SuperAdmin->value);

    $otherSuperAdmin = User::factory()->create();
    $otherSuperAdmin->assignRole(SystemRole::SuperAdmin->value);
    Activity::where('causer_id', $otherSuperAdmin->id)->delete();

    // Quien borra no puede borrarse a sí mismo, así que siempre queda al menos un SuperAdmin.
    $this->actingAs($superAdmin)
        ->delete(route('users.destroy', $otherSuperAdmin))
        ->assertRedirect(route('users.index'));

    $this->assertDatabaseMissing('users', ['id' => $otherSuperAdmin->id]);
});

// Auditoría 3.6, PR 10 (D-USR1): el correo de un usuario solo lo cambia un administrador, desde Usuarios, y sigue
// verificado (el administrador responde por el correo nuevo).
test('admin can change the email of another user and it stays verified', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $target = User::factory()->create();
    $target->assignRole(SystemRole::Operator->value);

    $this->actingAs($admin)
        ->put(route('users.update', $target), [
            'name' => $target->name,
            'email' => 'correo-nuevo@test.com',
            'role' => SystemRole::Operator->value,
            'is_active' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('users.index'));

    $target->refresh();
    expect($target->email)->toBe('correo-nuevo@test.com')
        ->and($target->email_verified_at)->not->toBeNull();
});

/**
 * Quien choca con la regla del «único super administrador activo»: un usuario activo con un rol propio que tiene todos
 * los permisos (puede editar o borrar a un SuperAdmin) sin ser SuperAdmin. Otro SuperAdmin activo no sirve, porque ya
 * serían dos; uno desactivado tampoco, porque `EnsureUserIsActive` lo saca antes de llegar al controlador.
 */
function holderOfEveryPermission(): User
{
    return userWithPermissions(Permission::cases());
}

/** Hace fallar el registro de auditoría de un evento, para ver que lo demás se deshace con él. */
function failAuditOf(string $event): void
{
    Activity::creating(fn (Activity $activity) => $activity->event === $event
        ? throw new RuntimeException('auditoría caída')
        : true);
}

// El rol y su registro van juntos: si el registro falla, el rol no cambia (antes quedaba cambiado sin rastro).
test('a role change that cannot be audited is not saved', function () {
    $admin = userWithRole(SystemRole::Admin);
    $target = userWithRole(SystemRole::Operator, ['is_active' => true]);
    Activity::creating(fn (Activity $activity) => $activity->event === 'role_changed'
        ? throw new RuntimeException('auditoría caída')
        : true);

    $this->actingAs($admin)->put(route('users.update', $target), [
        'name' => 'Otro nombre',
        'email' => $target->email,
        'is_active' => true,
        'role' => SystemRole::Production->value,
    ])->assertServerError();

    expect($target->fresh()->getRoleNames()->all())->toBe([SystemRole::Operator->value])
        ->and($target->fresh()->name)->not->toBe('Otro nombre');
});

test('changing a role locks the role and then the user', function () {
    $admin = userWithRole(SystemRole::Admin);
    $target = userWithRole(SystemRole::Operator, ['is_active' => true]);
    $tables = [];
    DB::listen(function ($query) use (&$tables): void {
        if (str_contains(strtolower($query->sql), 'for update') && preg_match('/from "(roles|users)"/', $query->sql, $match) === 1) {
            $tables[] = $match[1];
        }
    });

    $this->actingAs($admin)->put(route('users.update', $target), [
        'name' => $target->name,
        'email' => $target->email,
        'is_active' => true,
        'role' => SystemRole::Production->value,
    ])->assertSessionHasNoErrors();

    expect($tables)->toBe(['roles', 'users']);
})->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'SQLite no tiene bloqueo de filas: solo se mide en PostgreSQL.');

// ──────────────────────────────────────────────
// updatePassword()
// ──────────────────────────────────────────────

test('an admin sets a new password for another user: the old sessions and reset links stop working and it is audited', function () {
    $admin = userWithRole(SystemRole::Admin);
    $target = userWithRole(SystemRole::Operator);
    $token = Password::broker()->createToken($target);

    // La sesión que el usuario tenía abierta en otro equipo.
    $this->post(route('login.store'), ['email' => $target->email, 'password' => 'password']);
    $this->get(route('dashboard'))->assertOk();
    $openSession = session()->all();

    // Control: esa sesión entra mientras la contraseña no cambie.
    $this->flushSession();
    Auth::forgetGuards();
    $this->withSession($openSession)->get(route('dashboard'))->assertOk();

    $this->flushSession();
    Auth::forgetGuards();
    $this->actingAs($admin)
        ->put(route('users.password.update', $target), [
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Una-Clave-Nueva-2026',
        ])
        ->assertRedirect(route('users.edit', $target))
        ->assertSessionHasNoErrors();

    $log = Activity::query()->where('event', 'password_changed')->sole();

    expect(Hash::check('Una-Clave-Nueva-2026', $target->fresh()->password))->toBeTrue()
        ->and(Password::broker()->tokenExists($target->fresh(), $token))->toBeFalse()
        // El mismo módulo que el restablecimiento por correo: el filtro «Usuarios» muestra los dos.
        ->and($log->log_name)->toBe('usuarios')
        ->and($log->causer_id)->toBe($admin->id)
        ->and($log->subject_id)->toBe($target->id)
        ->and($log->properties->all())->toHaveKeys(['ip', 'user_agent'])
        ->and($log->toJson())->not->toContain('Una-Clave-Nueva-2026');

    $this->flushSession();
    Auth::forgetGuards();
    $this->withSession($openSession)->get(route('dashboard'))->assertRedirect(route('login'));
});

// El byte que no es UTF-8 impediría guardar el registro, y con él la contraseña.
test('a password set by an admin is audited with the real ip and browser, even with invalid bytes', function () {
    $target = userWithRole(SystemRole::Operator);

    $this->actingAs(userWithRole(SystemRole::Admin))
        ->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
        ->withHeader('User-Agent', "Firefox/140\xff")
        ->put(route('users.password.update', $target), [
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Una-Clave-Nueva-2026',
        ])
        ->assertRedirect(route('users.edit', $target));

    expect(Activity::query()->where('event', 'password_changed')->sole()->properties->all())
        ->toBe(['ip' => '10.20.30.40', 'user_agent' => 'Firefox/140?'])
        ->and(Hash::check('Una-Clave-Nueva-2026', $target->fresh()->password))->toBeTrue();
});

test('a password is not set on the own account, on a user with more permissions, or without users.edit', function (SystemRole $actor, ?SystemRole $target) {
    $user = userWithRole($actor);
    $victim = $target === null ? $user : userWithRole($target);
    $before = $victim->password;

    $this->actingAs($user)
        ->put(route('users.password.update', $victim), [
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Una-Clave-Nueva-2026',
        ])
        ->assertForbidden();

    expect($victim->fresh()->password)->toBe($before);
})->with([
    'la propia' => [SystemRole::SuperAdmin, null],
    'admin a un super administrador' => [SystemRole::Admin, SystemRole::SuperAdmin],
    'producción a un operador' => [SystemRole::Production, SystemRole::Operator],
]);

test('a new password follows the password rules and must be confirmed', function (string $password, string $confirmation) {
    $admin = userWithRole(SystemRole::Admin);
    $target = userWithRole(SystemRole::Operator);

    $this->actingAs($admin)
        ->put(route('users.password.update', $target), ['password' => $password, 'password_confirmation' => $confirmation])
        ->assertSessionHasErrors('password');

    expect(Hash::check('password', $target->fresh()->password))->toBeTrue();
})->with([
    'muy corta' => ['corta', 'corta'],
    'sin confirmar' => ['Una-Clave-Nueva-2026', 'Otra-Clave-2026'],
]);
