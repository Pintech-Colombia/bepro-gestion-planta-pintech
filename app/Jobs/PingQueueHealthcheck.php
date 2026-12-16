<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Le dice a Healthchecks.io que el programador y la cola siguen trabajando: el programador lo encola (routes/console.php)
 * y la cola lo ejecuta. Si cualquiera de los dos se detiene, el aviso no llega y Healthchecks manda un correo.
 *
 * Único mientras espera: con la cola detenida no se acumula uno cada diez minutos.
 */
class PingQueueHealthcheck implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public int $uniqueFor = 3600;

    public function handle(): void
    {
        // Si Healthchecks no responde no se reporta: el silencio ya es el aviso, y cada diez minutos gastaría el cupo de
        // errores de Sentry.
        rescue(fn () => Http::timeout(10)->get((string) config('services.healthchecks.queue_ping_url')), report: false);
    }
}
