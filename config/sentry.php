<?php

declare(strict_types=1);

use App\Support\SentryEventScrubber;

/*
| Sentry: avisa de los errores no controlados. Solo errores, y sin datos del negocio: Sentry es un tercero y por la app
| pasan fórmulas, costos y clientes. Sin DSN (local y pruebas) no se envía nada.
|
| Todo lo que el paquete puede recolectar queda apagado aquí, no en el `.env`: encender algo debe pasar por revisión. Lo
| que no se puede apagar con una opción lo quita SentryEventScrubber.
*/

return [

    'dsn' => env('SENTRY_LARAVEL_DSN'),

    // El commit de la imagen (Dockerfile de servidor). El entorno lo toma solo de APP_ENV.
    'release' => env('SENTRY_RELEASE') ?: null,

    'before_send' => [SentryEventScrubber::class, 'scrub'],

    'data_collection' => [
        'user_info' => false,
        'cookies' => ['mode' => 'off'],
        'http_headers' => [
            'request' => ['mode' => 'off'],
            'response' => ['mode' => 'off'],
        ],
        // Los formularios: precios, fórmulas, clientes, contraseñas.
        'http_bodies' => [],
        // Los filtros de los listados: nombres y NIT de clientes.
        'url_query_params' => ['mode' => 'off'],
        'gen_ai' => ['inputs' => false, 'outputs' => false],
        // Los valores de las consultas. El SQL sí va, con `?` en su lugar.
        'database_query_data' => false,
        'queues' => false,
        'stack_frame_variables' => false,
        // Líneas de código alrededor de la que falló.
        'frame_context_lines' => 5,
    ],

    // Lo que pasó justo antes del error.
    'breadcrumbs' => [
        // El contexto de los logs lleva costos y cantidades.
        'logs' => false,
        // Las claves del límite de intentos del login llevan el correo.
        'cache' => false,
        'livewire' => false,
        'sql_queries' => true,
        'sql_bindings' => false,
        'queue_info' => true,
        // La línea completa del comando: `users:grant-super-admin` recibe un correo. Se reconoce por el archivo del error.
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],

    // Rendimiento, logs y métricas: apagados. Solo errores.
    'traces_sample_rate' => null,
    'profiles_sample_rate' => null,
    'enable_logs' => false,
    'enable_metrics' => false,

];
