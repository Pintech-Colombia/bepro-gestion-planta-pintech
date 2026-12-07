import { describe, expect, it } from 'vitest';

import {
    formatKgPerUnit,
    isKilogramUnit,
    kgPerUnitLabel,
    unitNoun,
} from '@/lib/product-unit';

const gallon = { name: 'Galón', symbol: 'gal' };

describe('product-unit', () => {
    it('nombra la unidad en minúscula y cae en «unidad» sin ella', () => {
        expect(unitNoun(gallon)).toBe('galón');
        expect(unitNoun({ name: '  ' })).toBe('unidad');
        expect(unitNoun(null)).toBe('unidad');
    });

    it('arma el rótulo del peso por unidad con el símbolo', () => {
        expect(kgPerUnitLabel(gallon)).toBe('Peso por galón (kg/gal)');
        expect(kgPerUnitLabel(gallon, 'de referencia')).toBe(
            'Peso por galón de referencia (kg/gal)',
        );
        expect(kgPerUnitLabel(null)).toBe('Peso por unidad (kg)');
    });

    it('escribe el peso con la unidad del producto', () => {
        expect(formatKgPerUnit('1.0000', 'kg')).toBe('1 kg/kg');
        expect(formatKgPerUnit('1.3500', null)).toBe('1,35 kg');
    });
});

describe('isKilogramUnit', () => {
    it('solo el kilo: el gramo y el galón tienen equivalencia propia', () => {
        expect(isKilogramUnit({ kg_per_unit: '1.0000' })).toBe(true);
        expect(isKilogramUnit({ kg_per_unit: '0.0010' })).toBe(false);
        expect(isKilogramUnit({ kg_per_unit: null })).toBe(false);
        expect(isKilogramUnit(null)).toBe(false);
    });
});
