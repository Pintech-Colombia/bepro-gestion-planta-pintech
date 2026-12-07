import { Head } from '@inertiajs/react';
import { useState } from 'react';

import { update as productionOrderUpdate } from '@/actions/App/Http/Controllers/ProductionOrderController';
import { FormPage } from '@/components/form-page';
import { PageHeader } from '@/components/page-header';
import type {
    ProductOption,
    WarehouseOption,
} from '@/components/production/production-order-form';
import { ProductionOrderForm } from '@/components/production/production-order-form';
import { formatForInput } from '@/lib/formatters';
import {
    edit as productionOrderEdit,
    index as productionOrderIndex,
    show as productionOrderShow,
} from '@/routes/production-orders';

type EditableOrder = {
    id: number;
    order_number: string;
    lot_number: number;
    formula_id: string;
    warehouse_id: string;
    quantity: string;
    planned_date: string | null;
    notes: string | null;
    color: string | null;
    packaging: { product_variant_id: string; planned_units: string }[];
    labels_printed: boolean;
    /** La versión de la orden que vio el formulario: si cambia antes de guardar, no se guarda encima. */
    updated_at: string | null;
};

type Props = {
    order: EditableOrder;
    product: ProductOption;
    warehouses: WarehouseOption[];
};

/** Editar una orden pendiente: el formulario de crear, con el producto fijo. Es la misma orden, con su número y su lote. */
export default function ProductionOrdersEdit({
    order,
    product,
    warehouses,
}: Props) {
    const showUrl = productionOrderShow({ production_order: order.id }).url;
    // La versión de la orden que vio el formulario, tomada una sola vez: si el guardado vuelve con un error, la página
    // recarga sus datos (y la versión) pero el formulario conserva lo escrito, y la versión nueva lo dejaría pisar un
    // cambio que nadie vio.
    const [seenUpdatedAt] = useState(order.updated_at);

    return (
        <>
            <Head title={`Editar ${order.order_number}`} />
            <FormPage width="wide">
                <PageHeader
                    title={`Editar ${order.order_number}`}
                    description={`Lote ${order.lot_number}. Se puede editar mientras está pendiente: al guardar, el plan se vuelve a calcular con la fórmula y la cantidad.`}
                />

                <ProductionOrderForm
                    products={[product]}
                    warehouses={warehouses}
                    productLocked
                    labelsPrinted={order.labels_printed}
                    savedPlannedDate={order.planned_date}
                    extraPayload={{ seen_updated_at: seenUpdatedAt }}
                    initialValues={{
                        product_id: String(product.id),
                        formula_id: order.formula_id,
                        // «1.0000» de la base → «1» en el campo, como los demás formularios de editar.
                        quantity: formatForInput(order.quantity),
                        warehouse_id: order.warehouse_id,
                        planned_date: order.planned_date ?? '',
                        notes: order.notes ?? '',
                        color: order.color ?? '',
                        packaging: order.packaging,
                    }}
                    submit={{
                        method: 'put',
                        url: productionOrderUpdate({
                            production_order: order.id,
                        }).url,
                    }}
                    submitLabel="Guardar cambios"
                    cancelHref={showUrl}
                />
            </FormPage>
        </>
    );
}

ProductionOrdersEdit.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Órdenes de producción', href: productionOrderIndex() },
        {
            title: props.order.order_number,
            href: productionOrderShow({ production_order: props.order.id }),
        },
        {
            title: 'Editar',
            href: productionOrderEdit({ production_order: props.order.id }),
        },
    ],
});
