<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Spatie\Activitylog\Models\Activity;

// Si una de estas tareas deja de correr, nada falla en pantalla: los avisos de vencimiento no llegan y la auditoría crece
// sin límite. El aviso de la cola tiene su prueba en QueueHealthcheckTest.

/** El comando programado con todas sus opciones, tal como lo corre el programador. */
function scheduledEvent(string $command): Event
{
    return collect(app(Schedule::class)->events())
        ->sole(fn (Event $event): bool => str_contains((string) $event->command, $command));
}

it('runs the daily tasks at their plant time', function (string $command, string $expression): void {
    $event = scheduledEvent($command);

    expect($event->expression)->toBe($expression)
        ->and($event->timezone)->toBe('America/Bogota')
        ->and($event->filtersPass(app()))->toBeTrue();
})->with([
    'limpieza de la auditoría' => ['activitylog:clean', '0 3 * * *'],
    'vencimientos de lotes' => ['alerts:check-expiry', '0 6 * * *'],
]);

it('cleans the audit log in production without asking, and keeps the last 180 days', function (): void {
    $old = activity()->log('antiguo');
    $recent = activity()->log('reciente');
    Activity::query()->whereKey($old->id)->update(['created_at' => now()->subDays(181)]);
    Activity::query()->whereKey($recent->id)->update(['created_at' => now()->subDays(179)]);

    // En producción el comando pide confirmación y el programador no tiene quién la dé.
    $this->app->detectEnvironment(fn (): string => 'production');
    $command = strstr((string) scheduledEvent('activitylog:clean')->command, 'activitylog:clean');

    expect(Artisan::call("{$command} --no-interaction"))->toBe(0)
        ->and(Activity::query()->whereKey([$old->id, $recent->id])->pluck('id')->all())->toBe([$recent->id]);
});
