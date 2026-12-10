import { createInertiaApp, router } from '@inertiajs/react';
import { ConfirmDialogProvider } from '@/components/confirm-dialog';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/Settings/layout';
import { focusFirstError } from '@/lib/focus-first-error';
import { setPlantTimezone } from '@/lib/plant-time';

/**
 * Las props compartidas de la página inicial, antes de que Inertia dibuje nada. Inertia 3 la manda en
 * `<script data-page="app" type="application/json">`, no en un atributo del `<div id="app">`.
 */
function initialPageProps(): { name?: string; plantTimezone?: string } {
    if (typeof document === 'undefined') {
        return {};
    }

    try {
        const script = document.querySelector('script[data-page="app"]');

        return JSON.parse(script?.textContent ?? '{}')?.props ?? {};
    } catch {
        return {};
    }
}

const initialProps = initialPageProps();
// El nombre del sistema llega del servidor (`config('app.name')`). El último respaldo es para una página que se pinte
// sin las props compartidas.
const appName = initialProps.name || import.meta.env.VITE_APP_NAME || 'Pintech';

// La zona de planta para mostrar las horas (`lib/plant-time`). Se fija antes del primer render, una sola vez: no cambia
// entre páginas.
setPlantTimezone(initialProps.plantTimezone);

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'welcome':
            case name === 'ErrorPage':
                return null;
            // Login y recuperación tienen UI propia (split)
            case name === 'auth/login':
            case name === 'auth/forgot-password':
                return null;
            case name.startsWith('Public/'):
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('Settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                <ConfirmDialogProvider>{app}</ConfirmDialogProvider>
            </TooltipProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();

// Tras un envío con errores del servidor, el foco va al primer campo con error en todos los formularios (INV-11). Se
// espera a que React pinte los mensajes y los atributos del campo antes de buscarlo.
router.on('error', (event) => {
    window.setTimeout(() => focusFirstError(event.detail.errors), 50);
});

// Tras cualquier envío que cambia datos, se borran las páginas precargadas por el menú: si no, al volver por el menú se
// verían hasta 30 s sin el cambio. Con `finish` y no `success`: si el servidor guardó pero la respuesta se perdió, también
// se borran. Un envío con `useHttp` no pasa por aquí y lo pide él mismo (`quick-client-dialog.tsx`).
router.on('finish', (event) => {
    const { method } = event.detail.visit;

    if (method !== 'get' && method !== 'query') {
        router.flushAll();
    }
});
