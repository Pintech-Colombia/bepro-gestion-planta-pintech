<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

class PasswordResetLinkController extends FortifyController
{
    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        if (config('fortify.lowercase_usernames') && $request->has(Fortify::email())) {
            $request->merge([
                Fortify::email() => Str::lower($request->{Fortify::email()}),
            ]);
        }

        $status = $this->broker()->sendResetLink(
            $request->only(Fortify::email())
        );

        return match ($status) {
            Password::RESET_LINK_SENT => app(SuccessfulPasswordResetLinkRequestResponse::class, [
                'status' => $status,
            ]),
            // Correo inexistente, o uno que existe y ya pidió enlace hace poco (RESET_THROTTLED: no se envía otro) → se
            // responde como si se hubiera enviado. Avisar «espera» solo a los correos que existen revelaría cuáles son.
            // tap() ejecuta applyTimingDefense() como efecto secundario ANTES de retornar,
            // simulando el tiempo que tomaría enviar el correo real.
            default => tap(
                app(SuccessfulPasswordResetLinkRequestResponse::class, [
                    'status' => Password::RESET_LINK_SENT,
                ]),
                fn ($_) => $this->applyTimingDefense()
            ),

        };
    }

    protected function applyTimingDefense(): void
    {
        Hash::check(Str::random(40), Hash::make(Str::random(40)));
    }
}
