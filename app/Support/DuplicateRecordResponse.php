<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Un formulario que choca con un índice único de la base: la validación lo dejó pasar porque otra petición guardó el
 * mismo dato justo antes (dos personas a la vez, o un doble clic en «Guardar»). En lugar del error 500, vuelve al
 * formulario con un aviso arriba que dice que no se guardó. Inertia conserva lo escrito: sus envíos (post, put, patch,
 * delete) preservan el estado de la página por defecto.
 *
 * El aviso no se pone debajo de un campo a propósito: los nombres se protegen con índices sobre `LOWER(name)` y Laravel
 * no puede leer la columna de esos errores (en PostgreSQL la expresión no encaja con su patrón; en SQLite llega el
 * nombre del índice), y un índice compuesto o parcial podría señalar un campo que no es el del choque.
 *
 * Solo para envíos de Inertia (POST, PUT, PATCH, DELETE); lo demás sigue el manejo de siempre. El error se sigue
 * registrando en el log: si la causa es una validación que falta, no queda escondido. Lo registra bootstrap/app.php.
 * Los sitios que ya atrapan el choque a mano (con un mensaje propio, o para reintentar) no llegan aquí.
 */
final class DuplicateRecordResponse
{
    public static function for(UniqueConstraintViolationException $exception, Request $request): ?RedirectResponse
    {
        if (! $request->header('X-Inertia') || $request->isMethodSafe()) {
            return null;
        }

        Inertia::flash('error', __('No se guardó: algún dato ya está registrado (otra persona lo acaba de guardar, o el formulario se envió dos veces). Revisa la lista y vuelve a intentarlo.'));

        return back();
    }
}
