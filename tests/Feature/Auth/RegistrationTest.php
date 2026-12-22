<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia as Assert;

// Solo quien administra crea usuarios: el registro público está apagado en `config/fortify.php`.
test('public registration is disabled', function () {
    $this->get('/register')->assertNotFound();
    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertGuest();
    $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('canRegister', false));
});
