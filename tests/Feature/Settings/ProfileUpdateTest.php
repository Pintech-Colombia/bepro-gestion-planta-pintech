<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\User;
use App\Services\Users\SignatureOptimizerService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email_verified_at)->not->toBeNull();
});

// Auditoría 3.6, PR 10 (D-USR1): el correo solo lo cambia un administrador desde Usuarios. Cambiarlo desde el perfil dejaba
// al usuario sin verificar y fuera del sistema (las rutas exigen `verified`) hasta abrir el enlace del correo nuevo.
test('a user cannot change their own email from the profile', function () {
    $user = User::factory()->create();
    $original = $user->email;

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Otro Nombre',
            'email' => 'nuevo-correo@example.com',
        ]);

    $response->assertSessionHasErrors(['email' => 'Para cambiar tu correo, pídelo a un administrador.']);

    $user->refresh();
    expect($user->email)->toBe($original)
        ->and($user->name)->not->toBe('Otro Nombre')
        ->and($user->email_verified_at)->not->toBeNull();
});

test('the profile ignores a role or an is_active sent with it', function () {
    $user = userWithRole(SystemRole::Operator, ['is_active' => true]);

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Nombre nuevo',
            'email' => $user->email,
            'role' => SystemRole::SuperAdmin->value,
            'is_active' => false,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user = $user->fresh();
    expect($user->name)->toBe('Nombre nuevo')
        ->and($user->is_active)->toBeTrue()
        ->and($user->getRoleNames()->all())->toBe([SystemRole::Operator->value]);
});

test('the profile accepts the same email in other letter case and keeps it verified', function () {
    $user = User::factory()->create();
    $user->forceFill(['email' => 'Mixto@Example.com'])->save();

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Nuevo', 'email' => 'MIXTO@EXAMPLE.COM'])
        ->assertSessionHasNoErrors();

    $user->refresh();
    expect($user->email)->toBe('mixto@example.com')
        ->and($user->email_verified_at)->not->toBeNull();
});

test('job_title can be updated in profile', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'job_title' => 'Gerente de Producción',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->job_title)->toBe('Gerente de Producción');
});

test('job_title can be cleared', function () {
    $user = User::factory()->create(['job_title' => 'Gerente']);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'job_title' => '',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->job_title)->toBeNull();
});

test('phone can be updated in profile', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => '3009876543',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->phone)->toBe('3009876543');
});

test('phone can be cleared', function () {
    $user = User::factory()->create(['phone' => '3009876543']);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => '',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->phone)->toBeNull();
});

test('signature can be uploaded', function () {
    $user = User::factory()->create();
    $file = UploadedFile::fake()->image('firma.png', 200, 50);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'signature' => $file,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->signature_path)->not->toBeNull();
    Storage::disk('local')->assertExists($user->signature_path);
});

test('signature can be removed', function () {
    $user = User::factory()->create();
    $path = Storage::disk('local')->putFile('signatures', UploadedFile::fake()->image('firma.png'));
    $user->update(['signature_path' => $path]);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'remove_signature' => true,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->signature_path)->toBeNull();
    Storage::disk('local')->assertMissing($path);
});

test('saving the profile without a new signature or asking to remove it keeps the current one', function (array $extra) {
    $user = User::factory()->create(['signature_path' => 'signatures/current.png']);
    Storage::disk('local')->put('signatures/current.png', 'content');

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Nombre nuevo', 'email' => $user->email, ...$extra])
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->name)->toBe('Nombre nuevo')
        ->and($user->signature_path)->toBe('signatures/current.png');
    Storage::disk('local')->assertExists('signatures/current.png');
})->with([
    'sin remove_signature' => [[]],
    'con remove_signature en falso' => [['remove_signature' => false]],
]);

test('replacing the signature deletes the previous file', function () {
    $user = User::factory()->create(['signature_path' => 'signatures/old.png']);
    Storage::disk('local')->put('signatures/old.png', 'old-content');

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'signature' => UploadedFile::fake()->image('firma.png', 200, 50),
        ])
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->signature_path)->not->toBe('signatures/old.png')
        ->and(Storage::disk('local')->allFiles('signatures'))->toBe([$user->signature_path]);
});

test('a profile that cannot be saved keeps the previous signature and leaves no new file', function (Closure $change) {
    $user = User::factory()->create(['name' => 'Nombre original', 'signature_path' => 'signatures/keep_me.png']);
    Storage::disk('local')->put('signatures/keep_me.png', 'existing-signature');
    Activity::creating(fn (Activity $activity) => $activity->event === 'updated'
        ? throw new RuntimeException('auditoría caída')
        : true);

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Nombre nuevo', 'email' => $user->email, ...$change()])
        ->assertServerError();

    expect($user->refresh()->name)->toBe('Nombre original')
        ->and($user->signature_path)->toBe('signatures/keep_me.png')
        ->and(Storage::disk('local')->allFiles('signatures'))->toBe(['signatures/keep_me.png']);
})->with([
    'con una firma nueva' => [fn (): array => ['signature' => UploadedFile::fake()->image('firma.png', 200, 50)]],
    'quitando la firma' => [fn (): array => ['remove_signature' => true]],
]);

