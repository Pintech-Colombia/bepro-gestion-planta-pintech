import { usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';

/**
 * El logo de Pintech según el tema: letras oscuras en modo claro y blancas en modo oscuro. Los dos archivos vienen sin
 * margen y con la misma proporción, así que se cambian sin saltar de tamaño. `className` lleva la altura.
 * Guía de marca: /docs/LOGOS.md
 */
export function BrandLogo({ className }: { className?: string }) {
    const { name } = usePage().props;

    return (
        <>
            <img
                src="/images/logo-pintech.png?v=2"
                alt={name}
                width={515}
                height={234}
                className={cn('w-auto dark:hidden', className)}
                draggable={false}
            />
            <img
                src="/images/logo-pintech-on-dark.png"
                alt={name}
                width={551}
                height={250}
                className={cn('hidden w-auto dark:block', className)}
                draggable={false}
            />
        </>
    );
}
