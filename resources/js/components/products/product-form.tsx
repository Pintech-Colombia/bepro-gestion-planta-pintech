import type { FormEvent } from 'react';

import { DecimalInput } from '@/components/decimal-input';
import { FormActions } from '@/components/form-actions';
import { FormCheckbox, FormField } from '@/components/form-field';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { PRODUCT_DECIMAL_LIMITS } from '@/lib/product-form';
import type { ProductUnit } from '@/lib/product-unit';
import { formatKgPerUnit, kgPerUnitLabel, unitNoun } from '@/lib/product-unit';
import { QUOTATION_ITEM_DESCRIPTION_MAX_LENGTH } from '@/lib/quotation-item';

type Option = { id: number; name: string; symbol?: string };

export type ProductFormData = {
    name: string;
    description: string;
    category_id: string;
    unit_of_measure_id: string;
    cif_percentage: string;
    price_threshold: string;
    reference_kg_per_product_unit: string;
    quality_viscosity_lower: string;
    quality_viscosity_upper: string;
    quality_fineness_lower: string;
    quality_fineness_upper: string;
    quality_solids_lower: string;
    quality_solids_upper: string;
    is_active: boolean;
    is_for_sale: boolean;
};

type QualityField = keyof typeof PRODUCT_DECIMAL_LIMITS & `quality_${string}`;

type Props = {
    data: ProductFormData;
    setData: <K extends keyof ProductFormData>(
        key: K,
        value: ProductFormData[K],
    ) => void;
    errors: Partial<Record<keyof ProductFormData, string>>;
    processing: boolean;
    categories: Option[];
    units: (ProductUnit & { id: number })[];
    /** Con fórmulas, OP o presentaciones con historial: la unidad ya no cambia. */
    unitLocked?: boolean;
    onSubmit: (event: FormEvent<HTMLFormElement>) => void;
    submitLabel: string;
    cancelHref: string;
    /** CIF y umbral: solo con permiso de precios (y, al editar, de ver costos). */
    showPrices: boolean;
    /** Costo y precio guardados, de solo lectura (vacíos al crear). */
    currentCost?: string;
    currentPrice?: string;
    /** De dónde sale el costo: al crear, aún no hay fórmula. */
    costHelp: string;
    /** «Producto activo»: al editar, con permiso de desactivar. */
    showActive?: boolean;
};

