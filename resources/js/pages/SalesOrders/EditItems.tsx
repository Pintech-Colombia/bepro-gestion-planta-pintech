import { Head, useForm } from '@inertiajs/react';

import { FormActions } from '@/components/form-actions';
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

export default function SalesOrdersEditItems({
    order,
    products,
    returnsToApproval,
    returnTo,
}: Props) {
    const { data, setData, put, processing, errors, clearErrors, transform } =
        useForm({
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
