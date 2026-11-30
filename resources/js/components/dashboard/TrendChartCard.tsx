import { useState } from 'react';

import {
    PeriodBarChart,
    toChartPoints,
} from '@/components/charts/period-bar-chart';
import type { DashboardBlocks } from '@/components/dashboard/types';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import type { ChartConfig } from '@/components/ui/chart';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { formatKind } from '@/lib/formatters';

type Props = {
    productionTrend?: DashboardBlocks['production_trend'];
    quotesTrend?: DashboardBlocks['quotes_trend'];
};

type View = 'days' | 'weeks' | 'months' | 'quotes';

const VIEWS: Record<View, { label: string; description: string }> = {
    days: {
        label: '30 días',
        description: 'Kilos producidos por día (OP completadas).',
    },
    weeks: {
        label: '12 semanas',
        description: 'Kilos producidos por semana, de lunes a domingo.',
    },
    months: {
        label: '12 meses',
        description: 'Kilos producidos por mes.',
    },
    quotes: {
        label: 'Cotizaciones',
        description:
            'Valor cotizado contra aceptado por mes, según la fecha de la cotización.',
    },
};

// Colores de los tokens `--chart-*`, validados en claro y oscuro (contraste y daltonismo). Cada serie conserva el suyo.
const PRODUCTION_CONFIG = {
    kilograms: { label: 'Kilos', color: 'var(--chart-1)' },
} satisfies ChartConfig;

const QUOTES_CONFIG = {
    quoted: { label: 'Cotizado', color: 'var(--chart-2)' },
    accepted: { label: 'Aceptado', color: 'var(--chart-1)' },
} satisfies ChartConfig;

/**
 * El gráfico grande del dashboard: kilos producidos (por día, semana o mes) y, para quien ve cotizaciones, valor
 * cotizado contra aceptado. Las pestañas solo muestran lo que el usuario puede ver.
 */
export function TrendChartCard({ productionTrend, quotesTrend }: Props) {
    const views = (Object.keys(VIEWS) as View[]).filter((view) =>
        view === 'quotes'
            ? quotesTrend !== undefined
            : productionTrend !== undefined,
    );
    const [view, setView] = useState<View>(views[0] ?? 'weeks');

    if (views.length === 0) {
        return null;
    }

    const isQuotes = view === 'quotes';

    return (
        <Card>
            <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div className="space-y-1">
                    <CardTitle>
                        {isQuotes ? 'Cotizado y aceptado' : 'Producción'}
                    </CardTitle>
                    <CardDescription>{VIEWS[view].description}</CardDescription>
                </div>
                {views.length > 1 && (
                    <ToggleGroup
                        type="single"
                        variant="outline"
                        size="sm"
                        value={view}
                        onValueChange={(value) =>
                            value && setView(value as View)
                        }
                        aria-label="Periodo del gráfico"
                        className="flex-wrap"
                    >
                        {views.map((option) => (
                            <ToggleGroupItem key={option} value={option}>
                                {VIEWS[option].label}
                            </ToggleGroupItem>
                        ))}
                    </ToggleGroup>
                )}
            </CardHeader>
            <CardContent>
                {isQuotes && quotesTrend ? (
                    <PeriodBarChart
                        config={QUOTES_CONFIG}
                        data={toChartPoints(quotesTrend, 'months', [
                            'quoted',
                            'accepted',
                        ])}
                        formatValue={(value) =>
                            formatKind(value, 'clientPrice')
                        }
                        yAxisWidth={96}
                    />
                ) : (
                    productionTrend &&
                    view !== 'quotes' && (
                        <PeriodBarChart
                            config={PRODUCTION_CONFIG}
                            data={toChartPoints(productionTrend[view], view, [
                                'kilograms',
                            ])}
                            formatValue={(value) =>
                                `${formatKind(Math.round(value), 'quantity')} kg`
                            }
                        />
                    )
                )}
            </CardContent>
        </Card>
    );
}
