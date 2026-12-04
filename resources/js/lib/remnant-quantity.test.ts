import { describe, expect, it } from 'vitest';

import { remnantQuantityForDisplay } from '@/lib/remnant-quantity';

describe('remnantQuantityForDisplay', () => {
    it('divide los kilos entre el peso por galón', () => {
        expect(remnantQuantityForDisplay('2,5', '4,7')).toBeCloseTo(0.5319, 4);
        expect(remnantQuantityForDisplay(3, '4.5')).toBeCloseTo(0.6667, 4);
    });

    it('sin peso por galón no hay galones', () => {
        expect(remnantQuantityForDisplay('2,5', '')).toBeNull();
        expect(remnantQuantityForDisplay('2,5', null)).toBeNull();
    });

    it('con 0 no hay galones', () => {
        expect(remnantQuantityForDisplay('0', '4,7')).toBeNull();
        expect(remnantQuantityForDisplay('', '4,7')).toBeNull();
        expect(remnantQuantityForDisplay('2,5', '0')).toBeNull();
    });
});
