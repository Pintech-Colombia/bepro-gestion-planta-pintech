import type { FormDataErrors } from '@inertiajs/core';
import type { SetDataAction } from '@inertiajs/react';

import type { ProductUnit } from '@/lib/product-unit';
import type {
    ProductionOrderProductLineOrigin,
    ProductionOrderStatus,
    RemnantStatus,
} from '@/types/enums';

export type FormNumberValue = string | number;

/** Una materia prima que no alcanza para la orden. Las cantidades llegan como texto, en la unidad de la materia prima. */
export type StockShortage = {
    code: string;
    unit: string;
    required: string;
    available: string;
    missing: string;
    has_reference_price: boolean;
};

/** Lo que falta de un producto terminado de la fórmula al crear la orden, en kilos (`ProductLineShortages`). */
export type ProductShortage = {
    product_id: number;
    name: string;
    unit: string;
    required: string;
    available: string;
    remnants_kg: string;
    lots_kg: string;
    /** Algún lote libre no tiene peso por galón: sus kilos no suman en lo disponible. */
    has_unknown_kg: boolean;
    missing: string;
};

export type VariantOption = {
    id: number;
    presentation_label: string;
    /** Galones de la presentación, como string decimal. */
    presentation_value: string;
};

export type RawMaterialOption = {
    id: number;
    label: string;
};

/** Etiqueta elegible en el plan de envasado (materia prima de tipo Etiqueta). */
export type LabelMaterialOption = {
    id: number;
    code: string;
    is_active: boolean;
};

export type ProductionOrderRawMaterial = {
    code?: string | null;
    unit_symbol?: string | null;
};

export type ProductionOrderDetail = {
    id: number;
    raw_material_id: number;
    step_order?: number | null;
    raw_material?: ProductionOrderRawMaterial | null;
    planned_quantity: FormNumberValue;
    display_quantity?: FormNumberValue | null;
    display_unit?: string | null;
    /** En la unidad en que la línea se digita (`display_unit`, o la de la materia prima si no tiene). */
    actual_display_quantity?: FormNumberValue | null;
    unit_cost?: FormNumberValue | null;
    total_cost?: FormNumberValue | null;
};

/** Lo que cubre un exceso que no pide motivo (`ProductionOrderConsumptionCheck::EXPLAINED_BY_*`). */
export type OverconsumptionExplainedBy =
    'line_adjustments' | 'spillage' | 'spillage_and_line_adjustments';

/**
 * Una materia prima que se pasó de lo planeado más allá de la tolerancia (`ProductionOrderConsumptionCheck` en el
 * servidor): en revisión y completada. Cantidades en la unidad de la materia prima, como texto decimal.
 */
export type ProductionOrderOverconsumption = {
    raw_material_id: number;
    code: string | null;
    unit: string | null;
    planned: string;
    /** Lo planeado × el factor del lote escalado; igual a lo planeado si no se escaló. */
    expected: string;
    /** El lote escalado, «125.00»; null si no se escaló. */
    batch_scale_percentage: string | null;
    consumed: string;
    excess_percentage: string;
    tolerance_percentage: string;
    /** false: el exceso lo cubren ajustes de línea o el derrame registrado (`explained_by`). */
    needs_reason: boolean;
    /** Las cifras con que se pidió el motivo (con el derrame, sin los ajustes de línea): las mismas del 422. */
    reason_consumed: string;
    reason_expected: string;
    reason_batch_scale_percentage: string | null;
    reason_excess_percentage: string;
    /** El factor con que se pidió el motivo incluye el derrame. */
    spillage_in_scale: boolean;
    /** Por qué se pasa sin pedir motivo; null si pide motivo. */
    explained_by: OverconsumptionExplainedBy | null;
    reason: string | null;
    /** Solo con «Ver costos» y la orden completada. */
    extra_cost?: string | null;
};

export type ProductionOrderConsumptionReason = {
    raw_material_id: number;
    code: string | null;
    reason: string;
};

