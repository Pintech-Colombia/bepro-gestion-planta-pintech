<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Features;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPasswordNotification::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('reset password request is successful even for unknown emails', function () {
    Notification::fake();

    $response = $this->post(route('password.email'), ['email' => 'unknown@example.com']);

    $response->assertSessionHas('status');
    Notification::assertNothingSent();
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Una-Clave-Nueva-2026',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });

    expect(Hash::check('Una-Clave-Nueva-2026', $user->fresh()->password))->toBeTrue();

    $log = Activity::query()->where('event', 'password_reset')->sole();

    // Queda que se restableció y de quién, nunca la contraseña ni su hash.
    expect($log->subject_id)->toBe($user->id)
        ->and($log->log_name)->toBe('usuarios')
        ->and($log->properties->keys()->all())->toBe(['email', 'ip', 'user_agent'])
        ->and($log->properties->toJson())->not->toContain($user->fresh()->password);
});

test('password is not reset when the confirmation does not match', function () {
    $user = User::factory()->create();

    $this->post(route('password.update'), [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'Una-Clave-Nueva-2026',
        'password_confirmation' => 'Otra-Clave-2026',
    ])->assertSessionHasErrors('password');

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
});

// La contraseña, su registro y el borrado del enlace van juntos: antes la contraseña quedaba cambiada, sin rastro.
test('a password reset that cannot be audited changes nothing and the link still works', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);
    $auditFails = true;
    Activity::creating(function (Activity $activity) use (&$auditFails) {
        return $auditFails && $activity->event === 'password_reset' ? throw new RuntimeException('auditoría caída') : true;
    });
    $reset = fn () => $this->post(route('password.update'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'Una-Clave-Nueva-2026',
        'password_confirmation' => 'Una-Clave-Nueva-2026',
    ]);

    $reset()->assertServerError();
    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();

    $auditFails = false;
    $reset()->assertSessionHasNoErrors()->assertRedirect(route('login'));
    expect(Hash::check('Una-Clave-Nueva-2026', $user->fresh()->password))->toBeTrue()
        ->and(Activity::query()->where('event', 'password_reset')->count())->toBe(1);
});

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');

    expect(Activity::query()->where('event', 'password_reset')->exists())->toBeFalse();
});

// Con textos distintos, un enlace inventado servía para saber qué correos tienen cuenta.
test('an invalid link answers the same for an existing email as for an unknown one', function () {
    $errorFor = function (string $email): string {
        $this->post(route('password.update'), [
            'token' => 'invalid-token',
            'email' => $email,
            'password' => 'Una-Clave-Nueva-2026',
            'password_confirmation' => 'Una-Clave-Nueva-2026',
        ])->assertSessionHasErrors('email');

        return session('errors')->first('email');
    };

    expect($errorFor(User::factory()->create()->email))
        ->toBe('Este token para restablecer contraseña no es válido.')
        ->toBe($errorFor('unknown@example.com'));
});

// Un byte que no es UTF-8 en la cabecera impedía guardar el registro: la contraseña quedaba cambiada, sin rastro y con el
// enlace todavía válido.
test('a reset with an invalid user agent is audited and uses up the link', function () {
    Notification::fake();
    $user = User::factory()->create();
    $this->post(route('password.email'), ['email' => $user->email]);
    $token = null;
    Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) use (&$token) {
        $token = $notification->token;

        return true;
    });
    $reset = fn () => $this->withHeader('User-Agent', "x\xff")->post(route('password.update'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $reset()->assertSessionHasNoErrors()->assertRedirect(route('login'));

    expect(Activity::query()->where('event', 'password_reset')->sole()->properties['user_agent'])->toBe('x?');

    $reset()->assertSessionHasErrors('email');
});

test('a failed login with an invalid user agent is audited', function () {
    $user = User::factory()->create();

    $this->withHeader('User-Agent', "x\xff")
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'incorrecta'])
        ->assertSessionHasErrors();

    expect(Activity::query()->where('event', 'failed_login')->sole()->properties['user_agent'])->toBe('x?');
});

test('asking twice for an existing email answers the same as for an unknown one', function () {
    Notification::fake();
    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('status');
    // El segundo pedido antes del minuto no envía otro correo, pero no dice «espera»: eso solo pasa si el correo existe.
    $this->post(route('password.email'), ['email' => $user->email])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status');

    Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
});

test('the reset email signs with the system name and closes with the legal name, without a double period', function () {
    $html = (string) (new ResetPasswordNotification('token'))->toMail(User::factory()->create())->render();

    expect($html)
        ->toContain(__('Saludos, equipo de :app', ['app' => config('app.name')]))
        ->toContain(config('company.legal_name').' '.__('All rights reserved.'))
        ->not->toContain('S.A.S..');
});