test('signature upload rejects invalid file type', function () {
    $user = User::factory()->create();
    $file = UploadedFile::fake()->create('document.pdf', 100);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'signature' => $file,
        ]);

    $response->assertSessionHasErrors('signature');
});

test('signature upload rejects oversized file', function () {
    $user = User::factory()->create();
    $file = UploadedFile::fake()->image('firma.png')->size(2048); // > 1024 KB

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'signature' => $file,
        ]);

    $response->assertSessionHasErrors('signature');
});

test('signature upload rejects image with excessive dimensions', function () {
    $user = User::factory()->create();
    $file = UploadedFile::fake()->image('huge.png', 5000, 5000);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'signature' => $file,
        ]);

    $response->assertSessionHasErrors('signature');
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('profile update fails gracefully when signature optimizer throws validation exception', function () {
    $user = User::factory()->create([
        'signature_path' => 'signatures/keep_me.png',
    ]);
    Storage::disk('local')->put('signatures/keep_me.png', 'existing-signature');

    $this->mock(SignatureOptimizerService::class, function ($mock) {
        $mock->shouldReceive('optimizeAndStore')
            ->once()
            ->andThrow(ValidationException::withMessages([
                'signature' => 'No se pudo procesar la imagen de firma.',
            ]));
    });

    $file = UploadedFile::fake()->image('bad.png', 200, 100);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'signature' => $file,
        ]);

    $response->assertSessionHasErrors('signature');

    $user->refresh();
    expect($user->signature_path)->toBe('signatures/keep_me.png');
    Storage::disk('local')->assertExists('signatures/keep_me.png');
});

test('user with pre-existing uppercase email can update profile without email error', function () {
    $user = User::factory()->create(['email' => 'Admin@Company.com']);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Nuevo Nombre',
            'email' => $user->email,
            'phone' => '3001234567',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();
    expect($user->name)->toBe('Nuevo Nombre')
        ->and($user->phone)->toBe('3001234567')
        ->and($user->email)->toBe('admin@company.com');
});

test('users cannot delete their own account', function () {
    $user = User::factory()->create();

    expect(Route::has('profile.destroy'))->toBeFalse();

    $this->actingAs($user)
        ->delete('/settings/profile')
        ->assertMethodNotAllowed();

    expect($user->fresh())->not->toBeNull();
});

test('a user changes their own password with the current one, and this session stays open', function () {
    $user = userWithRole(SystemRole::Operator);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->get(route('profile.edit'))->assertOk();
    $sessionId = session()->getId();
    Auth::forgetGuards();

    $this->put(route('profile.password.update'), [
        'current_password' => 'password',
        'password' => 'Una-Clave-Nueva-2026',
        'password_confirmation' => 'Una-Clave-Nueva-2026',
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));

    expect(Hash::check('Una-Clave-Nueva-2026', $user->fresh()->password))->toBeTrue()
        ->and(Activity::query()->where('event', 'password_changed')->sole()->causer_id)->toBe($user->id)
        // Con otro identificador: una copia de la cookie anterior ya no entra.
        ->and(session()->getId())->not->toBe($sessionId);

    Auth::forgetGuards();
    $this->get(route('profile.edit'))->assertOk();
});

test('the own password change is audited with the real ip and browser, even with invalid bytes', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
        ->withHeader('User-Agent', "Firefox/140\xff")
        ->put(route('profile.password.update'), [
            'current_password' => 'password',
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Una-Clave-Nueva-2026',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect(Activity::query()->where('event', 'password_changed')->sole()->properties->all())
        ->toBe(['ip' => '10.20.30.40', 'user_agent' => 'Firefox/140?'])
        ->and(Hash::check('Una-Clave-Nueva-2026', $user->fresh()->password))->toBeTrue();
});

test('the own password does not change without the current one, and the attempts are limited', function () {
    $user = User::factory()->create();
    $attempt = fn () => $this->actingAs($user)->put(route('profile.password.update'), [
        'current_password' => 'no-es-esta',
        'password' => 'Una-Clave-Nueva-2026',
        'password_confirmation' => 'Una-Clave-Nueva-2026',
    ]);

    foreach (range(1, 6) as $_) {
        $attempt()->assertSessionHasErrors(['current_password' => 'La contraseña actual no es correcta.']);
    }

    $attempt()->assertTooManyRequests();
    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
});
