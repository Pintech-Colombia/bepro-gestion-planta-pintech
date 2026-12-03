import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

import { FormActions } from '@/components/form-actions';
import { FormCheckbox, FormError, FormField } from '@/components/form-field';
import { FormLineItem } from '@/components/form-line-item';
import { FormattedNumber } from '@/components/formatted-number';
import { IntegerInput } from '@/components/integer-input';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { returnToQuery } from '@/lib/navigation';
import { UNITS_MAX_DIGITS } from '@/lib/number-types';
import { approve as salesOrdersApprove } from '@/routes/sales-orders';

/** Máximo de la nota: el mismo del servidor (`ApproveSalesOrderRequest`). */
const NOTE_MAX_LENGTH = 2000;

/** Una línea del pedido, como llega al detalle (`SalesOrders/Show`). */
export type ApproveOrderItem = {
    id: number;
    product: { name: string };
    product_variant: { presentation_label: string } | null;
    quantity: number;
    color: string | null;
};

type ApproveOrderDialogProps = {
    orderId: number;
    /** El `return_to` con que se abrió la ficha: el servidor vuelve a ella con él. */
    returnTo?: string | null;
    items: ApproveOrderItem[];
    /** La huella de esas líneas (`SalesOrder::linesVersion`): el servidor rechaza si el pedido cambió desde que se vieron. */
    linesVersion: string;
    /** Si se puede aprobar parcial (`can.approvePartially`): sin al menos 2 unidades, la casilla no aparece. */
    canApprovePartially: boolean;
};

type ApprovedLine = { id: number; approved_quantity: string };

/** «Aprobar ahora» empieza en lo pedido: se baja lo que no sale. */
const initialLines = (items: ApproveOrderItem[]): ApprovedLine[] =>
    items.map((item) => ({
        id: item.id,
        approved_quantity: String(item.quantity),
    }));

/** Lo que no se aprueba de una línea; un texto que no es entero no cuenta (el servidor lo marca). */
const leftOver = (item: ApproveOrderItem, approved: string): number =>
    /^\d+$/.test(approved) ? Math.max(item.quantity - Number(approved), 0) : 0;

/**
 * Aprueba un pedido «Por aprobar» o «Retenido»: pasa a «Pendiente». Quien la muestra decide si se puede
 * (`can.approve`); el servidor vuelve a revisar el estado con el pedido bloqueado. Parcial dice cuánto sale ahora de
 * cada producto: lo demás pasa a un pedido nuevo «Retenido», con la nota como motivo.
 */
export function ApproveOrderDialog(props: ApproveOrderDialogProps) {
    const { errors: pageErrors } = usePage().props;
    const [open, setOpen] = useState(false);
    // La huella al abrir: si cambia con el diálogo abierto, el servidor rechazó porque el pedido cambió.
    const [openedVersion, setOpenedVersion] = useState(props.linesVersion);

    return (
        <>
            <Button
                type="button"
                onClick={() => {
                    setOpenedVersion(props.linesVersion);
                    setOpen(true);
                }}
            >
                Aprobar
            </Button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    {/* Con otra huella el formulario se arma de nuevo: las filas y las cantidades siempre son de las
                        mismas líneas, las que el servidor va a comparar. */}
                    <ApproveOrderForm
                        key={props.linesVersion}
                        {...props}
                        staleError={
                            openedVersion !== props.linesVersion
                                ? pageErrors.sales_order
                                : undefined
                        }
                        onClose={() => setOpen(false)}
                    />
                </DialogContent>
            </Dialog>
        </>
    );
}

