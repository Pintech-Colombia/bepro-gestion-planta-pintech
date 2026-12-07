import { Link } from '@inertiajs/react';
import {
    CheckCircle2,
    FileSpreadsheet,
    FileText,
    Pencil,
    Send,
} from 'lucide-react';

import {
    exportExcel as productionOrderExportExcel,
    exportPdf as productionOrderExportPdf,
} from '@/actions/App/Http/Controllers/ProductionOrderController';
import { FormattedDate } from '@/components/formatted-date';

import { FormattedNumber } from '@/components/formatted-number';
import { PageHeader } from '@/components/page-header';
import { CancelOrderDialog } from '@/components/production/cancel-order-dialog';
import { OrderColorDialog } from '@/components/production/order-color-dialog';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { unitSuffix } from '@/lib/product-unit';
import { edit as productionOrderEdit } from '@/routes/production-orders';
import type { ProductionOrder } from '@/types/production-orders';

type OrderHeaderProps = {
    order: ProductionOrder;
    /** Corregir el color: quien puede crear órdenes, con la orden abierta (`can.updateColor`). */
    canUpdateColor?: boolean;
    /** Cancelar la orden: permiso y estado pendiente o en curso (`can.cancel`, D-OPX2). */
    canCancel?: boolean;
    /** Editar la orden: quien puede crear órdenes, con la orden pendiente (`can.update`). */
    canUpdate?: boolean;
};

export function OrderHeader({
    order,
    canUpdateColor = false,
    canCancel = false,
    canUpdate = false,
}: OrderHeaderProps) {
    return (
        <PageHeader
            title={order.order_number}
            badge={
                <StatusBadge
                    enum="ProductionOrderStatus"
                    value={order.status}
                />
            }
            description={
                <span className="flex flex-wrap items-center gap-x-1">
                    <span>
                        {order.product_display_name ?? order.product?.name}
                    </span>
                    {canUpdateColor && (
                        <OrderColorDialog
                            orderId={order.id}
                            color={order.color ?? null}
                        />
                    )}
                    {/* Los datos del plan de la orden solo van aquí (antes se repetían en la columna derecha). */}
                    <span>
                        · Lote {order.lot_number} ·{' '}
                        {order.warehouse?.name ?? 'Sin bodega'} ·{' '}
                        <FormattedNumber
                            value={order.quantity}
                            kind="quantity"
                        />
                        {unitSuffix(order.product?.unit)} proyectados
                        {order.formula?.version != null && (
                            <>
                                {' · Fórmula v'}
                                {order.formula.version}
                                {order.formula.name &&
                                    ` (${order.formula.name})`}
                            </>
                        )}
                    </span>
                </span>
            }
            actions={
                <>
                    {canUpdate && (
                        <Button variant="outline" asChild>
                            <Link
                                href={productionOrderEdit({
                                    production_order: order.id,
                                })}
                            >
                                <Pencil className="size-4" />
                                Editar
                            </Link>
                        </Button>
                    )}
                    {canCancel && (
                        <CancelOrderDialog
                            orderId={order.id}
                            orderNumber={order.order_number}
                        />
                    )}
                    <Button variant="outline" asChild>
                        <a
                            href={productionOrderExportPdf.url(order.id)}
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            <FileText className="size-4" />
                            Ver PDF
                        </a>
                    </Button>
                    <Button variant="outline" asChild>
                        <a href={productionOrderExportExcel.url(order.id)}>
                            <FileSpreadsheet className="size-4" />
                            Excel
                        </a>
                    </Button>
                </>
            }
        >
            {order.status === 'completed' && order.completion_date && (
                <p className="mt-2 flex items-center gap-1 text-sm font-medium text-success-text">
                    <CheckCircle2 className="size-4" />
                    Finalizada el{' '}
                    <FormattedDate
                        value={order.completion_date}
                        format="short"
                    />
                </p>
            )}
            {order.status === 'pending_review' && order.submitted_by && (
                <p className="mt-2 flex items-center gap-1 text-sm text-info-text">
                    <Send className="size-4" />
                    Enviada por {order.submitted_by.name}
                    {order.submitted_at && (
                        <>
                            {' el '}
                            <FormattedDate
                                value={order.submitted_at}
                                format="datetime"
                            />
                        </>
                    )}
                </p>
            )}
            {order.rejection_reason && (
                <p className="mt-2 text-sm text-warning-text">
                    Devuelta a planta: {order.rejection_reason}
                </p>
            )}
        </PageHeader>
    );
}
