import { useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';

import { DecimalInput } from '@/components/decimal-input';
import { FormActions } from '@/components/form-actions';
import { FormError, FormField } from '@/components/form-field';
import { FormLineItem } from '@/components/form-line-item';
import { IntegerInput } from '@/components/integer-input';
import { PlantDateInput } from '@/components/plant-date-input';
import { PresentationSelect } from '@/components/presentation-select';
import { StockShortageDialog } from '@/components/production/stock-shortage-dialog';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { clearListErrors } from '@/lib/form-errors';
import { formatKind } from '@/lib/formatters';
import { PRODUCTION_ORDER_QUANTITY_LIMITS } from '@/lib/number-types';
import { parseDecimal, toDecimalPayload } from '@/lib/numeric-input';
import { unitSuffix } from '@/lib/product-unit';
import { variantPresentationLabel } from '@/lib/variant-label';
import type {
    ProductShortage,
    StockShortage,
    VariantOption,
} from '@/types/production-orders';

export type FormulaOption = {
    id: number;
    version: number;
    name: string | null;
    is_price_reference: boolean;
    /** Al editar, la fórmula de la orden puede estar inactiva: se acepta sin cambios, no para recalcular. */
    is_active?: boolean;
};
export type WarehouseOption = { id: number; name: string };
export type ProductOption = {
    id: number;
    name: string;
    /** La OP y el contenido de las presentaciones van en esta unidad. */
    unit?: { name: string; symbol: string } | null;
    formulas?: FormulaOption[];
    variants?: VariantOption[];
};

type PackagingRow = {
    product_variant_id: string;
    planned_units: string;
};

export type ProductionOrderFormValues = {
    product_id: string;
    formula_id: string;
    quantity: string;
    warehouse_id: string;
    planned_date: string;
    notes: string;
    color: string;
    packaging: PackagingRow[];
};

type Props = {
    products: ProductOption[];
    warehouses: WarehouseOption[];
    initialValues: ProductionOrderFormValues;
    /** Al editar, el producto no cambia: cambiarlo es otra orden. */
    productLocked?: boolean;
    /** Al editar: ya se imprimieron estampitas, y las de una presentación que se quite no se usan. */
    labelsPrinted?: boolean;
    /** Al editar, la fecha planificada guardada: se puede conservar aunque ya haya pasado. */
    savedPlannedDate?: string | null;
    /** Campos de más para el servidor (al editar, la versión de la orden que vio el formulario). */
    extraPayload?: Record<string, unknown>;
    submit: { method: 'post' | 'put'; url: string };
    submitLabel: string;
    cancelHref: string;
};

/**
 * El formulario de la orden de producción: crear y editar una pendiente. El servidor revisa el stock al guardar: si falta
 * algo y no se ha aceptado, no guarda nada y responde con la lista, y el diálogo reenvía con la confirmación.
 */
export function ProductionOrderForm({
    products,
    warehouses,
    initialValues,
    productLocked = false,
    labelsPrinted = false,
    savedPlannedDate = null,
    extraPayload,
    submit,
    submitLabel,
    cancelHref,
}: Props) {
    const {
        data,
        setData,
        submit: send,
        processing,
        errors,
        clearErrors,
        transform,
    } = useForm<ProductionOrderFormValues>(initialValues);

    const [shortages, setShortages] = useState<StockShortage[]>([]);
    const [productShortages, setProductShortages] = useState<ProductShortage[]>(
        [],
    );
    const [shortagesOpen, setShortagesOpen] = useState(false);

    // Cuando cambia el producto, actualizamos las fórmulas disponibles
    const selectedProduct = products.find(
        (p) => p.id === Number(data.product_id),
    );
    const availableFormulas = selectedProduct?.formulas || [];
    const availableVariants = selectedProduct?.variants || [];

    const productOptions = products.map((p) => ({
        id: String(p.id),
        label: p.name,
    }));

    const variantOptions = availableVariants.map((v) => ({
        id: String(v.id),
        label: variantPresentationLabel(v, selectedProduct?.unit?.symbol),
    }));

    // Una presentación solo una vez por orden: cada fila ofrece las que no eligieron las demás.
    const variantOptionsForRow = (index: number) => {
        const takenByOtherRows = new Set(
            data.packaging
                .filter((_, i) => i !== index)
                .map((pack) => pack.product_variant_id),
        );

        return variantOptions.filter(
            (option) => !takenByOtherRows.has(option.id),
        );
    };

    const packagingRowError = (index: number, field: keyof PackagingRow) =>
        (errors as Record<string, string>)[`packaging.${index}.${field}`];

    // Los errores de las filas van por posición (`packaging.N.campo`): al quitar o cambiar una fila dejarían de
    // corresponder a la fila bajo la que se muestran.
    const clearPackagingErrors = () =>
        clearListErrors(errors, clearErrors, 'packaging');

    const saveOrder = (confirmStockShortage: boolean) => {
        transform((formData) => ({
            ...formData,
            quantity: toDecimalPayload(formData.quantity),
            confirm_stock_shortage: confirmStockShortage,
            ...extraPayload,
        }));
        send(submit.method, submit.url, {
            onFlash: ({ stockShortages, productShortages }) => {
                if (stockShortages?.length || productShortages?.length) {
                    setShortages(stockShortages ?? []);
                    setProductShortages(productShortages ?? []);
                    setShortagesOpen(true);
                }
            },
            // Un error del servidor al confirmar se muestra bajo su campo: el diálogo no debe quedar encima.
            onFinish: () => {
                if (confirmStockShortage) {
                    setShortagesOpen(false);
                }
            },
        });
    };

    const handleSubmit = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        saveOrder(false);
    };

    const addPackaging = () => {
        setData('packaging', [
            ...data.packaging,
            { product_variant_id: '', planned_units: '' },
        ]);
    };

    const removePackaging = (index: number) => {
        clearPackagingErrors();
        setData(
            'packaging',
            data.packaging.filter((_, i) => i !== index),
        );
    };

    const updatePackaging = (
        index: number,
        field: keyof PackagingRow,
        value: string,
    ) => {
        const updated = data.packaging.map((pack, i) =>
            i === index ? { ...pack, [field]: value } : pack,
        );
        clearPackagingErrors();
        setData('packaging', updated);
    };

    const plannedQuantity = parseDecimal(data.quantity);

    // Total planificado, en la unidad del producto
    const totalPlannedQuantity = data.packaging.reduce((sum, pack) => {
        const variant = availableVariants.find(
            (v) => v.id === Number(pack.product_variant_id),
        );
        const units = parseDecimal(pack.planned_units) ?? 0;
        const value = parseDecimal(variant?.presentation_value) ?? 0;

        return sum + units * value;
    }, 0);
    // A la escala de la cantidad (4 decimales): la suma con float deja ruido (3 × 0,1 = 0,30000000000000004), y con
    // `===` se mostraba «Diferencia: 0.00» aunque el plan coincidiera.
    const plannedDifference =
        plannedQuantity === null
            ? null
            : Math.round((plannedQuantity - totalPlannedQuantity) * 10_000) /
              10_000;
    const packagingMatches = plannedDifference === 0;

    return (
        <>
            <form noValidate onSubmit={handleSubmit} className="space-y-6">
                {/* Información General */}
                <Card>
                    <CardHeader>
                        <CardTitle>Información general</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <FormField
                                id="product_id"
                                label="Producto"
                                required={!productLocked}
                                error={errors.product_id}
                                help={
                                    productLocked
                                        ? 'No se cambia: para otro producto, cancela esta orden y crea una nueva.'
                                        : undefined
                                }
                            >
                                {productLocked ? (
                                    <Input
                                        value={selectedProduct?.name ?? ''}
                                        disabled
                                        readOnly
                                    />
                                ) : (
                                    <Combobox
                                        options={productOptions}
                                        value={data.product_id}
                                        onChange={(v) => {
                                            setData({
                                                ...data,
                                                product_id: String(v),
                                                formula_id: '',
                                                packaging: [],
                                            });
                                        }}
                                        placeholder="Busca o selecciona un producto..."
                                    />
                                )}
                            </FormField>

                            <FormField
                                id="formula_id"
                                label="Fórmula"
                                required
                                error={errors.formula_id}
                            >
                                {(control) => (
                                    <Select
                                        value={data.formula_id}
                                        onValueChange={(v) =>
                                            setData('formula_id', v)
                                        }
                                        disabled={
                                            !data.product_id ||
                                            availableFormulas.length === 0
                                        }
                                    >
                                        <SelectTrigger {...control}>
                                            <SelectValue
                                                placeholder={
                                                    !data.product_id
                                                        ? 'Selecciona un producto primero'
                                                        : availableFormulas.length ===
                                                            0
                                                          ? 'No hay fórmulas activas'
                                                          : 'Selecciona fórmula'
                                                }
                                            />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {availableFormulas.map(
                                                (f: FormulaOption) => (
                                                    <SelectItem
                                                        key={f.id}
                                                        value={String(f.id)}
                                                    >
                                                        v{f.version}
                                                        {f.name &&
                                                            ` · ${f.name}`}
                                                        {f.is_price_reference &&
                                                            ' (referencia de precio)'}
                                                        {f.is_active ===
                                                            false &&
                                                            ' (inactiva)'}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                )}
                            </FormField>
                        </div>

                        <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                            <FormField
                                id="quantity"
                                label={`Cantidad a producir${selectedProduct?.unit ? ` (${selectedProduct.unit.symbol})` : ''}`}
                                required
                                error={errors.quantity}
                                help={`Total a fabricar, en la unidad del producto${selectedProduct?.unit ? ` (${selectedProduct.unit.symbol})` : ''}.`}
                            >
                                <DecimalInput
                                    {...PRODUCTION_ORDER_QUANTITY_LIMITS}
                                    value={data.quantity}
                                    onValueChange={(value) =>
                                        setData('quantity', value)
                                    }
                                    placeholder="Ej: 50"
                                />
                            </FormField>

                            <FormField
                                id="warehouse_id"
                                label="Bodega"
                                required
                                error={errors.warehouse_id}
                            >
                                {(control) => (
                                    <Select
                                        value={data.warehouse_id}
                                        onValueChange={(v) =>
                                            setData('warehouse_id', v)
                                        }
                                    >
                                        <SelectTrigger {...control}>
                                            <SelectValue placeholder="Selecciona bodega" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {warehouses.map((w) => (
                                                <SelectItem
                                                    key={w.id}
                                                    value={String(w.id)}
                                                >
                                                    {w.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                            </FormField>

                            <FormField
                                id="planned_date"
                                label="Fecha Planificada"
                                required
                                error={errors.planned_date}
                            >
                                <PlantDateInput
                                    notPast
                                    saved={savedPlannedDate}
                                    value={data.planned_date}
                                    onChange={(value) =>
                                        setData('planned_date', value)
                                    }
                                />
                            </FormField>
                        </div>

                        <FormField
                            id="color"
                            label="Color (opcional)"
                            error={errors.color}
                            help="El que pidió el cliente. Se añade al nombre del producto en la orden, el certificado y el QR."
                        >
                            <Input
                                value={data.color}
                                maxLength={100}
                                onChange={(e) =>
                                    setData('color', e.target.value)
                                }
                                placeholder="Ej.: RAL 3020"
                            />
                        </FormField>

                        <FormField
                            id="notes"
                            label="Notas / Observaciones"
                            error={errors.notes}
                        >
                            <Textarea
                                maxLength={2000}
                                value={data.notes}
                                onChange={(e) =>
                                    setData('notes', e.target.value)
                                }
                                placeholder="Instrucciones especiales para esta producción..."
                                className="min-h-[80px]"
                            />
                        </FormField>
                    </CardContent>
                </Card>

                {/* Plan de Envasado */}
                <Card>
                    <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <CardTitle>Plan de envasado</CardTitle>
                            <CardDescription>
                                Define qué presentaciones se producirán y en qué
                                cantidad. Total planificado:{' '}
                                <strong>
                                    {formatKind(
                                        totalPlannedQuantity,
                                        'quantity',
                                    )}
                                    {unitSuffix(selectedProduct?.unit)}
                                </strong>
                                {plannedDifference !== null &&
                                    totalPlannedQuantity > 0 && (
                                        <span
                                            className={
                                                packagingMatches
                                                    ? 'text-green-600'
                                                    : 'text-amber-600'
                                            }
                                        >
                                            {' '}
                                            {packagingMatches
                                                ? '✓ Coincide con la cantidad'
                                                : `⚠ Diferencia: ${formatKind(plannedDifference, 'quantity')}${unitSuffix(selectedProduct?.unit)}`}
                                        </span>
                                    )}
                            </CardDescription>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={addPackaging}
                            disabled={
                                !data.product_id ||
                                data.packaging.length >=
                                    availableVariants.length
                            }
                            className="self-start sm:self-auto"
                        >
                            <Plus className="mr-1 h-4 w-4" />
                            Agregar Presentación
                        </Button>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {data.packaging.length === 0 ? (
                            <div className="rounded border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                                {!data.product_id
                                    ? 'Selecciona un producto para ver las presentaciones disponibles'
                                    : availableVariants.length === 0
                                      ? 'Este producto no tiene variantes definidas'
                                      : "Haz clic en 'Agregar Presentación' para definir el plan de envasado"}
                            </div>
                        ) : (
                            <div className="space-y-3">
                                {data.packaging.map((pack, index) => (
                                    <FormLineItem
                                        key={index}
                                        index={index}
                                        labelsOnFirstRowOnly
                                        // El plan de envasado es opcional: toda fila se puede quitar, también la última.
                                        onRemove={() => removePackaging(index)}
                                        className="md:grid-cols-12"
                                    >
                                        <FormField
                                            id={`packaging.${index}.product_variant_id`}
                                            label="Presentación"
                                            required
                                            error={packagingRowError(
                                                index,
                                                'product_variant_id',
                                            )}
                                            className="md:col-span-8"
                                        >
                                            {(control) => (
                                                <PresentationSelect
                                                    control={control}
                                                    options={variantOptionsForRow(
                                                        index,
                                                    )}
                                                    value={
                                                        pack.product_variant_id
                                                    }
                                                    onChange={(value) =>
                                                        updatePackaging(
                                                            index,
                                                            'product_variant_id',
                                                            value,
                                                        )
                                                    }
                                                    disabled={!data.product_id}
                                                />
                                            )}
                                        </FormField>

                                        <FormField
                                            id={`packaging.${index}.planned_units`}
                                            label="Unidades a Producir"
                                            required
                                            error={packagingRowError(
                                                index,
                                                'planned_units',
                                            )}
                                            className="md:col-span-4"
                                        >
                                            <IntegerInput
                                                value={pack.planned_units}
                                                onValueChange={(value) =>
                                                    updatePackaging(
                                                        index,
                                                        'planned_units',
                                                        value,
                                                    )
                                                }
                                                placeholder="Ej: 10"
                                            />
                                        </FormField>
                                    </FormLineItem>
                                ))}
                            </div>
                        )}

                        {labelsPrinted && (
                            <p className="text-xs text-muted-foreground">
                                Ya se imprimieron estampitas de esta orden:
                                siguen sirviendo, salvo las de una presentación
                                que quites.
                            </p>
                        )}

                        <FormError
                            id="packaging"
                            message={
                                (errors as Record<string, string>).packaging
                            }
                        />
                    </CardContent>
                </Card>

                <FormActions
                    submitLabel={submitLabel}
                    processing={processing}
                    cancelHref={cancelHref}
                />
            </form>

            <StockShortageDialog
                open={shortagesOpen}
                shortages={shortages}
                productShortages={productShortages}
                processing={processing}
                onCancel={() => setShortagesOpen(false)}
                onConfirm={() => saveOrder(true)}
            />
        </>
    );
}
