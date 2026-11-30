import { Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts';

import { formatSafeDate } from '@/components/formatted-date';
import {
    ChartContainer,
    ChartLegend,
    ChartLegendContent,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import type { ChartConfig } from '@/components/ui/chart';

export type PeriodGranularity = 'days' | 'weeks' | 'months';

export type ChartPoint = {
    /** Etiqueta corta del eje («12 nov»). */
    label: string;
    /** Etiqueta del detalle al pasar el cursor («Semana del 10 de noviembre»). */
    fullLabel: string;
} & Record<string, number | string>;

/** «2026-11» se lee como el día 1 de ese mes; «2026-11-24», como ese día de planta. */
function periodDay(period: string): string {
    return period.length === 7 ? `${period}-01` : period;
}

/**
 * Las filas de `App\Support\PeriodSeries` (`period` y un valor por serie, como texto decimal) en puntos del gráfico,
 * con sus etiquetas de fecha.
 */
export function toChartPoints(
    rows: ({ period: string } & Record<string, string>)[],
    granularity: PeriodGranularity,
    keys: string[],
): ChartPoint[] {
    return rows.map((row) => {
        const day = periodDay(row.period);
        const values = Object.fromEntries(
            keys.map((key) => [key, Number(row[key] ?? 0)]),
        );

        return {
            label: formatSafeDate(
                day,
                granularity === 'months' ? 'month' : 'dayMonth',
            ),
            fullLabel:
                granularity === 'months'
                    ? formatSafeDate(day, 'monthYear')
                    : granularity === 'weeks'
                      ? `Semana del ${formatSafeDate(day, 'dayMonthLong')}`
                      : formatSafeDate(day, 'weekday'),
            ...values,
        };
    });
}

type Props = {
    /** Una entrada por serie, con su etiqueta y su color (`var(--chart-N)`). */
    config: ChartConfig;
    data: ChartPoint[];
    formatValue: (value: number) => string;
    /** Ancho del eje Y: más ancho para pesos que para cantidades. */
    yAxisWidth?: number;
};

/**
 * Barras por periodo (Recharts, con el `chart` de shadcn): rejilla tenue, leyenda con dos o más series y el detalle al
 * pasar el cursor con los formatos del proyecto. Lo usan el inicio y la ficha de MP.
 */
export function PeriodBarChart({
    config,
    data,
    formatValue,
    yAxisWidth = 72,
}: Props) {
    const seriesKeys = Object.keys(config);

    return (
        <ChartContainer config={config} className="aspect-auto h-64 w-full">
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
                    width={yAxisWidth}
                    tickCount={4}
                    tickFormatter={(value: number) => formatValue(value)}
                />
                <ChartTooltip
                    cursor={{ fill: 'var(--muted)' }}
                    content={
                        <ChartTooltipContent
                            labelFormatter={(_label, payload) =>
                                (
                                    payload?.[0]?.payload as
                                        ChartPoint | undefined
                                )?.fullLabel
                            }
                            formatter={(value, name, item) => (
                                <div className="flex w-full items-center gap-2">
                                    <span
                                        className="size-2.5 shrink-0 rounded-[2px]"
                                        style={{ backgroundColor: item.color }}
                                    />
                                    <span className="text-muted-foreground">
                                        {config[String(name)]?.label ?? name}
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
    );
}
