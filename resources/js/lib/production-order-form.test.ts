import { describe, expect, it } from 'vitest';

import {
    initialProductionOrderFormData,
    normalizeProductionOrderFormData,
} from '@/lib/production-order-form';
import type {
    ProductionOrder,
    ProductionOrderFormData,
} from '@/types/production-orders';

const baseData = {
    viscosity_ku: '',
    grinding_hg: '',
    quality_solids: '',
    spillage_quantity: '',
    kg_per_product_unit: '3,8',
    remnant_quantity_kg: '',
    ingredients: [],
    packaging: [],
    product_lines: [],
    batch_consumptions: [],
} as unknown as ProductionOrderFormData;

describe('normalizeProductionOrderFormData', () => {
    it('envía los kilos de los productos con punto decimal', () => {
        const payload = normalizeProductionOrderFormData({
            ...baseData,
            product_lines: [{ id: 7, actual_kg: '2,5' }],
        });

        expect(payload.product_lines).toEqual([{ id: 7, actual_kg: '2.5' }]);
        expect(payload.kg_per_product_unit).toBe('3.8');
    });

    it('solo envía lo que quedó en el cuñete cuando la respuesta es sí', () => {
        const payload = normalizeProductionOrderFormData({
            ...baseData,
            batch_consumptions: [
                { id: 1, units: 3, has_leftover: true, leftover_kg: '1,2' },
                { id: 2, units: 1, has_leftover: false, leftover_kg: '4' },
            ],
        });

        expect(payload.batch_consumptions).toEqual([
            { id: 1, units: 3, has_leftover: true, leftover_kg: '1.2' },
            { id: 2, units: 1, has_leftover: false, leftover_kg: null },
        ]);
    });

    it('deja vacíos los envases y etiquetas sin escribir (tantos como lo envasado)', () => {
        const payload = normalizeProductionOrderFormData({
            ...baseData,
            packaging: [
                {
                    id: 3,
                    actual_units: '20',
                    new_containers_used: '',
                    label_raw_material_id: null,
                    labels_used: '',
                },
            ],
        } as unknown as ProductionOrderFormData);

        expect(payload.packaging).toEqual([
            {
                id: 3,
                actual_units: '20',
                new_containers_used: null,
                label_raw_material_id: null,
                labels_used: null,
            },
        ]);
    });
});

describe('initialProductionOrderFormData', () => {
    const kilogramOrder = (status: string) =>
        ({
            status,
            kg_per_product_unit: '1.3500',
            product: {
                unit: {
                    name: 'Kilogramo',
                    symbol: 'kg',
                    kg_per_unit: '1.0000',
                },
            },
        }) as unknown as ProductionOrder;

    it('en una orden abierta de un producto en kilos toma el peso fijo de la unidad', () => {
        expect(
            initialProductionOrderFormData(kilogramOrder('in_progress'))
                .kg_per_product_unit,
        ).toBe('1.0000');
    });

    it('una orden cerrada conserva el peso que usó', () => {
        expect(
            initialProductionOrderFormData(kilogramOrder('completed'))
                .kg_per_product_unit,
        ).toBe('1.3500');
    });
});