function ApproveOrderForm({
    orderId,
    returnTo,
    items,
    linesVersion,
    canApprovePartially,
    staleError,
    onClose,
}: ApproveOrderDialogProps & {
    /** El aviso de que el pedido cambió: lo recibió el formulario anterior, que se desmontó. */
    staleError?: string;
    onClose: () => void;
}) {
    const { data, setData, post, transform, processing, errors, isDirty } =
        useForm({
            is_partial: false,
            note: '',
            items: initialLines(items),
        });
    const fieldErrors = errors as Partial<Record<string, string>>;

    const setApproved = (index: number, value: string) =>
        setData(
            'items',
            data.items.map((line, i) =>
                i === index ? { ...line, approved_quantity: value } : line,
            ),
        );

    const remainderCount = items.filter((item, index) =>
        leftOver(item, data.items[index]?.approved_quantity ?? ''),
    ).length;

    const submit = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        // Sin parcial, las cantidades no viajan: se aprueba todo.
        transform((form) =>
            form.is_partial
                ? { ...form, lines_version: linesVersion }
                : {
                      is_partial: false,
                      note: form.note,
                      items: [],
                      lines_version: linesVersion,
                  },
        );
        post(salesOrdersApprove(orderId, returnToQuery(returnTo)).url, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <form
            onSubmit={submit}
            className="flex min-h-0 flex-col gap-4"
            noValidate
        >
            <DialogHeader>
                <DialogTitle>¿Aprobar el pedido #{orderId}?</DialogTitle>
                <DialogDescription>
                    {data.is_partial
                        ? 'Lo que apruebes pasa a «Pendiente» y lo ve la planta; el resto, a un pedido nuevo retenido.'
                        : 'Pasa a «Pendiente» y la planta lo ve como pedido por hacer.'}
                </DialogDescription>
            </DialogHeader>

            <DialogBody className="space-y-4">
                {canApprovePartially && (
                    <FormCheckbox
                        id="is_partial"
                        label="Aprobación parcial"
                        help="Indica cuánto sale ahora de cada producto."
                        checked={data.is_partial}
                        onCheckedChange={(checked) =>
                            setData('is_partial', checked === true)
                        }
                        error={errors.is_partial}
                    />
                )}

                {data.is_partial && (
                    <div className="space-y-3">
                        {items.map((item, index) => (
                            <FormLineItem
                                key={item.id}
                                index={index}
                                label="Producto"
                                className="md:grid-cols-12 md:items-end"
                            >
                                <div className="min-w-0 space-y-1 md:col-span-7">
                                    <p className="text-sm font-medium">
                                        {item.product.name}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {[
                                            item.product_variant
                                                ?.presentation_label ?? 'Base',
                                            item.color,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                        {' · Pedido: '}
                                        <FormattedNumber
                                            value={item.quantity}
                                            kind="units"
                                        />
                                    </p>
                                </div>
                                <FormField
                                    id={`items.${index}.approved_quantity`}
                                    label={
                                        <>
                                            Aprobar ahora
                                            <span className="sr-only">
                                                {' '}
                                                de {item.product.name}
                                            </span>
                                        </>
                                    }
                                    required
                                    error={
                                        fieldErrors[
                                            `items.${index}.approved_quantity`
                                        ] ?? fieldErrors[`items.${index}.id`]
                                    }
                                    className="md:col-span-5"
                                >
                                    <IntegerInput
                                        maxDigits={UNITS_MAX_DIGITS}
                                        placeholder="0"
                                        value={
                                            data.items[index]
                                                ?.approved_quantity ?? ''
                                        }
                                        onValueChange={(value) =>
                                            setApproved(index, value)
                                        }
                                    />
                                </FormField>
                            </FormLineItem>
                        ))}
                        <FormError id="items" message={fieldErrors.items} />
                        {remainderCount > 0 && (
                            <p className="text-sm text-muted-foreground">
                                Pasan a un pedido nuevo retenido:{' '}
                                {remainderCount === 1
                                    ? '1 producto'
                                    : `${remainderCount} productos`}
                            </p>
                        )}
                    </div>
                )}

                <FormField
                    id="note"
                    label="Nota"
                    help={
                        data.is_partial
                            ? 'Es el motivo del pedido retenido con el resto.'
                            : undefined
                    }
                    required={data.is_partial}
                    error={errors.note}
                >
                    <Textarea
                        name="note"
                        value={data.note}
                        maxLength={NOTE_MAX_LENGTH}
                        onChange={(e) => setData('note', e.target.value)}
                    />
                </FormField>
                {/* El pedido cambió de estado o de productos mientras se escribía (SalesOrderDecisionLock). */}
                <FormError
                    id="sales_order"
                    message={
                        fieldErrors.sales_order ??
                        (isDirty ? undefined : staleError)
                    }
                />
            </DialogBody>

            <DialogFooter>
                <FormActions
                    submitLabel="Aprobar pedido"
                    processing={processing}
                    onCancel={onClose}
                />
            </DialogFooter>
        </form>
    );
}
