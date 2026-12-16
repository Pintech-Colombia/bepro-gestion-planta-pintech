/**
 * Avisa a Sentry de los errores que ocurren en el navegador (los de Laravel: config/sentry.php). Misma política que en el
 * servidor: solo errores, y sin datos del negocio. El aviso no lleva formularios, filtros, nombres, correos, clics, lo que
 * se escriba en la consola ni el navegador usado. Nunca agregar Session Replay: graba la pantalla.
 *
 * Se importa de primero en `app.tsx` para que ya esté escuchando si falla otro módulo. La configuración llega en
 * `<meta name="sentry">` (app.blade.php) y no al compilar, porque staging y producción usan la misma imagen. Sin ella
 * (local, pruebas, dominio del QR) no se enciende.
 */

import type { Breadcrumb, ErrorEvent } from '@sentry/react';
import { breadcrumbsIntegration, init, setUser } from '@sentry/react';

type SentryConfig = { dsn: string; environment: string; release?: string };

/** Lista cerrada: si una versión nueva del paquete trae otra recolección encendida, no entra sola. */
const KEPT_INTEGRATIONS = [
    'EventFilters',
    'FunctionToString',
    'BrowserApiErrors',
    'GlobalHandlers',
    'LinkedErrors',
    'Dedupe',
];

/** Sin filtros (llevan nombres y NIT de clientes) ni el token de restablecer la contraseña. */
export function withoutPrivateUrlParts(url: string): string {
    return url
        .replace(/[?#].*$/, '')
        .replace(/\/reset-password\/[^/]+/, '/reset-password/[token]');
}

/** El texto de un error: Inertia le pone la dirección completa, con los filtros, a los suyos. */
export function withoutPrivateText(message: string): string {
    return message
        .replace(/(?:https?:\/)?\/[^\s"<>]+/g, withoutPrivateUrlParts)
        .replace(/[^\s@<>"'(),:;]+@[^\s@<>"'(),:;]+/g, '[correo]');
}

/** Lo que pasó antes del error: la página y las peticiones, solo con su dirección. */
export function scrubBreadcrumb(breadcrumb: Breadcrumb): Breadcrumb {
    const data = Object.fromEntries(
        ['url', 'from', 'to', 'method', 'status_code']
            .filter((key) => breadcrumb.data?.[key] !== undefined)
            .map((key) => {
                const value: unknown = breadcrumb.data?.[key];

                return [
                    key,
                    typeof value === 'string'
                        ? withoutPrivateUrlParts(value)
                        : value,
                ];
            }),
    );

    return { ...breadcrumb, message: undefined, data };
}

export function scrubEvent(event: ErrorEvent, pageUrl: string): ErrorEvent {
    for (const exception of event.exception?.values ?? []) {
        if (exception.value) {
            exception.value = withoutPrivateText(exception.value);
        }

        // Si el error no trae traza, el paquete pone la dirección de la página como archivo.
        for (const frame of exception.stacktrace?.frames ?? []) {
            if (frame.filename) {
                frame.filename = withoutPrivateUrlParts(frame.filename);
            }
        }
    }

    return {
        ...event,
        // Lo llena el paquete cuando el navegador avisa con un texto y no con un error.
        message: event.message && withoutPrivateText(event.message),
        request: { url: withoutPrivateUrlParts(pageUrl) },
        user: event.user?.id ? { id: event.user.id } : undefined,
        // Los argumentos de la función que falló: pueden llevar datos.
        extra: undefined,
    };
}

/** Solo el ID: quién es se busca en la app. */
export function identifySentryUser(id: number | undefined): void {
    setUser(id === undefined ? null : { id: String(id) });
}

function readConfig(): SentryConfig | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const content = document.querySelector<HTMLMetaElement>(
        'meta[name="sentry"]',
    )?.content;

    return content ? (JSON.parse(content) as SentryConfig) : null;
}

const config = readConfig();

if (config) {
    init({
        ...config,
        // Solo nuestro código: descarta los errores de las extensiones del navegador.
        allowUrls: [window.location.origin],
        // Se cayó la señal del usuario: no es un fallo de la app, y en celular gastaría el cupo del mes.
        ignoreErrors: [/^HttpNetworkError: /],
        dataCollection: {
            userInfo: false,
            cookies: false,
            httpHeaders: { request: false, response: false },
            httpBodies: [],
            urlQueryParams: false,
            stackFrameVariables: false,
        },
        integrations: (defaults) => [
            ...defaults.filter(({ name }) => KEPT_INTEGRATIONS.includes(name)),
            breadcrumbsIntegration({ dom: false }),
        ],
        beforeBreadcrumb: scrubBreadcrumb,
        beforeSend: (event) => scrubEvent(event, window.location.href),
    });
}
