<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Support\DeploymentEnvironment;
use Illuminate\Database\Seeder;

/**
 * Datos de prueba: en desarrollo, pruebas y staging; nunca en producción. Los datos reales llegan por el importador o por
 * pantalla. La regla vive aquí y no en cada `run()`: `db:seed` (con o sin `--class`) y `call()` entran por `__invoke`.
 */
abstract class DemoDataSeeder extends Seeder
{
    /**
     * @param  array<string, mixed>  $parameters
     */
    public function __invoke(array $parameters = []): mixed
    {
        if (! DeploymentEnvironment::allowsDemoData()) {
            $this->command?->warn(class_basename(static::class).' omitido: datos de prueba, nunca en producción.');

            return null;
        }

        return parent::__invoke($parameters);
    }
}
