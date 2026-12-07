import { FormField } from '@/components/form-field';
import { Textarea } from '@/components/ui/textarea';
import { formatKind, formatPercent } from '@/lib/formatters';
import type {
    OverconsumptionExplainedBy,
    ProductionOrderFormData,
    ProductionOrderSetData,
} from '@/types/production-orders';

/** Tope del motivo, el mismo del servidor (`ProductionOrderConsumptionCheck::REASON_MAX_LENGTH`). */
const REASON_MAX_LENGTH = 500;

/** Por qué un exceso no pide motivo: ya lo explica lo registrado. */
const EXPLAINED_BY: Record<OverconsumptionExplainedBy, string> = {
    line_adjustments:
        'El exceso viene de ajustes de línea, que ya tienen su motivo.',
    spillage: 'El exceso lo cubre el derrame registrado.',
    spillage_and_line_adjustments:
        'El exceso lo cubren el derrame registrado y los ajustes de línea, que ya tienen su motivo.',
};

/**
 * El tooltip del badge de exceso: contra lo planeado o, con el lote escalado, contra lo esperado para el lote (el % del
 * badge se mide contra eso). `scope`: «todos sus pasos y ajustes» o «todas sus líneas».
 */
export function excessTitle(
    row: { batch_scale_percentage: string | null },
    scope: string,
): string {
    return row.batch_scale_percentage === null
        ? `Se pasó de lo planeado (${scope})`
        : `Se pasó de lo esperado para el lote al ${formatPercent(row.batch_scale_percentage, 1)} (${scope})`;
}

/** El exceso como lo dice el servidor, con un decimal: «+43,9%». */
export function excessLabel(row: { excess_percentage: string }): string {
    return `+${formatPercent(row.excess_percentage, 1)}`;
}

/** Una materia prima o un producto que se pasó de lo planeado, con lo que muestra el bloque de motivos. */
export type OverconsumptionReasonRow = {
    id: number;
    label: string | null;
    unit: string | null;
    planned: string;
    /** Lo planeado × el factor del lote escalado; igual a lo planeado si no se escaló. */
    expected: string;
    /** El lote escalado, «125.00»; null si no se escaló. */
    batch_scale_percentage: string | null;
    consumed: string;
    excess_percentage: string;
    tolerance_percentage: string;
    /** false: el exceso lo cubren ajustes de línea o el derrame registrado (`explained_by`). */
    needs_reason: boolean;
    /** Las cifras con que se pidió el motivo (con el derrame, sin los ajustes de línea): las mismas del 422. */
    reason_consumed: string;
    reason_expected: string;
    reason_batch_scale_percentage: string | null;
    reason_excess_percentage: string;
    spillage_in_scale: boolean;
    explained_by?: OverconsumptionExplainedBy | null;
    reason: string | null;
    extra_cost?: string | null;
};

/** El campo del formulario y de los errores: los motivos de materia prima y los de producto van por separado. */
type ReasonField =
    'overconsumption_reasons' | 'product_overconsumption_reasons';

type OverconsumptionReasonsProps = {
    field: ReasonField;
    title: string;
    description: string;
    /** Los que se pasan, con lo guardado (en revisión y completada). */
    rows: OverconsumptionReasonRow[];
    /** Los ids con motivo guardado: si la orden volvió de revisión, se pueden editar. */
    storedIds: number[];
    /** El nombre de cada uno por id, en el orden en que aparecen en la orden. */
    labels: ReadonlyMap<number, string>;
    /** Lo que dice el campo de alguien que no está en `labels` («MP #12», «PT #3»). */
    fallbackLabel: (id: number) => string;
    data: ProductionOrderFormData;
    setData: ProductionOrderSetData;
    errors: Record<string, string | undefined>;
    isReadOnly: boolean;
    showCosts?: boolean;
};

/**
 * El motivo de cada materia prima, o de cada producto terminado de la fórmula, que se pasó de lo planeado más allá de la
 * tolerancia. La cuenta es del servidor: el campo sale cuando el servidor lo pide (422 en `<campo>.<id>`), cuando lo
 * marcó al entregar la orden, cuando ya tiene un motivo guardado o cuando ya se escribió algo en el formulario. Con la
 * orden cerrada, solo se lee.
 */
