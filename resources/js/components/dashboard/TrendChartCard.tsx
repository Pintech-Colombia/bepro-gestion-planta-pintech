import { useState } from 'react';
import { Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts';

import type { DashboardBlocks } from '@/components/dashboard/types';
import { formatSafeDate } from '@/components/formatted-date';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    ChartContainer,
    ChartLegend,
    ChartLegendContent,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import type { ChartConfig } from '@/components/ui/chart';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { formatKind } from '@/lib/formatters';

type Props = {
    productionTrend?: DashboardBlocks['production_trend'];
    quotesTrend?: DashboardBlocks['quotes_trend'];
};

type View = 'days' | 'weeks' | 'months' | 'quotes';

type Point = {
    /** Etiqueta corta del eje («12 nov»). */
    label: string;
    /** Etiqueta del detalle al pasar el cursor («Semana del 10 de noviembre»). */
    fullLabel: string;
} & Record<string, number | string>;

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

/** «2026-11» se lee como el día 1 de ese mes; «2026-11-24», como ese día de planta. */
function periodDay(period: string): string {
    return period.length === 7 ? `${period}-01` : period;
}

const formatKilograms = (value: number) =>
    `${formatKind(Math.round(value), 'quantity')} kg`;

const formatPesos = (value: number) => formatKind(value, 'clientPrice');

function productionPoints(
    rows: { period: string; kilograms: string }[],
    view: 'days' | 'weeks' | 'months',
): Point[] {
    return rows.map((row) => {
        const day = periodDay(row.period);

        return {
            label: formatSafeDate(
                day,
                view === 'months' ? 'month' : 'dayMonth',
            ),
            fullLabel:
                view === 'months'
                    ? formatSafeDate(day, 'monthYear')
                    : view === 'weeks'
                      ? `Semana del ${formatSafeDate(day, 'dayMonthLong')}`
                      : formatSafeDate(day, 'weekday'),
            kilograms: Number(row.kilograms),
        };
    });
}

function quotePoints(
    rows: { period: string; quoted: string; accepted: string }[],
): Point[] {
    return rows.map((row) => {
        const day = periodDay(row.period);

        return {
            label: formatSafeDate(day, 'month'),
            fullLabel: formatSafeDate(day, 'monthYear'),
            quoted: Number(row.quoted),
            accepted: Number(row.accepted),
        };
    });
}

/**
 * El gráfico grande del dashboard (Recharts, con el `chart` de shadcn): kilos producidos por día, semana o mes y, para
 * quien ve cotizaciones, valor cotizado contra aceptado. Las pestañas solo muestran lo que el usuario puede ver.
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
    const config: ChartConfig = isQuotes ? QUOTES_CONFIG : PRODUCTION_CONFIG;
    const data =
        isQuotes && quotesTrend
            ? quotePoints(quotesTrend)
            : productionTrend && view !== 'quotes'
              ? productionPoints(productionTrend[view], view)
              : [];
    const formatValue = isQuotes ? formatPesos : formatKilograms;
    const seriesKeys = Object.keys(config);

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
                <ChartContainer
                    config={config}
                    className="aspect-auto h-64 w-full"
                >
                    <BarChart data={data} accessibilityLayer>
                        <CartesianGrid vertical={false} strokeDasharray="3 3" />
                        <XAxis
                            dataKey="label"
                            tickLine={false}
                            axisLine={false}
                            tickMargin={8}
                            minTickGap={12}
                        />
                        <YAxis
                            tickLine={false}
                            axisLine={false}
                            width={isQuotes ? 96 : 72}
                            tickCount={4}
                            tickFormatter={(value: number) =>
                                formatValue(value)
                            }
                        />
                        <ChartTooltip
                            cursor={{ fill: 'var(--muted)' }}
                            content={
                                <ChartTooltipContent
                                    labelFormatter={(_label, payload) =>
                                        (
                                            payload?.[0]?.payload as
                                                Point | undefined
                                        )?.fullLabel
                                    }
                                    formatter={(value, name, item) => (
                                        <div className="flex w-full items-center gap-2">
                                            <span
                                                className="size-2.5 shrink-0 rounded-[2px]"
                                                style={{
                                                    backgroundColor: item.color,
                                                }}
                                            />
                                            <span className="text-muted-foreground">
                                                {config[String(name)]?.label ??
                                                    name}
                                            </span>
                                            <span className="ml-auto font-medium text-foreground tabular-nums">
                                                {formatValue(Number(value))}
                                            </span>
                                        </div>
                                    )}
                                />
                            }
                        />
                        {seriesKeys.length > 1 && (
                            <ChartLegend content={<ChartLegendContent />} />
                        )}
                        {seriesKeys.map((key) => (
                            <Bar
                                key={key}
                                dataKey={key}
                                fill={`var(--color-${key})`}
                                radius={[4, 4, 0, 0]}
                                maxBarSize={28}
                            />
                        ))}
                    </BarChart>
                </ChartContainer>
            </CardContent>
        </Card>
    );
}
