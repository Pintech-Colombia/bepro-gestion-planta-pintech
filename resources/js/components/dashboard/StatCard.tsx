import { Link } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';

import { Card, CardContent } from '@/components/ui/card';
import { cn } from '@/lib/utils';

interface StatCardProps {
    icon: LucideIcon;
    label: string;
    /** Sin valor (el usuario no tiene permiso sobre el dato), la tarjeta no se muestra. */
    value?: ReactNode;
    /** Tinte del icono con los tokens de tono (DESIGN.md §4), p. ej. `bg-success/10 text-success-text`. */
    iconClassName?: string;
    /** Con enlace, la tarjeta entera abre la pantalla del dato (p. ej. el listado ya filtrado). */
    href?: string;
}

/**
 * Una cifra del dashboard (KPI): etiqueta y número con la tipografía de DESIGN.md §5.
 */
export function StatCard({
    icon: Icon,
    label,
    value,
    iconClassName = 'bg-muted text-muted-foreground',
    href,
}: StatCardProps) {
    if (value === undefined) {
        return null;
    }

    const card = (
        <Card className={cn(href && 'h-full transition hover:bg-muted/40')}>
            <CardContent className="flex items-center gap-4">
                <div className={cn('rounded-lg p-2.5', iconClassName)}>
                    <Icon className="size-5" />
                </div>
                <div className="min-w-0">
                    <p className="text-xs font-medium text-muted-foreground">
                        {label}
                    </p>
                    <p className="text-2xl font-semibold tabular-nums">
                        {value}
                    </p>
                </div>
            </CardContent>
        </Card>
    );

    return href ? (
        <Link
            href={href}
            className="block rounded-xl focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        >
            {card}
        </Link>
    ) : (
        card
    );
}
