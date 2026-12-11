import type { ProductionOrderStatus, SalesOrderStatus } from '@/types/enums';

export type AlertBreakdown = {
    stock_bajo: number;
    vencimiento_proximo: number;
    variacion_precio: number;
    paint_development_request?: number;
    sobreconsumo?: number;
    fallo_recalculo?: number;
    sicoq?: number;
};

export type DashboardProductionOrder = {
    id: number;
    order_number: string;
    status: ProductionOrderStatus;
    product_name: string | null;
    planned_date: string | null;
    /** Devuelta por revisión: el motivo para corregir. */
    rejection_reason: string | null;
};

export type DashboardSalesOrder = {
    id: number;
    status: SalesOrderStatus;
    client_name: string | null;
    required_date: string | null;
};

export type DashboardExpiringQuote = {
    id: number;
    quotation_number: number | null;
    client_name: string | null;
    expires_on: string;
};

/**
 * Una cifra del mes con la del mes anterior y el cambio, ya calculados en el servidor (bcmath): en % del anterior, o en
 * puntos si la cifra ya es un porcentaje. `change` es null si no hay con qué comparar.
 */
export type Kpi = {
    value: string | null;
    previous: string | null;
    change: string | null;
};

/** Cada bloque llega solo si el usuario tiene su permiso (`DashboardService`). */
export type DashboardBlocks = {
    production_review?: { count: number; orders: DashboardProductionOrder[] };
    sales_approval?: {
        awaiting: number;
        on_hold: number;
        orders: DashboardSalesOrder[];
    };
    alerts?: AlertBreakdown;
    production_open?: {
        pending: number;
        in_progress: number;
        in_review: number;
        returned: number;
        orders: DashboardProductionOrder[];
    };
    quotes?: {
        active: number;
        accepted: number;
        quoted_value: Kpi;
        acceptance_rate: Kpi;
        expiring: DashboardExpiringQuote[];
    };
    sales_orders?: { open: number; orders: DashboardSalesOrder[] };
    production_month?: {
        kilograms: Kpi;
        completed: Kpi;
        average_yield: Kpi;
        overconsumption: Kpi;
    };
    production_trend?: {
        days: { period: string; kilograms: string }[];
        weeks: { period: string; kilograms: string }[];
        months: { period: string; kilograms: string }[];
    };
    quotes_trend?: { period: string; quoted: string; accepted: string }[];
    costs?: { inventory_value: string; price_variations: number };
};
