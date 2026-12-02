<?php

declare(strict_types=1);

namespace App\Jobs\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Encola un trabajo único (`ShouldBeUnique…`) cuando la transacción se confirma. No se usa `dispatch()->afterCommit()`:
 * espera para encolar, pero toma el bloqueo de unicidad de inmediato. Con la caché en la base, si ya hay uno igual en
 * cola, ese choque ocurre dentro de la transacción y PostgreSQL la aborta entera (25P02): se perdía el movimiento o la OP.
 * Sin transacción abierta, encola ya.
 */
trait DispatchesAfterCommit
{
    public static function dispatchAfterCommit(int $id): void
    {
        DB::afterCommit(static fn () => static::dispatch($id));
    }
}
