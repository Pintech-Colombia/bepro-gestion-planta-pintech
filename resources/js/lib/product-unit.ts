import { formatNumber } from '@/lib/formatters';

/**
 * La unidad de un producto como la manda el servidor (`UnitOfMeasure::asProductUnit`): la fórmula, la OP, el contenido de
 * las presentaciones y el saldo van en ella. `kg_per_unit` son sus kilos por unidad si es de peso (1 en kg): entonces
 * nadie los digita.
 */
export type ProductUnit = {
    id?: number;
    name: string;
    symbol: string;
    kg_per_unit: string | null;
};

/** «galón», «kilogramo»; «unidad» si el producto no tiene unidad. */
export function unitNoun(unit?: { name?: string | null } | null): string {
    const name = unit?.name?.trim().toLocaleLowerCase('es');

    return name ? name : 'unidad';
}

/** «Peso por galón (kg/gal)», «Peso por galón de referencia (kg/gal)»; «Peso por unidad (kg)» sin unidad. */
export function kgPerUnitLabel(
    unit?: Pick<ProductUnit, 'name' | 'symbol'> | null,
    qualifier = '',
): string {
    const noun = qualifier ? `${unitNoun(unit)} ${qualifier}` : unitNoun(unit);

    return `Peso por ${noun} (${unit ? `kg/${unit.symbol}` : 'kg'})`;
}

/** «1,3 kg/gal», con el símbolo de la unidad del producto. */
export function formatKgPerUnit(
    value: number | string,
    symbol?: string | null,
): string {
    const kilos = formatNumber(value, {
        maxDecimals: 4,
        trimTrailingZeros: true,
    });

    return symbol ? `${kilos} kg/${symbol}` : `${kilos} kg`;
}

/** « gal» para escribir después de una cantidad; vacío si el producto no tiene unidad. */
export function unitSuffix(unit?: { symbol?: string | null } | null): string {
    return unit?.symbol ? ` ${unit.symbol}` : '';
}

/**
 * Si la unidad del producto es el kilo (1 kg por unidad): sus cantidades ya están en kilos, así que una equivalencia
 * «≈ 5 kg» al lado de «5 kg» sobra. Un gramo no cuenta: 5000 g no son 5 kg escritos igual.
 */
export function isKilogramUnit(
    unit?: { kg_per_unit?: string | null } | null,
): boolean {
    return unit?.kg_per_unit != null && Number(unit.kg_per_unit) === 1;
}
