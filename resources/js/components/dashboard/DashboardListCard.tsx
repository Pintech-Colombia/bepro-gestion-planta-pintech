import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import type { ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

export type DashboardListItem = {
    key: string | number;
    href: string;
    title: ReactNode;
    subtitle?: ReactNode;
    /** Una línea más, para lo que pide atención (el motivo de una OP devuelta). */
    note?: ReactNode;
    badge?: ReactNode;
};

type Props = {
    title: string;
    /** Cifras del bloque, arriba de la lista («3 por aprobar · 1 retenido»). */
    summary?: ReactNode;
    items: DashboardListItem[];
    empty: string;
    viewAllHref?: string;
    viewAllLabel?: string;
};

/**
 * Un bloque del dashboard: título, cifras y las primeras filas, cada una con enlace a su registro. El resto está en el
 * listado al que lleva «Ver todos».
 */
export function DashboardListCard({
    title,
    summary,
    items,
    empty,
    viewAllHref,
    viewAllLabel = 'Ver todos',
}: Props) {
    return (
        <Card>
            <CardHeader className="flex-row items-center justify-between gap-3">
                <CardTitle>{title}</CardTitle>
                {viewAllHref && (
                    <Button variant="ghost" size="sm" asChild>
                        <Link href={viewAllHref}>
                            {viewAllLabel}
                            <ArrowRight className="ml-1 h-4 w-4" />
                        </Link>
                    </Button>
                )}
            </CardHeader>
            <CardContent className="space-y-3">
                {summary && (
                    <p className="text-sm text-muted-foreground">{summary}</p>
                )}
                {items.length === 0 ? (
                    <p className="py-4 text-center text-sm text-muted-foreground">
                        {empty}
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {items.map((item) => (
                            <li key={item.key}>
                                <Link
                                    href={item.href}
                                    className="flex items-start justify-between gap-3 rounded-lg border border-border p-3 transition hover:bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    <div className="min-w-0 space-y-0.5">
                                        <p className="font-medium">
                                            {item.title}
                                        </p>
                                        {item.subtitle && (
                                            <p className="text-sm text-muted-foreground">
                                                {item.subtitle}
                                            </p>
                                        )}
                                        {item.note && (
                                            <p className="text-sm text-warning-text">
                                                {item.note}
                                            </p>
                                        )}
                                    </div>
                                    {item.badge && (
                                        <div className="shrink-0">
                                            {item.badge}
                                        </div>
                                    )}
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}