/** Un producto terminado de la fórmula que se pasó de lo planeado (en kilos), como una materia prima. */
export type ProductionOrderProductOverconsumption = {
    product_id: number;
    name: string | null;
    unit: string;
    planned: string;
    /** Lo planeado × el factor del lote escalado; igual a lo planeado si no se escaló. */
    expected: string;
    /** El lote escalado, «125.00»; null si no se escaló. */
    batch_scale_percentage: string | null;
    consumed: string;
    excess_percentage: string;
    tolerance_percentage: string;
    needs_reason: boolean;
    /** Las cifras con que se pidió el motivo (con el derrame, sin los ajustes de línea): las mismas del 422. */
    reason_consumed: string;
    reason_expected: string;
    reason_batch_scale_percentage: string | null;
    reason_excess_percentage: string;
    /** El factor con que se pidió el motivo incluye el derrame. */
    spillage_in_scale: boolean;
    /** Por qué se pasa sin pedir motivo; null si pide motivo. */
    explained_by: OverconsumptionExplainedBy | null;
    reason: string | null;
    /** Solo con «Ver costos» y la orden completada. */
    extra_cost?: string | null;
};

export type ProductionOrderProductConsumptionReason = {
    product_id: number;
    name: string | null;
    reason: string;
};

export type ProductionOrderProductVariant = {
    presentation_label: string;
    presentation_value: number;
};

export type ProductionOrderPackagingPlan = {
    id: number;
    product_variant: ProductionOrderProductVariant;
    planned_units: FormNumberValue;
    actual_units?: FormNumberValue | null;
    /** Envase de la presentación: el que se descuenta al completar. */
    package_code?: string | null;
    /** Vacío = tantos como unidades envasadas. */
    new_containers_used?: FormNumberValue | null;
    label_raw_material_id?: number | null;
    label_code?: string | null;
    /** Vacío = tantas como unidades envasadas. */
    labels_used?: FormNumberValue | null;
};

export type ProductionOrderLineAdjustment = {
    id: number;
    raw_material?: ProductionOrderRawMaterial | null;
    quantity: FormNumberValue;
    reason: string;
};

export type ProductionOrderRemnant = {
    id: number;
    original_quantity: FormNumberValue;
    available_quantity: FormNumberValue;
    original_quantity_kg: FormNumberValue;
    available_quantity_kg: FormNumberValue;
    kg_per_product_unit: FormNumberValue;
    unit_cost?: FormNumberValue | null;
    status: RemnantStatus;
    status_label: string;
};

/**
 * Un saldo de PT que usa la orden: una línea planeada hasta que la orden se completa, cuando se descuenta del saldo.
 * Mientras está planeada, los galones y el costo son un estimado.
 */
export type ProductionOrderRemnantConsumption = {
    id: number;
    /** La línea de «Productos a usar» a la que pertenece (null solo en consumos anteriores a las líneas). */
    production_order_product_line_id: number | null;
    remnant_id: number;
    source_order_number?: string;
    source_lot_number?: number;
    /** Producto con el color de la orden de origen: qué se mezcla en esta orden. */
    source_product_name: string;
    quantity: FormNumberValue;
    /** La unidad del producto del saldo: `quantity` va en ella. */
    unit?: ProductUnit | null;
    quantity_kg: FormNumberValue;
    /** Solo con costs.view: el real si ya se aplicó; el estimado si está planeada. */
    consumed_cost?: FormNumberValue | null;
    /**
     * applied: descontado del saldo al completar · planned: planeado en una orden abierta (galones y costo estimados) ·
     * unused: la orden ya no está abierta (cancelada) y la línea queda como historial, sin costo.
     */
    state: 'applied' | 'planned' | 'unused';
    notes?: string | null;
    consumed_at: string;
    consumed_by?: { id: number; name: string } | null;
    can: { remove: boolean };
};

export type ProductionOrderAvailableRemnant = {
    id: number;
    product_id: number;
    source_order_number: string;
    source_lot_number: number;
    /** Producto con el color de la orden de origen: un saldo puede venir de cualquier producto de la bodega. */
    product_name: string;
    /** Los kilos libres: lo disponible menos lo ya planeado en órdenes abiertas. */
    available_quantity_kg: string;
};

/** Estado de una fuente: descontada al completar, planeada en una orden abierta, o sin usar (la orden ya no está abierta). */
export type ProductionOrderSourceState = 'applied' | 'planned' | 'unused';

/**
 * Un lote de PT que usa la orden, en unidades enteras. Al enviar a revisión o completar se escribe lo que quedó, pesado,
 * en un envase abierto (lo gastado va por línea). Kilos como texto decimal.
 */
