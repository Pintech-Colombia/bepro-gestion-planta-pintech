import { Link } from '@inertiajs/react';
import {
    CalendarClock,
    Gauge,
    Receipt,
    Scale,
    TrendingDown,
    TrendingUp,
} from 'lucide-react';
import { useState } from 'react';
import {
    CartesianGrid,
    Line,
    LineChart,
    ReferenceLine,
    XAxis,
    YAxis,
} from 'recharts';

import {
    PeriodBarChart,
    toChartPoints,
} from '@/components/charts/period-bar-chart';
import type { PeriodGranularity } from '@/components/charts/period-bar-chart';
import { formatSafeDate } from '@/components/formatted-date';
import { KpiCard } from '@/components/kpi-card';
import { Card, CardContent } from '@/components/ui/card';
import {
    ChartContainer,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import type { ChartConfig } from '@/components/ui/chart';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { formatKind } from '@/lib/formatters';
import { show as productionOrderShow } from '@/routes/production-orders';

type PriceLot = {
    id: number;
    lot_number: string | null;
    supplier: string | null;
    entry_date: string;
    quantity: string;
    unit_price: string;
};

type PriceExtreme = {
    unit_price: string;
    supplier: string | null;
    entry_date: string;
};

type SeriesRow = { period: string; consumed: string; received: string };

export type RawMaterialAnalysisData = {
    /** Solo con `costs.view`. */
    prices?: {
        lots: PriceLot[];
        last: { unit_price: string; change: string | null } | null;
        weighted_average: string | null;
        cheapest: PriceExtreme | null;
        priciest: PriceExtreme | null;
    };
    consumption: {
        weeks: SeriesRow[];
        months: SeriesRow[];
        /** Null sin un mes completo de historial. */
        monthly_average: string | null;
        coverage_days: number | null;
        last: {
            date: string;
            quantity: string;
            production_order: { id: number; order_number: string } | null;
            is_shrink_wrap: boolean;
        } | null;
    };
};

// Colores de los tokens `--chart-*`, validados en claro y oscuro (dashboard). Cada serie conserva el suyo.
const CONSUMPTION_CONFIG = {
    consumed: { label: 'Consumo', color: 'var(--chart-1)' },
    received: { label: 'Entradas', color: 'var(--chart-2)' },
} satisfies ChartConfig;

const PRICE_CONFIG = {
    unit_price: { label: 'Precio unitario', color: 'var(--chart-1)' },
} satisfies ChartConfig;

const GRANULARITY_LABELS: Record<Exclude<PeriodGranularity, 'days'>, string> = {
    weeks: '12 semanas',
    months: '12 meses',
};

/**
 * Pestaña «Precios» de la ficha de una MP (solo con `costs.view`): el precio unitario de cada lote del último año contra
 * el precio actual, con sus cifras. Los datos llegan calculados del servidor (`RawMaterialAnalysisService`).
 */
export function RawMaterialPricesPanel({
    prices,
    unitSymbol,
    currentPrice,
}: {
    prices: NonNullable<RawMaterialAnalysisData['prices']>;
    unitSymbol: string;
    currentPrice?: string | null;
}) {
    const perUnit = (value: string | number | null | undefined) =>
        `${formatKind(value, 'unitCost')} / ${unitSymbol}`;
    const extreme = (value: PriceExtreme | null) =>
        value
            ? `${value.supplier ?? 'Sin proveedor'} · ${formatSafeDate(value.entry_date, 'short')}`
            : undefined;
    const data = prices.lots.map((lot) => ({
        ...lot,
        label: formatSafeDate(lot.entry_date, 'dayMonth'),
        price: Number(lot.unit_price),
    }));

    if (prices.lots.length === 0) {
        return (
            <p className="py-6 text-center text-sm text-muted-foreground">
                No entró ningún lote en los últimos 12 meses.
            </p>
        );
    }

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <KpiCard
                    icon={Receipt}
                    label="Último precio de lote"
                    value={perUnit(prices.last?.unit_price)}
                    comparison={{
                        value: prices.last?.unit_price ?? null,
                        previous: null,
                        change: prices.last?.change ?? null,
                    }}
                    comparisonLabel="vs el lote anterior"
                    noComparisonText={
                        prices.lots.length === 1
                            ? 'Es el único lote del año'
                            : undefined
                    }
                    higherIsBetter={false}
                />
                <KpiCard
                    icon={Scale}
                    label="Precio promedio del año"
                    value={perUnit(prices.weighted_average)}
                    note="Ponderado por la cantidad de cada lote."
                />
                <KpiCard
                    icon={TrendingDown}
                    label="Más barato del año"
                    value={perUnit(prices.cheapest?.unit_price)}
                    note={extreme(prices.cheapest)}
                />
                <KpiCard
                    icon={TrendingUp}
                    label="Más caro del año"
                    value={perUnit(prices.priciest?.unit_price)}
                    note={extreme(prices.priciest)}
                />
            </div>

            <ChartContainer
                config={PRICE_CONFIG}
                className="aspect-auto h-64 w-full"
            >
                <LineChart data={data} accessibilityLayer>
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
                        width={96}
                        tickCount={4}
                        // Margen del 10 % arriba y abajo: con un solo lote, «auto» dejaba marcas de un peso.
                        domain={[
                            (dataMin: number) => Math.floor(dataMin * 0.9),
                            (dataMax: number) => Math.ceil(dataMax * 1.1),
                        ]}
                        allowDecimals={false}
                        tickFormatter={(value: number) =>
                            formatKind(value, 'unitCost')
                        }
                    />
                    {currentPrice && (
                        <ReferenceLine
                            y={Number(currentPrice)}
                            stroke="var(--muted-foreground)"
                            strokeDasharray="4 4"
                            // Si el precio actual cae fuera del rango de los lotes, el eje se estira para mostrarlo.
                            ifOverflow="extendDomain"
                            label={{
                                value: 'Precio actual',
                                position: 'insideTopRight',
                                fill: 'var(--muted-foreground)',
                                fontSize: 12,
                            }}
                        />
                    )}
                    <ChartTooltip
                        content={
                            <ChartTooltipContent
                                hideIndicator
                                labelFormatter={(_label, payload) => {
                                    const lot = payload?.[0]?.payload as
                                        PriceLot | undefined;

                                    return lot
                                        ? `Lote ${lot.lot_number ?? `#${lot.id}`} · ${formatSafeDate(lot.entry_date, 'short')}`
                                        : null;
                                }}
                                formatter={(_value, _name, item) => {
                                    const lot = item.payload as PriceLot;

                                    return (
                                        <div className="grid w-full gap-1">
                                            <span className="font-medium text-foreground tabular-nums">
                                                {perUnit(lot.unit_price)}
                                            </span>
                                            <span className="text-muted-foreground">
                                                {lot.supplier ??
                                                    'Sin proveedor'}{' '}
                                                ·{' '}
                                                {formatKind(
                                                    lot.quantity,
                                                    'quantity',
                                                )}{' '}
                                                {unitSymbol}
                                            </span>
                                        </div>
                                    );
                                }}
                            />
                        }
                    />
                    <Line
                        dataKey="price"
                        type="monotone"
                        stroke="var(--color-unit_price)"
                        strokeWidth={2}
                        dot={{ r: 4, fill: 'var(--color-unit_price)' }}
                        activeDot={{ r: 6 }}
                    />
                </LineChart>
            </ChartContainer>
        </div>
    );
}

