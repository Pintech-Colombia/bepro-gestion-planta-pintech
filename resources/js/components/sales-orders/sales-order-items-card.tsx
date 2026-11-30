import { EmptyState } from '@/components/empty-state';
import { FormError, FormField } from '@/components/form-field';
import { FormLineItem } from '@/components/form-line-item';
import { IntegerInput } from '@/components/integer-input';
import { PresentationSelect } from '@/components/presentation-select';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { clearListErrors } from '@/lib/form-errors';
import { UNITS_MAX_DIGITS } from '@/lib/number-types';
import { newRowKey } from '@/lib/row-key';

export type SalesOrderVariantOption = {
    id: number;
    presentation_label: string;
    presentation_value: number | null;
};

export type SalesOrderProductOption = {
    id: number;
    name: string;
    variants: SalesOrderVariantOption[];
};

export type SalesOrderItemRow = {
    row_key: string;
    product_id: string;
    product_variant_id: string;
    quantity: string;
    color: string;
};

/** Una línea vacía; con `values`, la de una línea que el pedido ya tiene. */
export function newSalesOrderItemRow(
    values: Partial<Omit<SalesOrderItemRow, 'row_key'>> = {},
): SalesOrderItemRow {
    return {
        row_key: newRowKey(),
        product_id: '',
        product_variant_id: '',
        quantity: '',
        color: '',
        ...values,
    };
}

/**
 * Las líneas como las recibe el servidor: `row_key` solo sirve como `key` de React y no se envía. Las cantidades son
 * unidades enteras (`<IntegerInput>`): van como se escribieron.
 */
export function toSalesOrderItemsPayload(items: SalesOrderItemRow[]) {
    return items.map((item) => ({
        product_id: item.product_id,
        product_variant_id: item.product_variant_id,
        quantity: item.quantity,
        color: item.color,
    }));
}

type Props = {
    products: SalesOrderProductOption[];
    items: SalesOrderItemRow[];
    errors: Partial<Record<string, string | undefined>>;
    onItemsChange: (items: SalesOrderItemRow[]) => void;
    // `never[]`: acepta el `clearErrors` de cualquier `useForm`, como `clearListErrors`.
    clearErrors: (...fields: never[]) => void;
};

/**
 * El bloque «Productos» del pedido: agregar, cambiar y quitar líneas. Lo usan crear el pedido y editar sus líneas.
 */
export function SalesOrderItemsCard({
    products,
    items,
    errors,
    onItemsChange,
    clearErrors,
}: Props) {
    const productOptions = products.map((p) => ({
        id: String(p.id),
        label: p.name,
    }));

    const addItem = () => {
        onItemsChange([...items, newSalesOrderItemRow()]);
    };

    const removeItem = (index: number) => {
        clearListErrors(errors, clearErrors, 'items');
        onItemsChange(items.filter((_, i) => i !== index));
    };

    const updateItem = <K extends keyof SalesOrderItemRow>(
        index: number,
        field: K,
        value: SalesOrderItemRow[K],
    ) => {
        onItemsChange(
            items.map((item, i) => {
                if (i !== index) {
                    return item;
                }

                const next = { ...item, [field]: value };

                // Al cambiar el producto, la presentación se vacía.
                if (field === 'product_id') {
                    next.product_variant_id = '';
                }

                return next;
            }),
        );

        clearErrors(
            ...((field === 'product_id'
                ? [
                      `items.${index}.product_id`,
                      `items.${index}.product_variant_id`,
                  ]
                : [`items.${index}.${String(field)}`]) as never[]),
        );
    };

    return (
        <Card>
            <CardHeader className="flex-row items-center justify-between gap-3">
                <CardTitle>Productos</CardTitle>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={addItem}
                >
                    Agregar producto
                </Button>
            </CardHeader>
            <CardContent className="space-y-4">
                <FormError id="items" message={errors.items} />

                {items.length === 0 ? (
                    <EmptyState>
                        Agrega al menos un producto al pedido.
                    </EmptyState>
                ) : (
                    <div className="space-y-3">
                        {items.map((item, index) => {
                            const selectedProduct = products.find(
                                (p) => p.id === Number(item.product_id),
                            );
                            const variantOptions = selectedProduct
                                ? selectedProduct.variants.map((v) => ({
                                      id: String(v.id),
                                      label: v.presentation_label,
                                  }))
                                : [];

                            return (
                                <FormLineItem
                                    key={item.row_key}
                                    index={index}
                                    onRemove={() => removeItem(index)}
                                    className="md:grid-cols-12"
                                >
                                    <FormField
                                        id={`items.${index}.product_id`}
                                        label="Producto"
                                        required
                                        error={
                                            errors[`items.${index}.product_id`]
                                        }
                                        className="md:col-span-4"
                                    >
                                        <Combobox
                                            options={productOptions}
                                            value={item.product_id}
                                            onChange={(value) =>
                                                updateItem(
                                                    index,
                                                    'product_id',
                                                    String(value),
                                                )
                                            }
                                            placeholder="Seleccionar..."
                                        />
                                    </FormField>

                                    <FormField
                                        id={`items.${index}.product_variant_id`}
                                        label="Presentación"
                                        error={
                                            errors[
                                                `items.${index}.product_variant_id`
                                            ]
                                        }
                                        className="md:col-span-3"
                                    >
                                        {(control) => (
                                            <PresentationSelect
                                                control={control}
                                                options={variantOptions}
                                                value={item.product_variant_id}
                                                onChange={(value) =>
                                                    updateItem(
                                                        index,
                                                        'product_variant_id',
                                                        value,
                                                    )
                                                }
                                                disabled={!selectedProduct}
                                            />
                                        )}
                                    </FormField>

                                    <FormField
                                        id={`items.${index}.quantity`}
                                        label="Cantidad"
                                        required
                                        error={
                                            errors[`items.${index}.quantity`]
                                        }
                                        className="md:col-span-2"
                                    >
                                        <IntegerInput
                                            maxDigits={UNITS_MAX_DIGITS}
                                            value={item.quantity}
                                            onValueChange={(value) =>
                                                updateItem(
                                                    index,
                                                    'quantity',
                                                    value,
                                                )
                                            }
                                        />
                                    </FormField>

                                    <FormField
                                        id={`items.${index}.color`}
                                        label="Color"
                                        error={errors[`items.${index}.color`]}
                                        className="md:col-span-3"
                                    >
                                        <Input
                                            value={item.color}
                                            maxLength={100}
                                            placeholder="Ej.: RAL 3020"
                                            onChange={(e) =>
                                                updateItem(
                                                    index,
                                                    'color',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </FormField>
                                </FormLineItem>
                            );
                        })}
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
