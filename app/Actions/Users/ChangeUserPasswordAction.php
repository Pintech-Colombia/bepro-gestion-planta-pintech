<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Cambia la contraseña de un usuario, él mismo desde su perfil o un administrador desde «Editar usuario», con su registro en
 * la auditoría en la misma transacción: quién, a quién, cuándo y desde dónde (IP y navegador), nunca la contraseña.
 *
 * Las sesiones abiertas del usuario caen en su siguiente petición (`authenticateSessions`, bootstrap/app.php), menos la que
 * hizo el cambio.
 */
class ChangeUserPasswordAction
{
    /**
     * @param  string|null  $ip  La IP de la petición.
     * @param  string|null  $userAgent  El navegador, ya pasado por AuditUserAgent: con un byte inválido no se podría guardar el registro.
     */
    public function execute(User $user, string $password, User $actor, ?string $ip, ?string $userAgent): void
    {
        DB::transaction(function () use ($user, $password, $actor, $ip, $userAgent): void {
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
            ])->save();

            // Un enlace de recuperación pedido antes dejaría cambiarla otra vez.
            /** @var PasswordBroker $broker */
            $broker = Password::broker();
            $broker->deleteToken($user);

            activity('usuarios')
                ->performedOn($user)
                ->event('password_changed')
                ->withProperties([
                    'ip' => $ip,
                    'user_agent' => $userAgent,
                ])
                ->log($actor->is($user)
                    ? "Contraseña cambiada desde el perfil: {$user->email}"
                    : "Contraseña cambiada por un administrador: {$user->email}");
        });
    }
}