export type ProductionOrderBatchConsumption = {
    id: number;
    production_order_product_line_id: number;
    finished_product_batch_id: number;
    lot_number: number | null;
    source_order_number: string | null;
    /** Producto con el color de la OP que fabricó el lote. */
    source_product_name: string;
    presentation_label: string | null;
    units: number;
    /** Los kilos de una unidad (null si la OP del lote no tiene peso por galón). */
    kg_per_unit: string | null;
    /** Unidades × kilos por unidad. */
    kg: string | null;
    leftover_kg: string | null;
    /** Solo con costs.view. */
    transfer_unit_cost?: string | null;
    /** Solo con costs.view: el real si ya se aplicó; el estimado si está planeado; null si no se puede estimar. */
    consumed_cost?: string | null;
    state: ProductionOrderSourceState;
    can: { update: boolean; remove: boolean };
};

/** Una línea de «Productos a usar»: de la fórmula (con sus kilos planeados) o agregada en la orden (sin plan). */
export type ProductionOrderProductLine = {
    id: number;
    product_id: number;
    product_name: string | null;
    step_order: number | null;
    origin: ProductionOrderProductLineOrigin;
    planned_kg: string | null;
    /** Lo real gastado, escrito al enviar a revisión o completar. */
    actual_kg: string | null;
    /** Los kilos de sus saldos y de sus lotes. */
    covered_kg: string;
    /** Lo planeado menos lo cubierto, sin bajar de 0; null en una línea agregada. */
    missing_kg: string | null;
    /** Algún lote sin peso por galón: sus kilos no suman en lo cubierto. */
    has_unknown_kg: boolean;
    /** Solo con costs.view: lo que cuestan sus fuentes (null si alguna no se puede estimar) y ese costo por kilo. */
    cost?: string | null;
    unit_cost?: string | null;
};

/** Un lote con unidades libres en la bodega de la orden, para el buscador de fuentes. */
export type ProductionOrderAvailableBatch = {
    id: number;
    product_id: number;
    /** Producto con el color de la OP que fabricó el lote. */
    product_name: string;
    lot_number: number | null;
    source_order_number: string | null;
    presentation_label: string | null;
    /** Stock en la bodega menos lo comprometido en órdenes abiertas. */
    free_units: string;
    kg_per_unit: string | null;
    entry_date: string | null;
    /** Solo con costs.view. */
    transfer_unit_cost?: string | null;
};

/** Lo que se escribe de un lote al enviar a revisión o completar. */
export type ProductionOrderBatchUsageRow = {
    id: number;
    /** Las unidades del lote que muestra la pantalla: el servidor rechaza si cambiaron desde entonces. */
    units: number;
    /** «¿Quedó producto en un cuñete abierto?»: por defecto no. */
    has_leftover: boolean;
    /** Lo que quedó, pesado; solo con «sí». */
    leftover_kg: FormNumberValue;
};

/** Lo que se escribe de un producto al enviar a revisión o completar: lo real gastado, en kilos (como una MP). */
export type ProductionOrderProductLineUsageRow = {
    id: number;
    actual_kg: FormNumberValue;
};

