import { usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';

/**
 * El logo de Pintech según el tema: letras oscuras en modo claro y blancas en modo oscuro. Los dos archivos vienen sin
 * margen y con la misma proporción, así que se cambian sin saltar de tamaño. `className` lleva la altura.
 *
 * `loading="lazy"`: el navegador no descarga la imagen que el tema oculta. `name` falta en el 404 de una ruta que no
 * existe (la página de error se pinta sin los props compartidos), de ahí el nombre fijo de respaldo.
 * Guía de marca: /docs/LOGOS.md
 */
export function BrandLogo({ className }: { className?: string }) {
    const alt = usePage().props.name ?? 'Pintech';

    return (
        <>
            <img
                src="/images/logo-pintech.png?v=2"
                alt={alt}
                width={515}
                height={234}
                className={cn('w-auto dark:hidden', className)}
                loading="lazy"
                draggable={false}
            />
            <img
                src="/images/logo-pintech-on-dark.png"
                alt={alt}
                width={551}
                height={250}
                className={cn('hidden w-auto dark:block', className)}
                loading="lazy"
                draggable={false}
            />
        </>
    );
}
