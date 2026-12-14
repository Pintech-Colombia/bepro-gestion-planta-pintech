<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Para los tests de concurrencia: `RefreshDatabase` no abre su transacción, así los procesos de la carrera ven los
 * datos del test. Lo que el test confirma queda en la base, así que al terminar se marca la base como sucia y el
 * siguiente test de este proceso la recrea con `migrate:fresh`. Laravel llama solo a `tearDownCommitsTestData()` al
 * cerrar cada test que usa el trait, también si el test falla.
 */
trait CommitsTestData
{
    /** @var list<string|null> Lo lee `RefreshDatabase::connectionsToTransact()`: ninguna conexión en transacción. */
    protected array $connectionsToTransact = [];

    protected function tearDownCommitsTestData(): void
    {
        // También en SQLite, donde estos tests se saltan: sin transacción, RefreshDatabase no guardó la conexión en
        // memoria migrada, y el siguiente test la daría por migrada sin tenerla.
        RefreshDatabaseState::$migrated = false;
    }
}
