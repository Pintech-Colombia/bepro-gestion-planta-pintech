import { Head } from '@inertiajs/react';
import {
    Boxes,
    CalendarCheck,
    Factory,
    FileText,
    Handshake,
    TrendingUp,
    TriangleAlert,
    Warehouse,
} from 'lucide-react';

import { AlertsSummaryCard } from '@/components/dashboard/AlertsSummaryCard';
import { DashboardListCard } from '@/components/dashboard/DashboardListCard';
import type { DashboardListItem } from '@/components/dashboard/DashboardListCard';
import { TrendChartCard } from '@/components/dashboard/TrendChartCard';
import type {
    DashboardBlocks,
    DashboardProductionOrder,
    DashboardSalesOrder,
} from '@/components/dashboard/types';
import { EmptyState } from '@/components/empty-state';
import { FormattedDate } from '@/components/formatted-date';
import { KpiCard } from '@/components/kpi-card';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { formatKind } from '@/lib/formatters';
import { quotationName } from '@/lib/quotation-name';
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

/** «1 retenido», «3 retenidos»: el conteo con el formato de unidades y la palabra que le corresponde. */
function count(total: number, one: string, many: string): string {
    return `${formatKind(total, 'units')} ${total === 1 ? one : many}`;
}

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
 * pide una acción, después el estado de la planta y lo comercial. Arriba, las cifras del mes y el gráfico.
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
    production_trend,
    quotes_trend,
    costs,
}: DashboardProps) {
    const hasBlocksInGrid = [
        production_review,
        sales_approval,
        alerts,
        production_open,
        quotes,
        sales_orders,
    ].some((block) => block !== undefined);
    const hasBlocks = [
        production_review,
        sales_approval,
        alerts,
        production_open,
        quotes,
        sales_orders,
        production_month,
        production_trend,
        quotes_trend,
        costs,
    ].some((block) => block !== undefined);

    return (
        <div className="space-y-6 p-6">
            <Head title="Inicio" />

            <PageHeader
                title="Inicio"
                description={`Hola, ${userName} (${roleLabel}). Esto es lo que necesita tu atención.`}
            />
            {!hasBlocks && (
                <EmptyState>
                    Tu rol todavía no tiene bloques en el inicio. Usa el menú
                    para entrar a tus pantallas.
                </EmptyState>
            )}

            {/* Las cifras del mes contra el mes anterior: producción, comercial y costos, cada una con su permiso. */}
            {(production_month || quotes || costs) && (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    {production_month && (
                        <>
                            <KpiCard
                                icon={Factory}
                                label="Kilos producidos en el mes"
                                value={`${formatKind(production_month.kilograms.value, 'quantity', '0')} kg`}
                                comparison={production_month.kilograms}
                            />
                            <KpiCard
                                icon={TrendingUp}
                                label="Rendimiento en kilos del mes"
                                value={formatKind(
                                    production_month.yield.value,
                                    'percent',
                                    'Sin datos',
                                )}
                                comparison={production_month.yield}
                                changeUnit="points"
                            />
                            <KpiCard
                                icon={CalendarCheck}
                                label="OP a tiempo en el mes"
                                value={formatKind(
                                    production_month.on_time.value,
                                    'percent',
                                    'Sin datos',
                                )}
                                note={`${formatKind(production_month.completed_on_time, 'units')} de ${count(production_month.completed, 'completada', 'completadas')}`}
                                comparison={production_month.on_time}
                                changeUnit="points"
                            />
                            <KpiCard
                                icon={TriangleAlert}
                                label="OP con sobreconsumo en el mes"
                                value={formatKind(
                                    production_month.overconsumption.value,
                                    'units',
                                    '0',
                                )}
                                comparison={production_month.overconsumption}
                                higherIsBetter={false}
                            />
                        </>
                    )}
                    {quotes && (
                        <>
                            <KpiCard
                                icon={FileText}
                                label="Valor cotizado en el mes"
                                value={formatKind(
                                    quotes.quoted_value.value,
                                    'clientPrice',
                                    '$0',
                                )}
                                comparison={quotes.quoted_value}
                            />
                            <KpiCard
                                icon={Handshake}
                                label="Tasa de cierre del mes"
                                value={formatKind(
                                    quotes.closing_rate.value,
                                    'percent',
                                    'Sin datos',
                                )}
                                note={
                                    quotes.closing_total > 0
                                        ? `${count(quotes.closing_accepted, 'aceptada', 'aceptadas')} de ${formatKind(quotes.closing_total, 'units')} cuya validez terminó este mes.`
                                        : 'Ninguna cotización terminó su validez este mes.'
                                }
                                comparison={quotes.closing_rate}
                                changeUnit="points"
                            />
                        </>
                    )}
                    {costs && (
                        <>
                            <KpiCard
                                icon={Warehouse}
                                label="Valor del inventario de MP"
                                value={formatKind(
                                    costs.inventory_value,
                                    'clientPrice',
                                )}
                                note="A hoy, por el precio de cada lote."
                            />
                            <KpiCard
                                icon={Boxes}
                                label="Valor del inventario de PT"
                                value={formatKind(
                                    costs.finished_inventory_value,
                                    'clientPrice',
                                )}
                                note={
                                    costs.finished_lots_without_cost > 0
                                        ? `A hoy, a costo con envase y CIF. No suma ${count(costs.finished_lots_without_cost, 'lote sin costo', 'lotes sin costo')}.`
                                        : 'A hoy, a costo con envase y CIF.'
                                }
                            />
                        </>
                    )}
                </div>
            )}

            {(production_trend || quotes_trend) && (
                <TrendChartCard
                    productionTrend={production_trend}
                    quotesTrend={quotes_trend}
                />
            )}

            {/* Una sola rejilla: primero lo que pide una acción, después el estado. `items-start`: cada tarjeta con
                su alto, sin huecos estirados. */}
            {hasBlocksInGrid && (
                <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
                    {production_review && (
                        <DashboardListCard
                            title="OP por revisar"
                            // En 0, la cifra repetiría el aviso de vacío.
                            summary={
                                production_review.count > 0
                                    ? `${count(production_review.count, 'orden espera', 'órdenes esperan')} revisión para completarse.`
                                    : undefined
                            }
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
                            summary={
                                sales_approval.orders.length > 0
                                    ? `${count(sales_approval.awaiting, 'por aprobar', 'por aprobar')} · ${count(sales_approval.on_hold, 'retenido', 'retenidos')}`
                                    : undefined
                            }
                            items={sales_approval.orders.map(salesOrderItem)}
                            empty="No hay pedidos esperando decisión."
                            viewAllHref={
                                salesOrdersIndex({
                                    query: {
                                        status: 'pending_approval',
                                    },
                                }).url
                            }
                        />
                    )}
                    {alerts && <AlertsSummaryCard breakdown={alerts} />}
                    {production_open && (
                        <DashboardListCard
                            title="OP abiertas"
                            summary={`${count(production_open.pending, 'pendiente', 'pendientes')} · ${count(production_open.in_progress, 'en curso', 'en curso')} · ${count(production_open.in_review, 'en revisión', 'en revisión')}${production_open.returned > 0 ? ` (${count(production_open.returned, 'devuelta', 'devueltas')})` : ''}`}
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
                            summary={`${count(quotes.active, 'activa', 'activas')} · ${count(quotes.accepted, 'aceptada', 'aceptadas')}`}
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
                            title="Pedidos en curso"
                            summary={
                                sales_orders.open > 0
                                    ? `${count(sales_orders.open, 'pedido', 'pedidos')} por entregar; primero el de entrega más cercana.`
                                    : undefined
                            }
                            items={sales_orders.orders.map(salesOrderItem)}
                            empty="No hay pedidos en curso."
                            viewAllHref={salesOrdersIndex().url}
                        />
                    )}
                </div>
            )}
        </div>
    );
}