/**
 * Pestaña «Consumo» de la ficha de una MP: consumo contra entradas por semana o mes, con el promedio mensual, los días
 * de cobertura y el último consumo. Los datos llegan calculados del servidor (`RawMaterialAnalysisService`).
 */
export function RawMaterialConsumptionPanel({
    consumption,
    unitSymbol,
    tracksInventory,
    canViewProductionOrders,
}: {
    consumption: RawMaterialAnalysisData['consumption'];
    unitSymbol: string;
    tracksInventory: boolean;
    canViewProductionOrders: boolean;
}) {
    const [granularity, setGranularity] =
        useState<Exclude<PeriodGranularity, 'days'>>('weeks');
    const quantity = (value: string | number) =>
        `${formatKind(value, 'quantity')} ${unitSymbol}`;
    const last = consumption.last;
    const lastSource = last?.production_order ? (
        canViewProductionOrders ? (
            <Link
                href={productionOrderShow(last.production_order.id).url}
                className="text-primary hover:underline"
            >
                {last.production_order.order_number}
            </Link>
        ) : (
            last.production_order.order_number
        )
    ) : last?.is_shrink_wrap ? (
        'Termoencogido'
    ) : null;

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <KpiCard
                    icon={Gauge}
                    label="Consumo promedio mensual"
                    value={
                        consumption.monthly_average === null
                            ? 'Sin datos'
                            : quantity(consumption.monthly_average)
                    }
                    note={
                        consumption.monthly_average === null
                            ? 'Todavía no tiene un mes completo de historial.'
                            : 'Promedio de hasta 3 meses completos.'
                    }
                />
                <KpiCard
                    icon={CalendarClock}
                    label="Días de cobertura"
                    value={
                        consumption.coverage_days === null
                            ? 'Sin datos'
                            : `${formatKind(consumption.coverage_days, 'units')} días`
                    }
                    note={
                        !tracksInventory
                            ? 'No controla inventario: no hay existencia que medir.'
                            : consumption.coverage_days === null
                              ? 'Sin consumo reciente o con menos de 14 días de historial.'
                              : 'Existencia de hoy al ritmo de los últimos 90 días.'
                    }
                />
                <Card>
                    <CardContent className="space-y-2">
                        <p className="text-sm text-muted-foreground">
                            Último consumo
                        </p>
                        <p className="text-2xl font-semibold tabular-nums">
                            {last ? quantity(last.quantity) : 'Sin consumo'}
                        </p>
                        {last && (
                            <p className="text-xs text-muted-foreground">
                                {formatSafeDate(last.date, 'short')}
                                {lastSource && <> · {lastSource}</>}
                            </p>
                        )}
                    </CardContent>
                </Card>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    Consumo (OP y termoencogido) contra lotes recibidos. Los
                    ajustes y correcciones manuales no cuentan.
                </p>
                <ToggleGroup
                    type="single"
                    variant="outline"
                    size="sm"
                    value={granularity}
                    onValueChange={(value) =>
                        value &&
                        setGranularity(
                            value as Exclude<PeriodGranularity, 'days'>,
                        )
                    }
                    aria-label="Periodo del gráfico de consumo"
                >
                    {(['weeks', 'months'] as const).map((option) => (
                        <ToggleGroupItem key={option} value={option}>
                            {GRANULARITY_LABELS[option]}
                        </ToggleGroupItem>
                    ))}
                </ToggleGroup>
            </div>

            <PeriodBarChart
                config={CONSUMPTION_CONFIG}
                data={toChartPoints(consumption[granularity], granularity, [
                    'consumed',
                    'received',
                ])}
                formatValue={(value) => quantity(value)}
                yAxisWidth={88}
            />
        </div>
    );
}
