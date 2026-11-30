import { Head, usePage } from '@inertiajs/react';
import { CheckCircle2, LayoutDashboard, TrendingUp } from 'lucide-react';

import { DashboardHeader } from '@/components/dashboard/DashboardHeader';
import { DashboardListCard } from '@/components/dashboard/DashboardListCard';
import type { DashboardListItem } from '@/components/dashboard/DashboardListCard';
import { RecentAlertsCard } from '@/components/dashboard/RecentAlertsCard';
import { StatCard } from '@/components/dashboard/StatCard';
import type {
    DashboardBlocks,
    DashboardProductionOrder,
    DashboardSalesOrder,
} from '@/components/dashboard/types';
import { EmptyState } from '@/components/empty-state';
import { FormattedDate } from '@/components/formatted-date';
import { FormattedNumber } from '@/components/formatted-number';
import Heading from '@/components/heading';
import { StatusBadge } from '@/components/status-badge';
import { quotationName } from '@/lib/quotation-name';
import { index as alertsIndex } from '@/routes/alerts';
import {
    index as productionOrdersIndex,
    show as productionOrderShow,
} from '@/routes/production-orders';
import {
    index as quotationsIndex,
    show as quotationShow,
} from '@/routes/quotations';
import {
    index as salesOrdersIndex,
    show as salesOrderShow,
} from '@/routes/sales-orders';

type DashboardProps = DashboardBlocks & {
    roleLabel: string;
    userName: string;
};

function productionOrderItem(
    order: DashboardProductionOrder,
): DashboardListItem {
    return {
        key: order.id,
        href: productionOrderShow(order.id).url,
        title: <span className="font-mono">{order.order_number}</span>,
        subtitle: (
            <>
                {order.product_name ?? 'Sin producto'}
                {order.planned_date && (
                    <>
                        {' · Plan: '}
                        <FormattedDate
                            value={order.planned_date}
                            format="short"
                        />
                    </>
                )}
            </>
        ),
        note: order.rejection_reason
            ? `Devuelta: ${order.rejection_reason}`
            : undefined,
        badge: (
            <StatusBadge enum="ProductionOrderStatus" value={order.status} />
        ),
    };
}

function salesOrderItem(order: DashboardSalesOrder): DashboardListItem {
    return {
        key: order.id,
        href: salesOrderShow(order.id).url,
        title: `Pedido #${order.id}`,
        subtitle: (
            <>
                {order.client_name ?? 'Sin cliente'}
                {order.required_date && (
                    <>
                        {' · Entrega: '}
                        <FormattedDate
                            value={order.required_date}
                            format="short"
                        />
                    </>
                )}
            </>
        ),
        badge: <StatusBadge enum="SalesOrderStatus" value={order.status} />,
    };
}

/**
 * El dashboard por bloques: cada uno llega del servidor solo con su permiso. Van en orden de prioridad: primero lo que
 * pide una acción, después el estado de la planta y lo comercial, al final las cifras del mes.
 */
