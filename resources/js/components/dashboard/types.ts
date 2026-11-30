/** Misma forma que la prop compartida `recentAlerts`. */
export type { RecentAlert } from '@/types/shared';

export type AlertBreakdown = {
    stock_bajo: number;
    vencimiento_proximo: number;
    variacion_precio: number;
    paint_development_request?: number;
    sobreconsumo?: number;
    fallo_recalculo?: number;
};

export type DashboardProductionOrder = {
    id: number;
    order_number: string;
    status: string;
    product_name: string | null;
    planned_date: string | null;
    /** Devuelta por revisión: el motivo para corregir. */
    rejection_reason: string | null;
};

export type DashboardSalesOrder = {
    id: number;
    status: string;
    client_name: string | null;
    required_date: string | null;
};

export type DashboardExpiringQuote = {
    id: number;
    quotation_number: number | null;
    client_name: string | null;
    expires_on: string;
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
        returned: number;
        orders: DashboardProductionOrder[];
    };
    quotes?: {
        active: number;
        accepted: number;
        expiring: DashboardExpiringQuote[];
    };
    sales_orders?: { pending: number; recent: DashboardSalesOrder[] };
    production_month?: {
        completed: number;
        completed_today: number;
        average_yield: string | null;
    };
};
