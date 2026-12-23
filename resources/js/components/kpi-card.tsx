import { ArrowDownRight, ArrowRight, ArrowUpRight } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

import type { Kpi } from '@/components/dashboard/types';
import { Card, CardContent } from '@/components/ui/card';
import { formatKind } from '@/lib/formatters';
import { cn } from '@/lib/utils';

type Props = {
    icon: LucideIcon;
    label: string;
    /** La cifra ya formateada. */
    value: string;
    /**
     * La cifra del mes con la del anterior y el cambio, calculados en el servidor. Sin la prop, la cifra no se compara
     * (el valor del inventario es a hoy).
     */
    comparison?: Kpi;
    /** De qué sale la cifra («3 de 4 completadas»). Con `comparison`, va encima del cambio. */
    note?: string;
    /** `percent`: el cambio es un % del mes anterior. `points`: la cifra ya es un %, el cambio va en puntos. */
    changeUnit?: 'percent' | 'points';
    /** Si subir es bueno (kilos, ventas) o malo (sobreconsumo, precio): decide el tono del cambio. */
    higherIsBetter?: boolean;
    /** Contra qué se compara: «vs el mes anterior» (dashboard), «vs el lote anterior» (precio de una MP). */
    comparisonLabel?: string;
    /** Texto cuando no hay con qué comparar; por defecto, los del mes (dashboard). */
    noComparisonText?: string;
};

/**
 * Una cifra con su cambio contra el periodo anterior (el mes en el dashboard, el lote anterior en la ficha de MP) (DESIGN.md §5: cifra KPI). El tono del cambio no va solo
 * en el color: lleva flecha y signo.
 */
export function KpiCard({
    icon: Icon,
    label,
    value,
    comparison,
    note,
    changeUnit = 'percent',
    higherIsBetter = true,
    comparisonLabel = 'vs el mes anterior',
    noComparisonText,
}: Props) {
    const change = comparison?.change ?? null;
    const numericChange = change === null ? 0 : Number(change);
    const direction =
        change === null || numericChange === 0
            ? 'flat'
            : numericChange > 0
              ? 'up'
              : 'down';
    const isGood =
        direction === 'flat' ? null : (direction === 'up') === higherIsBetter;
    const ChangeIcon =
        direction === 'up'
            ? ArrowUpRight
            : direction === 'down'
              ? ArrowDownRight
              : ArrowRight;
    // Sin cambio, se dice por qué: no es lo mismo que falte este mes, el anterior o que el anterior haya sido 0.
    const changeText =
        change === null
            ? noComparisonText !== undefined
                ? noComparisonText
                : comparison?.value === null
                  ? 'Sin datos este mes'
                  : comparison?.previous === null
                    ? 'Sin datos del mes anterior'
                    : 'El mes anterior fue 0: sin % de cambio'
            : `${numericChange > 0 ? '+' : ''}${
                  changeUnit === 'points'
                      ? `${formatKind(change, 'quantity')} pts`
                      : formatKind(change, 'percent')
              } ${comparisonLabel}`;

    return (
        <Card>
            <CardContent className="space-y-2">
                <div className="flex items-center justify-between gap-2">
                    <p className="text-sm text-muted-foreground">{label}</p>
                    <Icon
                        className="size-5 text-muted-foreground"
                        aria-hidden
                    />
                </div>
                <p className="text-2xl font-semibold tabular-nums">{value}</p>
                {note !== undefined && (
                    <p className="text-xs text-muted-foreground">{note}</p>
                )}
                {comparison !== undefined && (
                    <p
                        className={cn(
                            'flex items-center gap-1 text-xs',
                            isGood === null && 'text-muted-foreground',
                            isGood === true && 'text-success-text',
                            isGood === false && 'text-destructive-text',
                        )}
                    >
                        <ChangeIcon className="size-3.5" aria-hidden />
                        {changeText}
                    </p>
                )}
            </CardContent>
        </Card>
    );
}
