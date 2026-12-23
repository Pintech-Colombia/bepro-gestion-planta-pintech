import type {
    AlertType,
    ProductionOrderStatus,
    SalesOrderStatus,
} from '@/types/enums';

/** Alertas sin resolver por tipo (`AlertService::unresolvedBreakdown`): llegan todos los tipos, en cero si no hay. */
export type AlertBreakdown = Record<AlertType, number>;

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
        /** Aceptadas entre todas las cotizaciones cuya validez terminó en el mes, las hayan respondido o no. */
        closing_rate: Kpi;
        closing_accepted: number;
        closing_total: number;
        expiring: DashboardExpiringQuote[];
    };
    sales_orders?: { open: number; orders: DashboardSalesOrder[] };
    production_month?: {
        kilograms: Kpi;
        /** Kilos que salieron entre los planeados, de todas las OP del mes juntas. */
        yield: Kpi;
        /** % de las completadas que la planta envió a revisión a más tardar en su fecha planificada. */
        on_time: Kpi;
        completed: number;
        completed_on_time: number;
        overconsumption: Kpi;
    };
    production_trend?: {
        days: { period: string; kilograms: string }[];
        weeks: { period: string; kilograms: string }[];
        months: { period: string; kilograms: string }[];
    };
    quotes_trend?: { period: string; quoted: string; accepted: string }[];
    costs?: {
        inventory_value: string;
        finished_inventory_value: string;
        /** Lotes de PT con existencia y sin costo guardado: no suman en el valor. */
        finished_lots_without_cost: number;
    };
};