export default function Dashboard({
    roleLabel,
    userName,
    production_review,
    sales_approval,
    alerts,
    production_open,
    quotes,
    sales_orders,
    production_month,
}: DashboardProps) {
    // Las alertas recientes son la prop compartida de la campana: no se repite la consulta.
    const { recentAlerts } = usePage().props;
    const hasBlocks = [
        production_review,
        sales_approval,
        alerts,
        production_open,
        quotes,
        sales_orders,
        production_month,
    ].some((block) => block !== undefined);

    return (
        <div className="min-h-screen bg-slate-50/50 dark:bg-slate-950">
            <Head title="Inicio" />

            <DashboardHeader
                userName={userName}
                role={roleLabel}
                title="Inicio"
                subtitle="Hola, {name}. Esto es lo que necesita tu atención."
                icon={LayoutDashboard}
            />

            <div className="mx-auto -mt-6 max-w-6xl space-y-6 px-4 pb-12 sm:px-8">
                {!hasBlocks && (
                    <EmptyState>
                        Tu rol todavía no tiene bloques en el inicio. Usa el
                        menú para entrar a tus pantallas.
                    </EmptyState>
                )}

                {/* Lo que pide una acción. */}
                {(production_review || sales_approval || alerts) && (
                    <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                        {production_review && (
                            <DashboardListCard
                                title="OP por revisar"
                                summary={`${production_review.count} esperan revisión para completarse.`}
                                items={production_review.orders.map(
                                    productionOrderItem,
                                )}
                                empty="No hay órdenes esperando revisión."
                                viewAllHref={
                                    productionOrdersIndex({
                                        query: { status: 'pending_review' },
                                    }).url
                                }
                            />
                        )}
                        {sales_approval && (
                            <DashboardListCard
                                title="Pedidos por aprobar"
                                summary={`${sales_approval.awaiting} por aprobar · ${sales_approval.on_hold} retenidos`}
                                items={sales_approval.orders.map(
                                    salesOrderItem,
                                )}
                                empty="No hay pedidos esperando decisión."
                                viewAllHref={
                                    salesOrdersIndex({
                                        query: { status: 'pending_approval' },
                                    }).url
                                }
                            />
                        )}
                        {alerts && (
                            <RecentAlertsCard
                                alerts={recentAlerts}
                                alert_breakdown={alerts}
                                panelHref={alertsIndex().url}
                            />
                        )}
                    </div>
                )}

                {/* El estado de la planta y lo comercial. */}
                {(production_open || quotes || sales_orders) && (
                    <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                        {production_open && (
                            <DashboardListCard
                                title="OP abiertas"
                                summary={`${production_open.pending} pendientes · ${production_open.in_progress} en curso${production_open.returned > 0 ? ` (${production_open.returned} devueltas)` : ''}`}
                                items={production_open.orders.map(
                                    productionOrderItem,
                                )}
                                empty="No hay órdenes abiertas."
                                viewAllHref={productionOrdersIndex().url}
                                viewAllLabel="Ver todas"
                            />
                        )}
                        {quotes && (
                            <DashboardListCard
                                title="Cotizaciones por vencer"
                                summary={`${quotes.active} activas · ${quotes.accepted} aceptadas`}
                                items={quotes.expiring.map((quote) => ({
                                    key: quote.id,
                                    href: quotationShow(quote.id).url,
                                    title: quotationName(quote),
                                    subtitle: (
                                        <>
                                            {quote.client_name ?? 'Sin cliente'}
                                            {' · Vence: '}
                                            <FormattedDate
                                                value={quote.expires_on}
                                                format="short"
                                            />
                                        </>
                                    ),
                                }))}
                                empty="Ninguna cotización enviada vence esta semana."
                                viewAllHref={
                                    quotationsIndex({
                                        query: { status: 'sent' },
                                    }).url
                                }
                                viewAllLabel="Ver enviadas"
                            />
                        )}
                        {sales_orders && (
                            <DashboardListCard
                                title="Pedidos recientes"
                                summary={`${sales_orders.pending} pendientes en planta`}
                                items={sales_orders.recent.map(salesOrderItem)}
                                empty="No hay pedidos registrados."
                                viewAllHref={salesOrdersIndex().url}
                            />
                        )}
                    </div>
                )}

                {/* Las cifras del mes. */}
                {production_month && (
                    <section className="space-y-3">
                        <Heading title="Producción del mes" />
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <StatCard
                                icon={CheckCircle2}
                                label="OP completadas"
                                value={production_month.completed}
                                iconClassName="bg-success/10 text-success-text"
                            />
                            <StatCard
                                icon={CheckCircle2}
                                label="Completadas hoy"
                                value={production_month.completed_today}
                                iconClassName="bg-info/10 text-info-text"
                            />
                            <StatCard
                                icon={TrendingUp}
                                label="Rendimiento promedio"
                                value={
                                    <FormattedNumber
                                        value={production_month.average_yield}
                                        kind="percent"
                                        emptyValue="Sin datos"
                                    />
                                }
                                iconClassName="bg-muted text-muted-foreground"
                            />
                        </div>
                    </section>
                )}
            </div>
        </div>
    );
}
