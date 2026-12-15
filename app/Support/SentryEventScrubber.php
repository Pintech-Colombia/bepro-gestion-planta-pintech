<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Sentry\Event;
use Sentry\UserDataBag;

/**
 * Último paso antes de que un error salga hacia Sentry (`before_send` en config/sentry.php): quita los datos que las
 * opciones del paquete no cubren y deja solo el ID del usuario. Si devuelve null, el error no se envía.
 */
final class SentryEventScrubber
{
    public const DATABASE_DOWN_KEY = 'sentry:database-down';

    public static function scrub(Event $event): ?Event
    {
        if (self::isRepeatedDatabaseOutage($event)) {
            return null;
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::withoutEmails(self::withoutDatabaseValues($exception->getValue())));
        }

        $request = $event->getRequest();

        if (is_string($request['url'] ?? null)) {
            // El enlace de restablecer la contraseña lleva su token en la ruta.
            $request['url'] = preg_replace('#/reset-password/[^/?]+#', '/reset-password/[token]', $request['url']);
            $event->setRequest($request);
        }

        // `hasUser()` no consulta la base: el error puede ser justo que la base no responde.
        $event->setUser(Auth::hasUser() ? UserDataBag::createFromUserIdentifier((string) Auth::id()) : null);

        return $event;
    }

    /**
     * Con la base caída, la cola y el programador repiten el mismo error cada minuto: en un fin de semana gastarían el
     * cupo del mes, que comparten staging y producción. Basta un aviso por hora. En archivo, porque la caché de la app
     * vive en la base; si el archivo tampoco responde, el error se envía.
     */
    private static function isRepeatedDatabaseOutage(Event $event): bool
    {
        foreach ($event->getExceptions() as $exception) {
            // Clase 08: no hay conexión con la base.
            if (str_contains($exception->getValue(), 'SQLSTATE[08')) {
                return ! rescue(
                    fn (): bool => Cache::store('file')->add(self::DATABASE_DOWN_KEY, true, now()->addHour()),
                    true,
                    report: false,
                );
            }
        }

        return false;
    }

    /**
     * PostgreSQL agrega la fila que falló en otra línea («DETAIL: Failing row contains (…)») y Laravel el SQL con los
     * valores puestos («(Connection: …, SQL: …)»). Queda la primera línea, que dice el error y la restricción.
     */
    private static function withoutDatabaseValues(string $message): string
    {
        if (! str_contains($message, 'SQLSTATE[')) {
            return $message;
        }

        $error = trim(Str::before(Str::before($message, "\n"), ' (Connection: '));

        // Clase 22, dato inválido: la primera línea cita el valor («invalid input syntax for type bigint: "…"»). En las
        // demás, las comillas son nombres de columnas y restricciones.
        return str_contains($error, 'SQLSTATE[22')
            ? (string) preg_replace('/"(?:.*"|.*$)/', '"…"', $error)
            : $error;
    }

    private static function withoutEmails(string $message): string
    {
        return (string) preg_replace('/[^\s@<>"\'(),:;]+@[^\s@<>"\'(),:;]+/', '[correo]', $message);
    }
}
