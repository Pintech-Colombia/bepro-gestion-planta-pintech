<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\SentryEventScrubber;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Sentry\Event;
use Sentry\Laravel\ServiceProvider;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Sentry es un tercero: estas pruebas miran el paquete completo que saldría, no la configuración, para que una
 * actualización del paquete que empiece a recolectar algo nuevo también las haga fallar.
 */
beforeEach(function (): void {
    $this->transport = new class implements TransportInterface
    {
        /** @var list<Event> */
        public array $events = [];

        public function send(Event $event): Result
        {
            $this->events[] = $event;

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    };

    config([
        'sentry.dsn' => 'https://public@example.com/1',
        'sentry.transport' => $this->transport,
    ]);
    app()->forgetInstance(HubInterface::class);

    // El paquete solo se engancha a las peticiones y a los eventos si arranca con DSN, y las pruebas arrancan sin él.
    app()->getProvider(ServiceProvider::class)->boot();

    $this->payload = function (): string {
        expect($this->transport->events)->toHaveCount(1);

        return stripslashes((new PayloadSerializer(new Options))->serialize($this->transport->events[0]));
    };
});

afterEach(fn () => SentrySdk::init());

// Los secretos son al azar y no texto fijo: el paquete lleva las líneas de código cercanas al error, y entre ellas está
// esta prueba.

it('reports an unhandled error without form data, filters, headers or personal data', function (): void {
    [$cost, $filter, $header, $name] = [Str::random(20), Str::random(20), Str::random(20), Str::random(20)];
    $user = User::factory()->create(['name' => $name, 'email' => Str::lower($name).'@pintech.test']);
    Route::middleware('web')->post('/_sentry/boom', function () use ($cost): void {
        Log::warning('Aviso de prueba', ['cost' => $cost]);
        DB::table('users')->where('name', $cost)->exists();

        throw new RuntimeException('Falla de prueba');
    });

    $this->actingAs($user)
        ->withHeader('X-Privado', $header)
        ->post('/_sentry/boom?search='.$filter, ['unit_cost' => $cost])
        ->assertServerError();

    $payload = ($this->payload)();
    $event = $this->transport->events[0];

    // Lo que sí debe llegar para poder corregir el error.
    expect($event->getExceptions()[0]->getValue())->toBe('Falla de prueba')
        ->and($event->getRequest())->toBe(['url' => url('/_sentry/boom'), 'method' => 'POST'])
        ->and($event->getUser()?->getId())->toBe((string) $user->id)
        ->and(collect($event->getBreadcrumbs())->map->getCategory()->all())->toContain('db.sql.query');

    expect($payload)
        ->not->toContain($cost)
        ->not->toContain($filter)
        ->not->toContain($header)
        ->not->toContain($name)
        ->not->toContain($user->email)
        ->not->toContain('127.0.0.1');
});

it('keeps the database error but not the values of the failed row', function (): void {
    $name = Str::random(20);
    Route::post('/_sentry/boom', fn () => DB::table('users')->insert(['name' => $name]));

    $this->post('/_sentry/boom')->assertServerError();

    expect(($this->payload)())
        ->toContain('SQLSTATE[')
        ->not->toContain($name);
});

it('hides the value PostgreSQL rejects in the first line of the error', function (): void {
    $value = Str::random(20);
    Route::get('/_sentry/boom', fn () => DB::table('users')->where('id', $value)->exists());

    $this->get('/_sentry/boom')->assertServerError();

    expect(($this->payload)())
        ->toContain('invalid input syntax for type bigint')
        ->not->toContain($value);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'SQLite no valida el tipo.');

it('hides emails in error messages and in the arguments of a failed command', function (): void {
    $email = Str::lower(Str::random(20)).'@pintech.test';
    Artisan::command('sentry-boom {email}', fn () => throw new RuntimeException('No se pudo avisar a '.$this->argument('email')));

    // Como en el servidor: el kernel de consola dispara los eventos con la línea completa (en pruebas vienen apagados).
    $input = new StringInput("sentry-boom {$email}");
    app(Kernel::class)->rerouteSymfonyCommandEvents()->handle($input, new NullOutput);

    expect(($this->payload)())
        ->toContain('No se pudo avisar a [correo]')
        ->not->toContain($email);
});

it('reports an unreachable database once per hour instead of using up the monthly quota', function (): void {
    Cache::store('file')->forget(SentryEventScrubber::DATABASE_DOWN_KEY);
    $down = fn () => report(new PDOException('SQLSTATE[08006] [7] could not translate host name "postgres"'));

    $down();
    $down();
    expect($this->transport->events)->toHaveCount(1);

    $this->travel(61)->minutes();
    $down();
    expect($this->transport->events)->toHaveCount(2);

    Cache::store('file')->forget(SentryEventScrubber::DATABASE_DOWN_KEY);
});

it('hides the token of the password reset link', function (): void {
    $token = Str::random(20);
    Route::get('/reset-password/{token}/boom', fn () => throw new RuntimeException('Falla de prueba'));

    $this->get("/reset-password/{$token}/boom")->assertServerError();

    expect(($this->payload)())->not->toContain($token)
        ->and($this->transport->events[0]->getRequest()['url'])->toBe(url('/reset-password/[token]/boom'));
});

it('does not report expected errors', function (): void {
    $this->get('/no-existe')->assertNotFound();
    $this->post(route('login'), [])->assertSessionHasErrors();

    expect(Auth::check())->toBeFalse()
        ->and($this->transport->events)->toBe([]);
});

it('turns on browser error reporting only with a DSN and never on the public QR host', function (): void {
    $this->get(route('login'))->assertOk()->assertDontSee('name="sentry"', false);

    config(['services.sentry_browser.dsn' => 'https://public@example.com/2']);

    $this->get(route('login'))->assertOk()->assertSee('name="sentry"', false);
    $this->get('http://'.config('qr.host').'/no-existe')->assertNotFound()->assertDontSee('name="sentry"', false);
});