export function OverconsumptionReasons({
    field,
    title,
    description,
    rows,
    storedIds,
    labels,
    fallbackLabel,
    data,
    setData,
    errors,
    isReadOnly,
    showCosts = true,
}: OverconsumptionReasonsProps) {
    const prefix = `${field}.`;
    const typed = data[field];
    const byId = new Map(rows.map((row) => [row.id, row]));
    const errorIds = Object.keys(errors)
        .filter((key) => key.startsWith(prefix) && errors[key])
        .map((key) => Number(key.slice(prefix.length)));
    // Obligatorio solo lo que el servidor pide: lo marcado al entregar la orden o el 422 de este envío.
    const requiredIds = new Set<number>([
        ...rows.filter((row) => row.needs_reason).map((row) => row.id),
        ...errorIds,
    ]);
    // Visible también lo guardado y lo ya escrito en el formulario: si el siguiente envío falla por otra causa (stock,
    // otro campo), el 422 del motivo se va pero el texto sigue y se tiene que poder ver y corregir.
    const askedIds = new Set<number>([
        ...requiredIds,
        ...storedIds,
        ...Object.keys(typed).map(Number),
    ]);
    // En el orden de la orden; un id que no está en ella va al final.
    const order = [...labels.keys()];
    const position = (id: number) => {
        const index = order.indexOf(id);

        return index === -1 ? order.length : index;
    };
    const fieldIds = [...askedIds].sort((a, b) => position(a) - position(b));
    // Las que se pasan solo por ajustes de línea: se informan, sin campo.
    const adjustmentOnly = rows.filter(
        (row) => !row.needs_reason && !askedIds.has(row.id),
    );
    const labelOf = (id: number) =>
        byId.get(id)?.label ?? labels.get(id) ?? fallbackLabel(id);

    if (
        isReadOnly
            ? rows.length === 0
            : fieldIds.length === 0 && adjustmentOnly.length === 0
    ) {
        return null;
    }

    // Las cifras como las dice el servidor. Lo que pide motivo, con las que lo pidieron (el 422: con el derrame y sin
    // los ajustes de línea); lo que se pasa sin pedirlo, con las de la alerta.
    const figures = (row: OverconsumptionReasonRow) =>
        row.needs_reason
            ? {
                  consumed: row.reason_consumed,
                  expected: row.reason_expected,
                  scale: row.reason_batch_scale_percentage,
                  excess: row.reason_excess_percentage,
                  withSpillage: row.spillage_in_scale,
              }
            : {
                  consumed: row.consumed,
                  expected: row.expected,
                  scale: row.batch_scale_percentage,
                  excess: row.excess_percentage,
                  withSpillage: false,
              };

    // Contra qué se midió: lo planeado o, con el lote escalado, lo esperado para el lote.
    const summary = (row: OverconsumptionReasonRow) => {
        const { consumed, expected, scale, excess, withSpillage } =
            figures(row);
        const base =
            scale === null
                ? `${formatKind(row.planned, 'quantity')} planeados`
                : `${formatKind(expected, 'quantity')} esperados con el lote al ${formatPercent(scale, 1)}${withSpillage ? ' (derrame incluido)' : ''}, ${formatKind(row.planned, 'quantity')} planeados`;

        return `${formatKind(consumed, 'quantity')}${row.unit ? ` ${row.unit}` : ''} de ${base} (${excessLabel({ excess_percentage: excess })}, tolerancia ${formatPercent(row.tolerance_percentage)})`;
    };

    const explainedBy = (row: OverconsumptionReasonRow) =>
        EXPLAINED_BY[row.explained_by ?? 'line_adjustments'];

    // El costo es el de la alerta: sin el derrame, porque lo derramado se gastó. Si las cifras de arriba lo incluyeron
    // (el motivo se pidió con él), se dice, para que el costo no parezca de otro exceso.
    const extraCost = (row: OverconsumptionReasonRow) =>
        showCosts && row.extra_cost != null
            ? ` · Costo del exceso${row.needs_reason && row.spillage_in_scale ? ' (lo derramado cuenta como gasto)' : ''}: ${formatKind(row.extra_cost, 'cost')}`
            : '';

    return (
        <div className="space-y-3 rounded-md border p-4">
            <div>
                <p className="text-sm font-medium">{title}</p>
                <p className="text-xs text-muted-foreground">{description}</p>
            </div>

            {isReadOnly ? (
                <ul className="space-y-3">
                    {rows.map((row) => (
                        <li key={row.id} className="text-sm">
                            <p className="font-medium">{labelOf(row.id)}</p>
                            <p className="text-muted-foreground">
                                {summary(row)}
                                {extraCost(row)}
                            </p>
                            <p className="mt-1 break-words">
                                {row.reason ??
                                    (row.needs_reason
                                        ? 'Sin motivo registrado.'
                                        : explainedBy(row))}
                            </p>
                        </li>
                    ))}
                </ul>
            ) : (
                <div className="grid gap-4">
                    {fieldIds.map((id) => {
                        const row = byId.get(id);
                        const key = `${prefix}${id}`;

                        return (
                            <FormField
                                key={id}
                                id={key}
                                label={`Motivo · ${labelOf(id)}`}
                                help={
                                    row
                                        ? `${summary(row)}${extraCost(row)}`
                                        : undefined
                                }
                                error={errors[key]}
                                required={requiredIds.has(id)}
                            >
                                <Textarea
                                    maxLength={REASON_MAX_LENGTH}
                                    rows={2}
                                    placeholder="¿Por qué se usó más de lo planeado?"
                                    value={typed[id] ?? ''}
                                    onChange={(event) =>
                                        setData(field, {
                                            ...typed,
                                            [id]: event.target.value,
                                        })
                                    }
                                />
                            </FormField>
                        );
                    })}
                    {adjustmentOnly.map((row) => (
                        <p
                            key={row.id}
                            className="text-sm text-muted-foreground"
                        >
                            {labelOf(row.id)}: {summary(row)}.{' '}
                            {explainedBy(row)}
                        </p>
                    ))}
                </div>
            )}
        </div>
    );
}
