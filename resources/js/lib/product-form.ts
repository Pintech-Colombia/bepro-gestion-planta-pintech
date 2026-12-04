import { HEGMAN_LIMITS, NUMBER_TYPES } from '@/lib/number-types';
import type { DecimalLimits } from '@/lib/numeric-input';

// Los topes de cada columna (NumberType): los rangos de calidad son numeric(4,1), con la molienda en la escala Hegman
// (0 a 8); CIF y umbral, numeric(5,2). El CIF es un recargo y puede pasar de 100 %. El peso por galón de referencia,
// numeric(10,4), como la densidad de la OP.
const QUALITY_RANGE: DecimalLimits = NUMBER_TYPES.quality;
const PERCENTAGE: DecimalLimits = NUMBER_TYPES.percentage;
const DENSITY: DecimalLimits = NUMBER_TYPES.density;

/** Campos decimales del formulario de producto (crear y editar), con los topes que se pasan a `<DecimalInput>`. */
export const PRODUCT_DECIMAL_LIMITS = {
    cif_percentage: PERCENTAGE,
    price_threshold: PERCENTAGE,
    reference_kg_per_product_unit: DENSITY,
    quality_viscosity_lower: QUALITY_RANGE,
    quality_viscosity_upper: QUALITY_RANGE,
    quality_fineness_lower: HEGMAN_LIMITS,
    quality_fineness_upper: HEGMAN_LIMITS,
    quality_solids_lower: QUALITY_RANGE,
    quality_solids_upper: QUALITY_RANGE,
} satisfies Record<string, DecimalLimits>;

/** Los mismos campos: se convierten al enviar con `withDecimalPayloads`. */
export const PRODUCT_DECIMAL_FIELDS = Object.keys(
    PRODUCT_DECIMAL_LIMITS,
) as (keyof typeof PRODUCT_DECIMAL_LIMITS)[];

/**
 * Con una unidad de peso el producto no lleva peso de referencia (sus kilos por unidad son los de la unidad): lo que se
 * escribió antes de cambiar de unidad se conserva en pantalla, por si se vuelve a la anterior, pero no se envía.
 */
export function withoutFixedUnitReference<
    T extends {
        unit_of_measure_id: string;
        reference_kg_per_product_unit: string;
    },
>(form: T, units: { id: number; kg_per_unit: string | null }[]): T {
    const unit = units.find(
        (option) => String(option.id) === form.unit_of_measure_id,
    );

    return unit?.kg_per_unit != null
        ? { ...form, reference_kg_per_product_unit: '' }
        : form;
}
