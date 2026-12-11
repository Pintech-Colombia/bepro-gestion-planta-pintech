import type { ReactNode } from 'react';

import { EnumLabel } from '@/components/enum-label';
import { FormattedNumber } from '@/components/formatted-number';
import { Card, CardContent } from '@/components/ui/card';
import { formatPercent } from '@/lib/formatters';
import { parseDecimal } from '@/lib/numeric-input';
import type { ProductUnit } from '@/lib/product-unit';
import { isKilogramUnit, unitNoun, unitSuffix } from '@/lib/product-unit';
import { cn } from '@/lib/utils';
import type {
    FormNumberValue,
    ProductionOrderRemnant,
} from '@/types/production-orders';

type OpKeyFiguresProps = {
    realYield: number | null;
    yieldPercentage: number | null;
    packagedEquivalent: number | null;
    /** El saldo que dejó la orden, ya creado (completada). */
    remnant: ProductionOrderRemnant | null;
    /** Lo informado mientras no existe el saldo (en revisión). */
    remnantKg: FormNumberValue | null | undefined;
    remnantQuantity: number;
    /** Con permiso de costos; null sin permiso o sin resumen. */
    unitCostWithCif: FormNumberValue | null;
    /** La unidad del producto: el rendimiento, lo envasado y el costo van en ella. */
    unit: ProductUnit | null;
};

/** Las cifras clave de la ficha de lectura (DESIGN.md §5): lo primero que se mira de una orden cerrada. */
export function OpKeyFigures({
    realYield,
    yieldPercentage,
    packagedEquivalent,
    remnant,
    remnantKg,
    remnantQuantity,
    unitCostWithCif,
    unit,
}: OpKeyFiguresProps) {
    const reportedKg = parseDecimal(remnantKg ?? null);
    // En revisión el saldo aún no existe (se crea al aprobar): lo que hay es el sobrante que informó la planta.
    const isReportedOnly = !remnant && reportedKg !== null && reportedKg > 0;
    const showCost = unitCostWithCif !== null;
    // En kilos, el saldo ya está en la unidad del producto: «≈ 5 kg» al lado de «5 kg» sobra.
    const showEquivalent = !isKilogramUnit(unit);

    return (
        <div
            className={cn(
                'grid grid-cols-1 gap-4 sm:grid-cols-2',
                showCost ? 'xl:grid-cols-4' : 'xl:grid-cols-3',
            )}
        >
            <KeyFigure
                label="Rendimiento real"
                value={
                    <>
                        <FormattedNumber value={realYield} kind="quantity" />
                        {realYield !== null && unitSuffix(unit)}
                    </>
                }
                detail={
                    yieldPercentage !== null
                        ? `${formatPercent(yieldPercentage, 1)} de lo proyectado`
                        : null
                }
            />
            <KeyFigure
                label="Envasado"
                value={
                    <>
                        <FormattedNumber
                            value={packagedEquivalent}
                            kind="quantity"
                        />
                        {packagedEquivalent !== null && unitSuffix(unit)}
                    </>
                }
            />
            <KeyFigure
                label={isReportedOnly ? 'Sobrante informado' : 'Saldo generado'}
                value={
                    remnant ? (
                        <>
                            <FormattedNumber
                                value={remnant.original_quantity_kg}
                                kind="quantity"
                            />{' '}
                            kg
                        </>
                    ) : reportedKg !== null && reportedKg > 0 ? (
                        <>
                            <FormattedNumber
                                value={reportedKg}
                                kind="quantity"
                            />{' '}
                            kg
                        </>
                    ) : (
                        <span className="text-muted-foreground">Sin saldo</span>
                    )
                }
                detail={
                    remnant ? (
                        <>
                            {showEquivalent && (
                                <>
                                    ≈{' '}
                                    <FormattedNumber
                                        value={remnant.original_quantity}
                                        kind="quantity"
                                    />
                                    {unitSuffix(unit)} ·{' '}
                                </>
                            )}
                            <EnumLabel
                                enum="RemnantStatus"
                                value={remnant.status}
                            />{' '}
                            · Disponible:{' '}
                            <FormattedNumber
                                value={remnant.available_quantity_kg}
                                kind="quantity"
                            />{' '}
                            kg
                        </>
                    ) : isReportedOnly ? (
                        <>
                            {showEquivalent && (
                                <>
                                    ≈{' '}
                                    <FormattedNumber
                                        value={remnantQuantity}
                                        kind="quantity"
                                    />
                                    {unitSuffix(unit)} ·{' '}
                                </>
                            )}
                            El saldo se crea al aprobar
                        </>
                    ) : null
                }
            />
            {showCost && (
                <KeyFigure
                    label={`Costo por ${unitNoun(unit)} (con CIF)`}
                    value={
                        <FormattedNumber value={unitCostWithCif} kind="cost" />
                    }
                />
            )}
        </div>
    );
}

function KeyFigure({
    label,
    value,
    detail,
}: {
    label: string;
    value: ReactNode;
    detail?: ReactNode;
}) {
    return (
        <Card>
            <CardContent className="space-y-1">
                <p className="text-xs font-medium text-muted-foreground">
                    {label}
                </p>
                <p className="text-2xl font-semibold tabular-nums">{value}</p>
                {detail && (
                    <p className="text-xs text-muted-foreground">{detail}</p>
                )}
            </CardContent>
        </Card>
    );
}
