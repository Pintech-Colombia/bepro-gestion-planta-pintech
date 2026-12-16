<?php

declare(strict_types=1);

use App\Jobs\PingQueueHealthcheck;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

function queueHealthcheckEvent(): Event
{
    return collect(app(Schedule::class)->events())
        ->sole(fn (Event $event): bool => $event->description === PingQueueHealthcheck::class);
}

it('pings Healthchecks through the queue every ten minutes only when the address is set', function (): void {
    Http::fake();

    expect(queueHealthcheckEvent()->expression)->toBe('*/10 * * * *')
        ->and(queueHealthcheckEvent()->filtersPass(app()))->toBeFalse();

    config(['services.healthchecks.queue_ping_url' => 'https://hc-ping.com/test']);

    expect(queueHealthcheckEvent()->filtersPass(app()))->toBeTrue();

    queueHealthcheckEvent()->run(app());

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://hc-ping.com/test' && $request->body() === '');
});

it('does not report an error when Healthchecks is unreachable', function (): void {
    Exceptions::fake();
    Http::fake(fn () => Http::failedConnection());
    config(['services.healthchecks.queue_ping_url' => 'https://hc-ping.com/test']);

    PingQueueHealthcheck::dispatch();

    Http::assertSentCount(1);
    Exceptions::assertNothingReported();
});
