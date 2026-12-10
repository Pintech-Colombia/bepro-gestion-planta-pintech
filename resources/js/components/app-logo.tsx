import { usePage } from '@inertiajs/react';

/**
 * Logo del menú lateral: el ícono de Pintech y el nombre del sistema (`config('app.name')`).
 * Guía de marca: /docs/LOGOS.md
 */
export default function AppLogo() {
    const { name } = usePage().props;

    return (
        <div className="flex min-w-0 items-center gap-2">
            <div className="flex aspect-square size-12 items-center justify-center rounded-lg bg-sidebar-primary/10">
                <img
                    src="/images/logo-icon.svg?v=1.1"
                    alt="Logo de Pintech"
                    width={40}
                    height={40}
                    className="size-9 object-contain"
                />
            </div>

            <span className="min-w-0 flex-1 truncate text-left leading-tight font-semibold text-sidebar-foreground">
                {name}
            </span>
        </div>
    );
}
