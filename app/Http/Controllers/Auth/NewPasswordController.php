<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Http\Controllers\NewPasswordController as FortifyController;

/**
 * El restablecimiento de Fortify en una transacción: guarda la contraseña, avisa (`LogPasswordReset` escribe la auditoría) y
 * borra el enlace por separado. Si algo falla, no queda una contraseña cambiada sin rastro y con el enlace todavía válido.
 */
class NewPasswordController extends FortifyController
{
    public function store(Request $request): Responsable
    {
        return DB::transaction(fn (): Responsable => parent::store($request));
    }
}
