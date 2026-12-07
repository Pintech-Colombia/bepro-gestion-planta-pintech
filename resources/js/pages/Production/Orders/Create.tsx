import { Head } from '@inertiajs/react';

import { store as productionOrderStore } from '@/actions/App/Http/Controllers/ProductionOrderController';
import { FormPage } from '@/components/form-page';
import { PageHeader } from '@/components/page-header';
import type {
    ProductOption,
    WarehouseOption,
} from '@/components/production/production-order-form';
import { ProductionOrderForm } from '@/components/production/production-order-form';
import {
    create as productionOrderCreate,
    index as productionOrderIndex,
} from '@/routes/production-orders';

type Props = {
    products: ProductOption[];
    warehouses: WarehouseOption[];
};

export default function ProductionOrdersCreate({
    products,
    warehouses,
}: Props) {
    return (
        <>
            <Head title="Nueva orden de producción" />
            <FormPage width="wide">
                <PageHeader
                    title="Nueva orden de producción"
                    description="Planifica una nueva producción definiendo producto, cantidad y plan de envasado."
                />

                <ProductionOrderForm
                    products={products}
                    warehouses={warehouses}
                    initialValues={{
                        product_id: '',
                        formula_id: '',
                        quantity: '',
                        warehouse_id: warehouses[0]?.id?.toString() || '',
                        planned_date: '',
                        notes: '',
                        color: '',
                        packaging: [],
                    }}
                    submit={{ method: 'post', url: productionOrderStore().url }}
                    submitLabel="Crear Orden de Producción"
                    cancelHref={productionOrderIndex().url}
                />
            </FormPage>
        </>
    );
}

// Las migas son la única forma de volver al listado (DESIGN.md §10).
ProductionOrdersCreate.layout = {
    breadcrumbs: [
        { title: 'Órdenes de producción', href: productionOrderIndex() },
        { title: 'Nueva orden de producción', href: productionOrderCreate() },
    ],
};
