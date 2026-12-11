/*
 * Valores de los enums de `app/Enums` que llegan al front, escritos a mano con el mismo nombre del enum PHP.
 * `EnumTypeScriptContractTest` falla si un tipo no coincide con los casos de su enum, o si una columna con cast a un
 * enum no tiene aquí su tipo. Las etiquetas y los tonos no se escriben aquí: llegan en la prop compartida `enums`.
 */

/** Tono de una pastilla de estado (DESIGN.md §4). */
export type Tone = 'neutral' | 'info' | 'warning' | 'success' | 'danger';

export type AlertSeverity = 'low' | 'medium' | 'high';

export type AlertType =
    | 'low_stock'
    | 'upcoming_expiration'
    | 'price_variation'
    | 'paint_development_request'
    | 'overconsumption'
    | 'recalculation_failure'
    | 'sicoq';

export type FinishedInventoryMovementReason =
    | 'production'
    | 'return'
    | 'adjustment'
    | 'sale'
    | 'sample'
    | 'transfer'
    | 'transformation'
    | 'deterioration';

export type FormulaLineCostingBasis = 'bulk' | 'presentation';

export type InventoryMovementType = 'entry' | 'exit';

export type PaintDevelopmentRequestStatus =
    'draft' | 'submitted' | 'in_review' | 'approved' | 'rejected';

export type PaymentMethod = 'cash' | 'credit';

export type ProductionOrderProductLineOrigin = 'formula' | 'added';

export type ProductionOrderStatus =
    'pending' | 'in_progress' | 'pending_review' | 'completed' | 'cancelled';

export type QrDocumentType =
    'technical_data_sheet' | 'safety_data_sheet' | 'quality_certificate';

/** Los productos no llevan certificado de calidad: ese documento sale de la OP. */
export type ProductDocumentType = Exclude<
    QrDocumentType,
    'quality_certificate'
>;

export type QuotationItemType =
    'primer' | 'self_priming' | 'topcoat' | 'intermediate_coat' | 'reducer';

export type QuotationStatus = 'draft' | 'sent' | 'accepted' | 'rejected';

export type QuotationValidity = 30 | 45 | 60;

export type RawMaterialType =
    'chemical' | 'container' | 'label' | 'secondary_packaging';

export type RemnantMovementType =
    'birth' | 'consumption' | 'write_off' | 'correction' | 'opened_unit';

export type RemnantStatus = 'available' | 'partially_consumed' | 'consumed';

export type SalesOrderPriority = 'low' | 'medium' | 'high';

export type SalesOrderStatus =
    | 'pending_approval'
    | 'on_hold'
    | 'pending'
    | 'in_progress'
    | 'ready'
    | 'delivered'
    | 'cancelled';

export type WarehouseType = 'factory' | 'storage';

/**
 * Enums con tono que llegan en la prop compartida `enums`: los de `App\Support\ToneEnums::ALL`, por nombre corto.
 * `EnumTypeScriptContractTest` falla si las dos listas no coinciden.
 */
export type ToneEnumName =
    | 'AlertSeverity'
    | 'AlertType'
    | 'FinishedInventoryMovementReason'
    | 'InventoryMovementType'
    | 'PaintDevelopmentRequestStatus'
    | 'ProductionOrderStatus'
    | 'QuotationStatus'
    | 'RemnantMovementType'
    | 'RemnantStatus'
    | 'SalesOrderPriority'
    | 'SalesOrderStatus'
    | 'WarehouseType';

/** Un caso de un enum: la etiqueta en español y su tono. */
export type EnumCase = {
    label: string;
    tone: Tone;
};

/** Prop compartida `enums`: `enums.SalesOrderStatus.pending` → `{ label: 'Pendiente', tone: 'warning' }`. */
export type SharedEnums = Record<ToneEnumName, Record<string, EnumCase>>;
