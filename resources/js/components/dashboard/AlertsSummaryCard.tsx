import { Link, usePage } from '@inertiajs/react';
import { BellRing } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { index as alertsIndex } from '@/routes/alerts';
import type { AlertBreakdown } from './types';

interface AlertsSummaryCardProps {
    breakdown: AlertBreakdown;
}

/**
 * Alertas abiertas en conteos: uno por cada tipo que tiene alguna, con la etiqueta del enum y enlace al listado de
 * alertas filtrado por ese tipo. La lista de las recientes ya está en la campana: aquí no se repite. Los tipos que el
 * usuario no puede ver llegan en 0 y no se muestran.
 */
export function AlertsSummaryCard({ breakdown }: AlertsSummaryCardProps) {
    const { enums } = usePage().props;
    const counts = Object.entries(breakdown).filter(
        (entry): entry is [string, number] => (entry[1] ?? 0) > 0,
    );

    return (
        <Card>
            <CardHeader className="flex-row items-center justify-between gap-3">
                <CardTitle className="flex items-center gap-2">
                    <BellRing className="size-5 text-warning-text" />
                    Alertas abiertas
                </CardTitle>
                <Button size="sm" variant="ghost" asChild>
                    <Link href={alertsIndex().url}>Ver todas</Link>
                </Button>
            </CardHeader>
            <CardContent>
                {counts.length === 0 ? (
                    <p className="py-4 text-center text-sm text-muted-foreground">
                        No hay alertas abiertas.
                    </p>
                ) : (
                    <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                        {counts.map(([type, total]) => (
                            <li key={type}>
                                <Link
                                    href={alertsIndex({ query: { type } }).url}
                                    className="block rounded-lg bg-muted/50 p-2 text-center transition hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    <span className="block text-2xl font-semibold tabular-nums">
                                        {total}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        {enums?.AlertType?.[type]?.label ??
                                            type}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}
