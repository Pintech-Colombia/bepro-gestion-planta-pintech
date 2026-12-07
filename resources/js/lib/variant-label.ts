import { formatKind } from '@/lib/formatters';
import { unitSuffix } from '@/lib/product-unit';

/**
 * Presentación con su contenido en la unidad de su producto: «Galón (1 gal)», «Cuñete (25 kg)». Va donde el producto ya
 * se ve al lado (plan de envasado, inventario de PT, bodega), así que no se repite.
 */
export function variantPresentationLabel(
    variant: {
        presentation_label: string;
        presentation_value: number | string;
    },
    unitSymbol: string | null | undefined,
): string {
    return `${variant.presentation_label} (${formatKind(variant.presentation_value, 'quantity')}${unitSuffix({ symbol: unitSymbol })})`;
}
