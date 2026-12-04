import { DecimalInput } from '@/components/decimal-input';
import { FormField } from '@/components/form-field';
import { PackagingSection } from '@/components/production/packaging-section';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { formatQuantity } from '@/lib/formatters';
import { parseDecimal } from '@/lib/numeric-input';
import type { ProductUnit } from '@/lib/product-unit';
import {
    formatKgPerUnit,
    isKilogramUnit,
    kgPerUnitLabel,
    unitNoun,
    unitSuffix,
} from '@/lib/product-unit';
import { remnantQuantityForDisplay } from '@/lib/remnant-quantity';
import type {
    LabelMaterialOption,
    ProductionOrderErrors,
    ProductionOrderFormData,
    ProductionOrderPackagingCost,
    ProductionOrderPackagingFormRow,
    ProductionOrderSetData,
    VariantOption,
} from '@/types/production-orders';

type OpPackagingSectionProps = {
    orderId: number;
    data: ProductionOrderFormData;
    setData: ProductionOrderSetData;
    errors: ProductionOrderErrors;
    packagingRows: ProductionOrderPackagingFormRow[];
    /** Costo de cada presentación por id del plan, del resumen de costos. */
    packagingCosts?: ReadonlyMap<number, ProductionOrderPackagingCost>;
    labelMaterials: LabelMaterialOption[];
    availableVariants: VariantOption[];
    isReadOnly: boolean;
    showCosts: boolean;
    canPrintLabels: boolean;
    /** La unidad del producto: el sobrante se pasa a ella; en una de peso, sus kilos por unidad son fijos. */
    unit: ProductUnit | null;
};

/**
 * Sección 4 de la OP: lo envasado por presentación y, debajo, el sobrante sin envasar con el peso por unidad del
 * producto (que lo pasa a su unidad y es obligatorio al aprobar; fijo en una unidad de peso) y el derrame.
 */
export function OpPackagingSection({
    orderId,
    data,
    setData,
    errors,
    packagingRows,
    packagingCosts,
    labelMaterials,
    availableVariants,
    isReadOnly,
    showCosts,
    canPrintLabels,
    unit,
}: OpPackagingSectionProps) {
    const fixedKgPerUnit = unit?.kg_per_unit ?? null;
    const remnantKilos = parseDecimal(data.remnant_quantity_kg);
    const remnantQuantity = remnantQuantityForDisplay(
        data.remnant_quantity_kg,
        data.kg_per_product_unit,
    );
    // En kilos la equivalencia repetiría los mismos kilos: solo se ayuda a pesar.
    const remnantHelp = isKilogramUnit(unit)
        ? 'Producto sin envasar, pesado sin el envase.'
        : remnantQuantity !== null
          ? `≈ ${formatQuantity(remnantQuantity, { maxDecimals: 2, trimTrailingZeros: true })}${unitSuffix(unit)}`
          : remnantKilos !== null && remnantKilos > 0
            ? `Digita el peso por ${unitNoun(unit)} para ver el sobrante en la unidad del producto.`
            : 'Producto sin envasar, pesado sin el envase.';

    return (
        <Card>
            <CardHeader>
                <CardTitle>Envasado, sobrante y derrame</CardTitle>
                <CardDescription>
                    Unidades envasadas por presentación. Lo que sobró sin
                    envasar queda como saldo para otras órdenes.
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-6">
                <PackagingSection
                    orderId={orderId}
                    rows={packagingRows}
                    data={data}
                    setData={setData}
                    availableVariants={availableVariants}
                    labelMaterials={labelMaterials}
                    isReadOnly={isReadOnly}
                    showCosts={showCosts}
                    costs={packagingCosts}
                    canPrintLabels={canPrintLabels}
                    errors={errors}
                    unit={unit}
                />

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <FormField
                        id="remnant_quantity_kg"
                        label="Sobrante (kg)"
                        help={remnantHelp}
                        error={errors.remnant_quantity_kg}
                    >
                        <DecimalInput
                            placeholder="0"
                            value={data.remnant_quantity_kg}
                            onValueChange={(value) =>
                                setData('remnant_quantity_kg', value)
                            }
                            disabled={isReadOnly}
                        />
                    </FormField>
                    {fixedKgPerUnit !== null ? (
                        // Un dato, no un campo: en una unidad de peso no hay nada que digitar (el servidor lo fija).
                        <div className="space-y-1">
                            <p className="text-sm font-medium">
                                Peso por unidad
                            </p>
                            <p className="text-sm">
                                {`${formatKgPerUnit(fixedKgPerUnit)} por ${unitNoun(unit)}`}{' '}
                                <span className="text-muted-foreground">
                                    · fijo por la unidad
                                </span>
                            </p>
                        </div>
                    ) : (
                        <FormField
                            id="kg_per_product_unit"
                            label={kgPerUnitLabel(unit)}
                            help="Obligatorio al aprobar."
                            error={errors.kg_per_product_unit}
                            required
                        >
                            <DecimalInput
                                maxIntegerDigits={6}
                                value={data.kg_per_product_unit}
                                onValueChange={(value) =>
                                    setData('kg_per_product_unit', value)
                                }
                                disabled={isReadOnly}
                            />
                        </FormField>
                    )}
                    <FormField
                        id="spillage_quantity"
                        label="Derrame (kg)"
                        error={errors.spillage_quantity}
                    >
                        <DecimalInput
                            value={data.spillage_quantity}
                            onValueChange={(value) =>
                                setData('spillage_quantity', value)
                            }
                            disabled={isReadOnly}
                        />
                    </FormField>
                    <FormField
                        id="remnant_notes"
                        label="Nota del sobrante"
                        error={errors.remnant_notes}
                        className="sm:col-span-3"
                    >
                        <Input
                            placeholder="Ej: Tarro azul al fondo..."
                            value={data.remnant_notes}
                            onChange={(event) =>
                                setData('remnant_notes', event.target.value)
                            }
                            disabled={isReadOnly}
                        />
                    </FormField>
                </div>
            </CardContent>
        </Card>
    );
}