export type ProductionOrder = {
    id: number;
    order_number: string;
    lot_number: number;
    /** Color que pidió el cliente (3.4). */
    color?: string | null;
    /** Nombre del producto con el color: «Esmalte rojo RAL 3020». */
    product_display_name?: string;
    status: ProductionOrderStatus;
    quantity: FormNumberValue;
    actual_quantity?: FormNumberValue | null;
    viscosity_ku?: FormNumberValue | null;
    grinding_hg?: FormNumberValue | null;
    quality_solids?: FormNumberValue | null;
    agitation_start_time?: string | null;
    agitation_end_time?: string | null;
    packaging_start_time?: string | null;
    packaging_end_time?: string | null;
    responsible_name?: string | null;
    spillage_quantity?: FormNumberValue | null;
    remnant_quantity?: string | null;
    remnant_quantity_kg?: string | null;
    remnant_notes?: string | null;
    notes?: string | null;
    completion_date?: string | null;
    /** Solo con «Ver costos»; null si la orden está cancelada. */
    cost_summary?: ProductionOrderCostSummary | null;
    /** La tolerancia con que se evaluó el consumo al completar (null en las anteriores). */
    consumption_tolerance_percentage?: string | null;
    /** Entregada con un lote más grande que el planeado, parejo en todo: «125.00». Null si no se escaló. */
    batch_scale_percentage?: string | null;
    /** El mismo factor contando el derrame, si lo cambia (con él se piden los motivos). */
    batch_scale_with_spillage_percentage?: string | null;
    overconsumption?: ProductionOrderOverconsumption[];
    consumption_reasons?: ProductionOrderConsumptionReason[];
    product_overconsumption?: ProductionOrderProductOverconsumption[];
    product_consumption_reasons?: ProductionOrderProductConsumptionReason[];
    qr_landing_url?: string | null;
    qr_image_url?: string | null;
    submitted_at?: string | null;
    reviewed_at?: string | null;
    rejection_reason?: string | null;
    submitted_by?: { id: number; name: string } | null;
    reviewed_by?: { id: number; name: string } | null;
    quality_responsible_user_id?: number | null;
    quality_responsible_user?: {
        id: number;
        name: string;
        job_title: string;
    } | null;
    product?: {
        name?: string | null;
        /** La unidad del producto: la OP, el envasado, el sobrante y su costo van en ella. */
        unit?: ProductUnit | null;
        quality_viscosity_lower?: FormNumberValue | null;
        quality_viscosity_upper?: FormNumberValue | null;
        quality_fineness_lower?: FormNumberValue | null;
        quality_fineness_upper?: FormNumberValue | null;
        quality_solids_lower?: FormNumberValue | null;
        quality_solids_upper?: FormNumberValue | null;
    } | null;
    formula?: {
        version?: FormNumberValue | null;
        name?: string | null;
    } | null;
    warehouse?: {
        name?: string | null;
    } | null;
    planned_date?: string | null;
    kg_per_product_unit?: FormNumberValue | null;
    details?: ProductionOrderDetail[];
    packaging_plans?: ProductionOrderPackagingPlan[];
    line_adjustments?: ProductionOrderLineAdjustment[];
    remnant?: ProductionOrderRemnant | null;
    remnant_consumptions?: ProductionOrderRemnantConsumption[];
    batch_consumptions?: ProductionOrderBatchConsumption[];
    product_lines?: ProductionOrderProductLine[];
    available_remnants?: ProductionOrderAvailableRemnant[];
    available_batches?: ProductionOrderAvailableBatch[];
};

export type ProductionOrderCan = {
    startProduction: boolean;
    submitForReview: boolean;
    complete: boolean;
    rejectReview: boolean;
    previewCosts: boolean;
    /**
     * Agregar, cambiar y quitar fuentes de «Productos a usar» (saldos y lotes): pendiente o en curso con `operate`; en
     * revisión, solo quien puede revisarla.
     */
    planRemnant: boolean;
    updateColor: boolean;
    /** Editar la orden pendiente. */
    update: boolean;
    printLabels: boolean;
    /** Botón «Cancelar orden» (D-OPX2): permiso y estado pendiente o en curso. */
    cancel: boolean;
};

export type ProductionOrderShowProps = {
    order: ProductionOrder;
    rawMaterials: RawMaterialOption[];
    labelMaterials: LabelMaterialOption[];
    availableVariants: VariantOption[];
    qualitySigners: QualitySignerOption[];
    returnTo?: string | null;
    can: ProductionOrderCan;
};

export type ProductionOrderIngredientFormRow = {
    id: number;
    raw_material_id: number;
    /** Paso de la fórmula: la misma materia prima puede ir en varios pasos (D-FOR2). */
    step_order?: number | null;
    raw_material_name?: string | null;
    raw_material_unit?: string | null;
    planned_quantity: FormNumberValue;
    display_quantity?: FormNumberValue | null;
    display_unit?: string | null;
    /** Lo digitado; el servidor lo convierte a la unidad de la materia prima. */
    actual_quantity: FormNumberValue;
    unit_cost: FormNumberValue;
    total_cost: FormNumberValue;
};

export type ProductionOrderPackagingFormRow = {
    id: number;
    presentation: string;
    presentation_value: number;
    planned_units: FormNumberValue;
    actual_units: FormNumberValue;
    package_code: string | null;
    /** '' = tantos como unidades envasadas. */
    new_containers_used: FormNumberValue;
    label_raw_material_id: number | null;
    /** La etiqueta guardada en el plan: una inactiva sigue ofreciéndose aunque se elija otra. */
    saved_label_raw_material_id: number | null;
    /** '' = tantas como unidades envasadas. */
    labels_used: FormNumberValue;
};