/** Crear y editar un producto (DESIGN.md §8): los mismos campos, con `<FormField>` y `<FormActions>`. */
export function ProductForm({
    data,
    setData,
    errors,
    processing,
    categories,
    units,
    unitLocked = false,
    onSubmit,
    submitLabel,
    cancelHref,
    showPrices,
    currentCost = '',
    currentPrice = '',
    costHelp,
    showActive = false,
}: Props) {
    const selectedUnit = units.find(
        (unit) => String(unit.id) === data.unit_of_measure_id,
    );
    // En una unidad de peso los kilos por unidad salen de la unidad (1 en kg): no hay peso de referencia que digitar.
    const fixedKgPerUnit = selectedUnit?.kg_per_unit ?? null;

    /** Un rango de calidad: mínimo y máximo, agrupados bajo su medida. */
    const qualityRange = (
        legend: string,
        lower: QualityField,
        upper: QualityField,
        placeholders: [string, string] = ['', ''],
    ) => (
        <fieldset className="min-w-0">
            <legend className="mb-3 text-sm font-medium">{legend}</legend>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                {(
                    [
                        [lower, 'Mínimo', placeholders[0]],
                        [upper, 'Máximo', placeholders[1]],
                    ] as const
                ).map(([field, label, placeholder]) => (
                    <FormField
                        key={field}
                        id={field}
                        label={label}
                        error={errors[field]}
                    >
                        <DecimalInput
                            {...PRODUCT_DECIMAL_LIMITS[field]}
                            value={data[field]}
                            onValueChange={(value) => setData(field, value)}
                            placeholder={placeholder || undefined}
                        />
                    </FormField>
                ))}
            </div>
        </fieldset>
    );

    return (
        <form noValidate onSubmit={onSubmit} className="space-y-6">
            <Card>
                <CardHeader>
                    <CardTitle>Identificación</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <FormField
                            id="name"
                            label="Nombre"
                            required
                            error={errors.name}
                            className="md:col-span-2"
                        >
                            <Input
                                value={data.name}
                                onChange={(e) =>
                                    setData('name', e.target.value)
                                }
                                maxLength={150}
                                className="uppercase placeholder:normal-case"
                                placeholder="Nombre descriptivo del producto"
                            />
                        </FormField>

                        <FormField
                            id="category_id"
                            label="Categoría"
                            required
                            error={errors.category_id}
                        >
                            {(control) => (
                                <Select
                                    value={data.category_id}
                                    onValueChange={(v) =>
                                        setData('category_id', v)
                                    }
                                >
                                    <SelectTrigger {...control}>
                                        <SelectValue placeholder="Selecciona categoría" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {categories.map((c) => (
                                            <SelectItem
                                                key={c.id}
                                                value={String(c.id)}
                                            >
                                                {c.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </FormField>

                        <FormField
                            id="unit_of_measure_id"
                            label="Unidad de medida"
                            required
                            help={
                                unitLocked
                                    ? 'No se puede cambiar: el producto ya tiene fórmulas, órdenes de producción o presentaciones con historial, y todo eso está en esta unidad.'
                                    : 'La fórmula, la OP, el contenido de las presentaciones y los saldos van en esta unidad.'
                            }
                            error={errors.unit_of_measure_id}
                        >
                            {(control) => (
                                <Select
                                    value={data.unit_of_measure_id}
                                    disabled={unitLocked}
                                    onValueChange={(v) =>
                                        setData('unit_of_measure_id', v)
                                    }
                                >
                                    <SelectTrigger {...control}>
                                        <SelectValue placeholder="Selecciona unidad" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {units.map((u) => (
                                            <SelectItem
                                                key={u.id}
                                                value={String(u.id)}
                                            >
                                                {u.name} ({u.symbol})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </FormField>

                        <FormField
                            id="description"
                            label="Descripción"
                            help="Puede mostrarse en la ficha pública del QR."
                            error={errors.description}
                            className="md:col-span-2"
                        >
                            <Textarea
                                rows={4}
                                maxLength={
                                    QUOTATION_ITEM_DESCRIPTION_MAX_LENGTH
                                }
                                value={data.description}
                                onChange={(e) =>
                                    setData('description', e.target.value)
                                }
                                placeholder="Resumen del producto, usos recomendados, notas para comercial o calidad…"
                                className="min-h-[100px] resize-y"
                            />
                        </FormField>

                        {fixedKgPerUnit !== null && selectedUnit ? (
                            // Un dato, no un campo: en una unidad de peso no hay nada que digitar.
                            <div className="space-y-1 md:col-span-2">
                                <p className="text-sm font-medium">
                                    Peso por unidad
                                </p>
                                <p className="text-sm">
                                    {`${formatKgPerUnit(fixedKgPerUnit)} por ${unitNoun(selectedUnit)}`}{' '}
                                    <span className="text-muted-foreground">
                                        · fijo por la unidad
                                    </span>
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    No se digita: la OP y la lista de precios lo
                                    toman de la unidad.
                                </p>
                            </div>
                        ) : (
                            <FormField
                                id="reference_kg_per_product_unit"
                                label={kgPerUnitLabel(
                                    selectedUnit,
                                    'de referencia',
                                )}
                                help="Para la lista de precios cuando este producto va dentro de la fórmula de otro. Si está vacío, se usa el peso del último lote. La OP siempre pide el peso real."
                                error={errors.reference_kg_per_product_unit}
                                className="md:col-span-2"
                            >
                                <DecimalInput
                                    {...PRODUCT_DECIMAL_LIMITS.reference_kg_per_product_unit}
                                    value={data.reference_kg_per_product_unit}
                                    placeholder="Ej: 1,35"
                                    onValueChange={(value) =>
                                        setData(
                                            'reference_kg_per_product_unit',
                                            value,
                                        )
                                    }
                                />
                            </FormField>
                        )}
                    </div>

                    <FormCheckbox
                        id="is_for_sale"
                        label="Se vende"
                        help="Sin marcar, no sale en la lista de precios ni se puede cotizar, pedir o sacar por venta. Sigue en fórmulas, órdenes de producción, inventario y costos."
                        error={errors.is_for_sale}
                        checked={data.is_for_sale}
                        onCheckedChange={(checked) =>
                            setData('is_for_sale', checked === true)
                        }
                    />

                    {showActive && (
                        <FormCheckbox
                            id="is_active"
                            label="Producto activo"
                            error={errors.is_active}
                            checked={data.is_active}
                            onCheckedChange={(checked) =>
                                setData('is_active', checked === true)
                            }
                        />
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Rangos para certificado de calidad</CardTitle>
                    <CardDescription>
                        Límites de referencia comparados con viscosidad (KU),
                        molienda (HG) y sólidos (%) al cerrar la orden. Dejar
                        vacío si no aplica.
                    </CardDescription>
                </CardHeader>
                <CardContent className="space-y-6">
                    {qualityRange(
                        'Viscosidad (KU)',
                        'quality_viscosity_lower',
                        'quality_viscosity_upper',
                        ['Ej: 90', 'Ej: 110'],
                    )}
                    {qualityRange(
                        'Molienda (HG)',
                        'quality_fineness_lower',
                        'quality_fineness_upper',
                        ['Ej: 6', 'Ej: 8'],
                    )}
                    {qualityRange(
                        'Sólidos (%)',
                        'quality_solids_lower',
                        'quality_solids_upper',
                        ['Ej: 45', 'Ej: 55'],
                    )}
                </CardContent>
            </Card>

            {showPrices && (
                <Card>
                    <CardHeader>
                        <CardTitle>Precios y costos</CardTitle>
                        <CardDescription>
                            Define CIF y umbral para cálculo automático de
                            precios.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <FormField
                            id="current_cost"
                            label="Costo actual"
                            help={costHelp}
                        >
                            <Input
                                value={currentCost}
                                readOnly
                                className="cursor-not-allowed bg-muted/50"
                                placeholder="0"
                            />
                        </FormField>

                        <FormField
                            id="current_price"
                            label="Precio interno"
                            help="Se calcula automáticamente: costo actual × (1 + CIF %)."
                        >
                            <Input
                                value={currentPrice}
                                readOnly
                                className="cursor-not-allowed bg-muted/50"
                                placeholder="0"
                            />
                        </FormField>

                        <FormField
                            id="cif_percentage"
                            label="CIF (%)"
                            required
                            help="Recargo por costos indirectos de fabricación. Precio interno = costo × (1 + CIF %)."
                            error={errors.cif_percentage}
                        >
                            <DecimalInput
                                {...PRODUCT_DECIMAL_LIMITS.cif_percentage}
                                value={data.cif_percentage}
                                onValueChange={(value) =>
                                    setData('cif_percentage', value)
                                }
                                placeholder="Ej: 20"
                            />
                        </FormField>

                        <FormField
                            id="price_threshold"
                            label="Umbral mínimo de precio (%)"
                            required
                            help="El precio interno solo cambia si el nuevo difiere al menos este %. Con 0, sigue cada cambio de costo."
                            error={errors.price_threshold}
                        >
                            <DecimalInput
                                {...PRODUCT_DECIMAL_LIMITS.price_threshold}
                                value={data.price_threshold}
                                onValueChange={(value) =>
                                    setData('price_threshold', value)
                                }
                                placeholder="Ej: 3"
                            />
                        </FormField>
                    </CardContent>
                </Card>
            )}

            <FormActions
                submitLabel={submitLabel}
                processing={processing}
                cancelHref={cancelHref}
            />
        </form>
    );
}
