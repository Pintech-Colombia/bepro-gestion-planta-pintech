import { Head, useForm, usePage } from '@inertiajs/react';

import { FormActions } from '@/components/form-actions';
import { FormError } from '@/components/form-field';
import { FormPage } from '@/components/form-page';
import { PageHeader } from '@/components/page-header';
import {
    SalesOrderItemsCard,
    newSalesOrderItemRow,
    toSalesOrderItemsPayload,
} from '@/components/sales-orders/sales-order-items-card';
import type {
    SalesOrderItemRow,
    SalesOrderProductOption,
} from '@/components/sales-orders/sales-order-items-card';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { breadcrumbHref, returnToQuery, withReturnTo } from '@/lib/navigation';
import {
    index as salesOrdersIndex,
    show as salesOrdersShow,
} from '@/routes/sales-orders';
import {
    edit as salesOrderItemsEdit,
    update as salesOrderItemsUpdate,
} from '@/routes/sales-orders/items';

type Props = {
    order: {
        id: number;
        /** La huella de las líneas (`SalesOrder::linesVersion`): el servidor rechaza si cambiaron desde que se abrió. */
        lines_version: string;
        items: {
            product_id: number;
            product_variant_id: number | null;
            quantity: number;
            color: string | null;
        }[];
    };
    products: SalesOrderProductOption[];
    /** Pendiente: al guardar cambios, el pedido vuelve a aprobación. */
    returnsToApproval: boolean;
    returnTo?: string | null;
};

export default function SalesOrdersEditItems(props: Props) {
    // Si el servidor rechazó porque el pedido cambió, la página vuelve con las líneas nuevas y otra huella: el formulario
    // se arma de nuevo con ellas, en vez de seguir con las que se estaban editando.
    return <EditItemsForm key={props.order.lines_version} {...props} />;
}

function EditItemsForm({
    order,
    products,
    returnsToApproval,
    returnTo,
}: Props) {
    // Aviso del bloqueo (`SalesOrderDecisionLock`): lo recibe la página, porque el formulario que lo provocó se desmontó.
    const { errors: pageErrors } = usePage().props;
    const {
        data,
        setData,
        put,
        processing,
        errors,
        clearErrors,
        transform,
        isDirty,
    } = useForm({
        items: order.items.map((item) =>
            newSalesOrderItemRow({
                product_id: String(item.product_id),
                product_variant_id:
                    item.product_variant_id === null
                        ? ''
                        : String(item.product_variant_id),
                quantity: String(item.quantity),
                color: item.color ?? '',
            }),
        ) as SalesOrderItemRow[],
    });

    const handleSubmit = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        transform((formData) => ({
            lines_version: order.lines_version,
            items: toSalesOrderItemsPayload(formData.items),
        }));
        put(salesOrderItemsUpdate(order.id, returnToQuery(returnTo)).url);
    };

    return (
        <>
            <Head title={`Editar productos del pedido #${order.id}`} />

            <FormPage width="wide">
                <PageHeader
                    title={`Editar productos del pedido #${order.id}`}
                />

                <form noValidate onSubmit={handleSubmit} className="space-y-6">
                    {returnsToApproval && (
                        <Alert variant="warning">
                            <AlertDescription>
                                El pedido ya está aprobado: si cambias sus
                                productos, vuelve a aprobación y la planta no lo
                                ve hasta que lo aprueben de nuevo.
                            </AlertDescription>
                        </Alert>
                    )}

                    <SalesOrderItemsCard
                        products={products}
                        items={data.items}
                        errors={errors}
                        onItemsChange={(items) => setData('items', items)}
                        clearErrors={clearErrors}
                    />

                    {/* El del formulario si no se rearmó (el pedido cambió de estado); el de la página si se rearmó con las
                        líneas nuevas, hasta que se empieza a corregir. */}
                    <FormError
                        id="sales_order"
                        message={
                            (errors as Partial<Record<string, string>>)
                                .sales_order ??
                            (isDirty ? undefined : pageErrors.sales_order)
                        }
                    />

                    <FormActions
                        submitLabel="Guardar productos"
                        processing={processing}
                        cancelHref={withReturnTo(
                            salesOrdersShow(order.id).url,
                            returnTo ?? '',
                        )}
                    />
                </form>
            </FormPage>
        </>
    );
}

// Las migas son la única forma de volver (DESIGN.md §10); el listado conserva sus filtros con `returnTo`.
SalesOrdersEditItems.layout = (props: Props) => ({
    breadcrumbs: [
        {
            title: 'Pedidos',
            href: breadcrumbHref(props.returnTo, salesOrdersIndex().url),
        },
        {
            title: `Pedido #${props.order.id}`,
            href: withReturnTo(
                salesOrdersShow(props.order.id).url,
                props.returnTo ?? '',
            ),
        },
        {
            title: 'Editar productos',
            href: salesOrderItemsEdit(props.order.id),
        },
    ],
});
