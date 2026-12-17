import { describe, expect, it } from 'vitest';
import { purchasePriceWarning } from '@/lib/purchase-price';

describe('purchasePriceWarning', () => {
    it.each([
        ['el doble exacto', '24000', 'encima'],
        ['un cero de más', '120000', 'encima'],
        ['la mitad exacta', '6000', 'debajo'],
        ['con coma decimal', '5999,99', 'debajo'],
    ])('avisa con %s', (_case, price, direction) => {
        expect(purchasePriceWarning(price, '12000.0000', 2)).toContain(
            `muy por ${direction} del último lote ($12.000)`,
        );
    });

    it.each([
        ['un precio parecido', '13500', '12000.0000'],
        ['casi el doble', '23999,99', '12000.0000'],
        ['poco más de la mitad', '6000,01', '12000.0000'],
        ['el campo vacío', '', '12000.0000'],
        ['la primera compra', '12000', null],
        ['un último lote en 0', '12000', '0.0000'],
    ])('no avisa con %s', (_case, price, last) => {
        expect(purchasePriceWarning(price, last, 2)).toBeNull();
    });

    it('mientras se escribe solo avisa por encima', () => {
        expect(purchasePriceWarning('12', '12000.0000', 2, true)).toBeNull();
        expect(purchasePriceWarning('120000', '12000.0000', 2, true)).toContain(
            'encima',
        );
    });
});
