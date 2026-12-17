import { formatKind } from '@/lib/formatters';
import { parseDecimal } from '@/lib/numeric-input';

/**
 * Aviso de que el precio de una compra es muy distinto al del último lote; `null` si no hay con qué comparar o es normal.
 * Mientras se escribe (`isTyping`) solo avisa por encima: «1» de «12000» parecería un precio muy bajo, pero lo que ya se pasó
 * seguirá pasado. Solo informa: el servidor acepta cualquier precio. `factor` es `production.purchase_price_warning_factor`.
 */
export function purchasePriceWarning(
    price: string,
    lastLotPrice: string | null | undefined,
    factor: number | undefined,
    isTyping = false,
): string | null {
    const current = parseDecimal(price);
    const last = parseDecimal(lastLotPrice);

    if (!current || !last || !factor) {
        return null;
    }

    const isAbove = current >= last * factor;

    if (!isAbove && (isTyping || current * factor > last)) {
        return null;
    }

    return `Está muy por ${isAbove ? 'encima' : 'debajo'} del último lote (${formatKind(lastLotPrice, 'unitCost')}). Revisa que sea el precio por unidad.`;
}
