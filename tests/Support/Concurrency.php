<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Throwable;

/**
 * Carreras reales para los tests de concurrencia: cada tarea corre en un proceso hijo (`pcntl_fork`) con su propia
 * conexión a PostgreSQL, y todas arrancan en el mismo instante. Los hijos solo ven datos confirmados, así que el test
 * que lo usa no puede correr dentro de la transacción de `RefreshDatabase` (ver `CommitsTestData`).
 *
 * Solo PostgreSQL: SQLite en memoria no se comparte entre procesos y no tiene bloqueos de fila ni advisory locks.
 */
final class Concurrency
{
    /** Margen para que todos los hijos estén creados antes de arrancar: sin él, el primero termina antes del último. */
    private const START_DELAY_SECONDS = 1.5;

    /** Carpeta de la carrera en curso: los hijos la heredan al nacer y dejan ahí sus resultados y señales. */
    private static ?string $directory = null;

    /** Por qué este entorno no puede correr carreras, o null si puede. */
    public static function unsupportedReason(): ?string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return 'Las carreras solo se prueban en PostgreSQL: los procesos necesitan una base compartida y sus bloqueos.';
        }

        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            return 'Las carreras necesitan las extensiones pcntl y posix.';
        }

        return null;
    }

    /**
     * Corre cada tarea en su propio proceso, todas a la vez, y devuelve lo que cada una retornó, en el mismo orden. Lo
     * que devuelve una tarea viaja como JSON. Si una tarea lanza una excepción, su resultado es
     * `['exception' => clase, 'message' => mensaje]`.
     *
     * @param  list<Closure(): mixed>  $tasks
     * @return list<mixed>
     */
    public static function run(array $tasks): array
    {
        $directory = self::$directory = sys_get_temp_dir().'/pintech-concurrency-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $startAt = microtime(true) + self::START_DELAY_SECONDS;

        // Ningún hijo debe heredar el socket del padre: dos procesos sobre la misma conexión se pisan los mensajes.
        DB::disconnect();

        $pids = [];
        foreach ($tasks as $index => $task) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new \RuntimeException('No se pudo crear el proceso de la carrera.');
            }

            if ($pid === 0) {
                self::runChild($task, "{$directory}/{$index}.json", $startAt);
            }

            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        DB::reconnect();

        $results = [];
        foreach (array_keys($tasks) as $index) {
            $file = "{$directory}/{$index}.json";
            $results[] = is_file($file)
                ? json_decode((string) file_get_contents($file), true)
                : ['exception' => 'missing', 'message' => 'El proceso terminó sin dejar resultado.'];
            @unlink($file);
        }
        array_map('unlink', glob("{$directory}/*.signal") ?: []);
        @rmdir($directory);
        self::$directory = null;

        return $results;
    }

    /**
     * La tarea, avisando a las demás en cuanto ejecuta una consulta que cumple `$matches`. Con `after()` otra tarea
     * arranca justo en ese punto, por ejemplo cuando completar una OP ya leyó la orden: así la escritura corta cae
     * dentro de la larga en cualquier máquina, sin depender de cuánto tarda cada una.
     *
     * @param  Closure(string): bool  $matches  recibe el SQL de cada consulta
     * @param  Closure(): mixed  $task
     * @return Closure(): mixed
     */
    public static function signalWhen(string $signal, Closure $matches, Closure $task): Closure
    {
        return function () use ($signal, $matches, $task): mixed {
            $file = self::signalFile($signal);

            DB::listen(function (QueryExecuted $query) use ($matches, $file): void {
                if (! is_file($file) && $matches($query->sql)) {
                    touch($file);
                }
            });

            return $task();
        };
    }

    /**
     * La tarea, esperando a que otra dé la señal (`signalWhen()`). Si la señal no llega en `$timeoutMs` (la otra tarea
     * se rechazó antes de esa consulta), arranca igual.
     *
     * @param  Closure(): mixed  $task
     * @return Closure(): mixed
     */
    public static function after(string $signal, Closure $task, int $timeoutMs = 5000): Closure
    {
        return function () use ($signal, $task, $timeoutMs): mixed {
            $file = self::signalFile($signal);
            $deadline = microtime(true) + $timeoutMs / 1000;

            while (! is_file($file) && microtime(true) < $deadline) {
                usleep(500);
            }

            return $task();
        };
    }

    /**
     * Resultado de una petición dentro de una tarea: estado HTTP, errores de validación, aviso de error y, si hubo un
     * 500, la excepción que lo causó.
     *
     * @return array{status: int, errors: array<string, list<string>>, flash_error: ?string, exception: ?string}
     */
    public static function describe(TestResponse $response): array
    {
        // La sesión de los tests guarda los errores ya serializados (un arreglo por bolsa), no como ViewErrorBag.
        $errors = session('errors');
        $errors = is_object($errors) ? $errors->getBag('default')->toArray() : ($errors['default']['messages'] ?? []);

        return [
            'status' => $response->status(),
            'errors' => $errors,
            'flash_error' => session('inertia.flash_data.error') ?: null,
            'exception' => $response->status() >= 500 && $response->exception !== null
                ? $response->exception::class.': '.mb_substr($response->exception->getMessage(), 0, 300)
                : null,
        ];
    }

    private static function signalFile(string $signal): string
    {
        if (self::$directory === null) {
            throw new \LogicException('Las señales solo existen dentro de Concurrency::run().');
        }

        return self::$directory.'/'.preg_replace('/[^a-z0-9_-]/i', '', $signal).'.signal';
    }

    private static function runChild(Closure $task, string $file, float $startAt): never
    {
        try {
            DB::purge();
            time_sleep_until($startAt);
            $result = $task();
        } catch (Throwable $exception) {
            $result = ['exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 300)];
        }

        file_put_contents($file, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));

        // Sin destructores ni el cierre de PHPUnit: el hijo comparte con el padre los archivos y la salida.
        posix_kill(posix_getpid(), SIGKILL);

        exit(1);
    }
}
