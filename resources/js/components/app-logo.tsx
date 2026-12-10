import { usePage } from '@inertiajs/react';

/**
 * Logo del menú lateral, que es oscuro: abierto, el logo de Pintech con letras blancas (el de la página web de la
 * empresa); plegado, solo la flor, porque el botón mide 32 px. Guía de marca: /docs/LOGOS.md
 */
export default function AppLogo() {
    const { name } = usePage().props;

    return (
        <>
            <img
                src="/images/logo-pintech-on-dark.png"
                alt={name}
                width={551}
                height={250}
                className="h-10 w-auto group-data-[collapsible=icon]:hidden"
                draggable={false}
            />
            <img
                src="/images/logo-icon.svg?v=2"
                alt={name}
                width={32}
                height={32}
                className="hidden size-8 object-contain p-0.5 group-data-[collapsible=icon]:block"
                draggable={false}
            />
        </>
    );
}
