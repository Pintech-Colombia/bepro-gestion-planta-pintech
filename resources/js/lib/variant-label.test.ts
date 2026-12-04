import { describe, expect, it } from 'vitest';

import { variantPresentationLabel } from './variant-label';

describe('variantPresentationLabel', () => {
    it('muestra la presentación con su contenido en la unidad del producto', () => {
        expect(
            variantPresentationLabel(
                { presentation_label: 'Galón', presentation_value: 1 },
                'gal',
            ),
        ).toBe('Galón (1 gal)');
        expect(
            variantPresentationLabel(
                { presentation_label: 'Cuñete', presentation_value: '25.0000' },
                'kg',
            ),
        ).toBe('Cuñete (25 kg)');
        expect(
            variantPresentationLabel(
                { presentation_label: 'Caja', presentation_value: 1 },
                null,
            ),
        ).toBe('Caja (1)');
    });

    it('formatea el contenido con coma decimal', () => {
        expect(
            variantPresentationLabel(
                { presentation_label: 'Cuarto', presentation_value: '0.2500' },
                'gal',
            ),
        ).toBe('Cuarto (0,25 gal)');
    });
});
