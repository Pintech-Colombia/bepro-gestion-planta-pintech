<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Support\AuditUserAgent;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;

/** El restablecimiento de la contraseña, nunca su valor: `password` está fuera de lo que audita `User`. */
class LogPasswordReset
{
    public function __construct(
        protected Request $request
    ) {}

    public function handle(PasswordReset $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        activity('usuarios')
            ->performedOn($event->user)
            ->event('password_reset')
            ->withProperties([
                'email' => $event->user->email,
                'ip' => $this->request->ip(),
                'user_agent' => AuditUserAgent::from($this->request),
            ])
            ->log("Contraseña restablecida: {$event->user->email}");
    }
}
