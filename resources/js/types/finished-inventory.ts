import type {
    FinishedInventoryMovementReason,
    InventoryMovementType,
} from '@/types/enums';
import type { Paginated } from '@/types/ui';

export type FinishedReasonOption = {
    value: FinishedInventoryMovementReason;
    label: string;
    /** Si el servidor exige una nota con esta razón (`FinishedInventoryMovementReason::requiresNote`). */
    requires_note: boolean;
};

export type FinishedProductOption = {
    id: number;
    code: string | null;
    name: string;
};

export type FinishedVariantOption = {
    id: number;
    code: string | null;
    presentation_label: string;
};

/** Presentación que ofrece el cajón de entradas: una con algún lote, de un producto activo (D4). */
export type FinishedEntryVariantOption = {
    product: Pick<FinishedProductOption, 'id' | 'name'>;
    variant: FinishedVariantOption;
};

export type FinishedWarehouseOption = {
    id: number;
    name: string;
    city: string | null;
    type?: string;
};

export type FinishedBatchStock = {
    warehouse_id: number;
    quantity: number;
};

export type FinishedBatchOption = {
    id: number;
    product_id?: number;
    product_variant_id?: number | null;
    product?: FinishedProductOption | null;
    product_variant?: FinishedVariantOption | null;
    variant?: FinishedVariantOption | null;
    /** Número de lote de la OP que produjo el lote: con la presentación lo identifica (B55). */
    lot_number: number;
    /** Color que pidió el cliente en esa OP (3.4). */
    color: string | null;
    entry_date: string | null;
    initial_quantity: number;
    stocks?: FinishedBatchStock[];
};

export type FinishedInventoryMovement = {
    id: number;
    product_id: number;
    product_variant_id: number | null;
    warehouse_id: number;
    production_order_id: number | null;
    finished_product_batch_id: number;
    type: InventoryMovementType;
    reason: FinishedInventoryMovementReason;
    quantity: number;
    cost_price?: string | number | null;
    movement_date: string;
    notes?: string | null;
    product?: FinishedProductOption | null;
    product_variant?: FinishedVariantOption | null;
    batch?: {
        id: number;
        entry_date: string | null;
        initial_quantity?: number;
        production_order: {
            id: number;
            lot_number: number;
            color: string | null;
        };
    } | null;
    warehouse?: FinishedWarehouseOption | null;
    production_order?: {
        id: number;
        order_number: string;
    } | null;
    created_by?: {
        id: number;
        name: string;
    } | null;
};

export type FinishedMovementsPage = {
    movements: Paginated<FinishedInventoryMovement>;
    /** Salidas y traslados: lotes con existencia en sus bodegas. */
    batches?: FinishedBatchOption[];
    /** Entradas: presentaciones con algún lote; sus lotes llegan al elegirla (`entryBatches`). */
    entryVariants?: FinishedEntryVariantOption[];
    entryBatches?: FinishedBatchOption[];
    /** Donde puede registrar: sus bodegas activas. */
    warehouses?: FinishedWarehouseOption[];
    /** Destinos de un traslado: todas las activas. */
    destinationWarehouses?: FinishedWarehouseOption[];
    warehouseOptions: { value: string; label: string }[];
    typeOptions: { value: string; label: string }[];
    reasonOptions: { value: string; label: string }[];
    /** Razones que acepta el servidor para una entrada y una salida a mano (el traslado tiene su propio cajón). */
    entryReasonOptions: FinishedReasonOption[];
    exitReasonOptions: FinishedReasonOption[];
    currentWarehouseId?: number | null;
    filters: {
        search?: string;
        type?: string;
        reason?: string;
        warehouse_id?: string | number;
        date_from?: string;
        date_to?: string;
    };
    can: {
        create: boolean;
    };
};