export type ProductionOrderFormData = {
    viscosity_ku: FormNumberValue;
    grinding_hg: FormNumberValue;
    quality_solids: FormNumberValue;
    agitation_start_time: string;
    agitation_end_time: string;
    packaging_start_time: string;
    packaging_end_time: string;
    responsible_name: string;
    quality_responsible_user_id: number | null;
    spillage_quantity: FormNumberValue;
    kg_per_product_unit: FormNumberValue;
    remnant_quantity_kg: FormNumberValue;
    remnant_notes: string;
    notes: string;
    ingredients: ProductionOrderIngredientFormRow[];
    packaging: ProductionOrderPackagingFormRow[];
    /** Motivo por id de la materia prima; el servidor dice cuáles se necesitan. */
    overconsumption_reasons: Record<string, string>;
    /** Motivo por id del producto terminado de la fórmula (llave aparte de la de las materias primas). */
    product_overconsumption_reasons: Record<string, string>;
    /** Por lote de PT usado: lo que quedó en un envase abierto. */
    batch_consumptions: ProductionOrderBatchUsageRow[];
    /** Por producto usado: lo real gastado, en kilos. */
    product_lines: ProductionOrderProductLineUsageRow[];
};

export type QualitySignerOption = {
    id: number;
    name: string;
    job_title: string;
    signature_url: string | null;
};

export type ProductionOrderSetData = SetDataAction<ProductionOrderFormData>;

export type ProductionOrderErrors = FormDataErrors<ProductionOrderFormData>;

/**
 * Resumen de costos de la OP (`ProductionOrderCostSummary` en el servidor): la tarjeta, la tabla de envasado, el PDF y el
 * Excel salen de él. Montos como texto decimal, sin CIF salvo los `*_with_cif`; la pantalla solo los pinta.
 */
export type ProductionOrderCostSummary = {
    /** estimated: pendiente o abierta (lo planeado o lo digitado) · actual: completada (lo guardado). */
    basis: 'estimated' | 'actual';
    /** Completada antes de que la OP guardara su CIF, sin lote ni saldo que lo fijara: CIF del producto al migrar. */
    cif_estimated: boolean;
    bulk: {
        total: string;
        raw_materials: string;
        line_adjustments: string;
        remnants_used: string;
        /** Los lotes de PT usados («Productos a usar»). */
        products_used: string;
    };
    yield_quantity: string;
    unit_cost: string | null;
    unit_cost_with_cif: string | null;
    cost_per_kg: string | null;
    packaged: {
        total: string;
        bulk: string;
        packaging_materials: string;
        total_with_cif: string;
    };
    remnant: {
        quantity: string;
        cost_with_cif: string | null;
        total_with_remnant: string | null;
    } | null;
    /** Por fila del plan de envasado con unidades. */
    packaging: Array<{
        id: number;
        units: string;
        unit_cost: string;
        unit_cost_with_cif: string;
        total_cost: string;
    }>;
    /** Contra la lista de precios de hoy. */
    comparison: {
        reference_unit_cost: string | null;
        reference_difference_percentage: string | null;
        uses_reference_formula: boolean;
        /** null: el producto no tiene margen en la lista. */
        list_margin_percentage: string | null;
        presentations: Array<{
            id: number;
            presentation_label: string | null;
            unit_cost_with_cif: string;
            list_price: string | null;
            list_difference_percentage: string | null;
            real_margin_percentage: string | null;
        }>;
    };
};

export type ProductionOrderPackagingCost =
    ProductionOrderCostSummary['packaging'][number];

export type PreviewCostData = {
    ingredients: Array<{
        id: number;
        unit_cost: FormNumberValue;
        total_cost: FormNumberValue;
        actual_quantity: number;
    }>;
    /** El costo de cada lote usado con lo que quedó tal como se escribe (null: no se puede estimar). */
    products: Array<{ id: number; cost: string | null }>;
    /** El renglón de cada producto en la tabla de consumo: lo que cuestan sus fuentes y ese costo por kilo. */
    product_lines: Array<{
        id: number;
        cost: string | null;
        unit_cost: string | null;
    }>;
    summary: ProductionOrderCostSummary | null;
};

/** El renglón de un producto terminado que la orden lleva como ingrediente: se gasta en kilos, como una MP. */
export type ProductTableRow = {
    line: ProductionOrderProductLine;
    /** Su posición en `product_lines` del formulario (la de sus llaves de error); -1 mientras se sincroniza. */
    index: number;
    actualKg: string | number | null;
    unitCost: string | null | undefined;
    totalCost: string | null | undefined;
};
