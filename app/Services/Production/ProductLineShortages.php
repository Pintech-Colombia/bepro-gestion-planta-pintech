<?php

declare(strict_types=1);

namespace App\Services\Production;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderProductLine;
use App\Services\AvailableBatchesService;
use App\Services\AvailableRemnantsService;
use App\Services\DecimalCalculator;

/**
 * Lo que falta de cada producto terminado que la OP lleva como ingrediente, al crearla: el hermano de
 * `FifoStockAllocatorService::stockShortages` para las líneas de producto. Avisa, no impide crear (la orden nace sin
 * fuentes; lo que no deja enviar ni completar es una línea de la fórmula sin ninguna).
 *
 * Por producto, en kilos y en la bodega de la orden: requerido = lo planeado de sus líneas de la fórmula; disponible =
 * los kilos libres de sus saldos (sin lo planeado en órdenes abiertas) + las unidades libres de sus lotes (sin lo
 * comprometido) × kilos por unidad. Un lote sin peso por galón no suma kilos: `has_unknown_kg` lo avisa. Las líneas
 * agregadas no cuentan: nacen sin plan.
 *
 * @phpstan-type ProductShortage array{
 *   product_id: int,
 *   name: string,
 *   unit: string,
 *   required: string,
 *   available: string,
 *   remnants_kg: string,
 *   lots_kg: string,
 *   has_unknown_kg: bool,
 *   missing: string
 * }
 */
class ProductLineShortages
{
    public function __construct(
        private readonly DecimalCalculator $calculator,
        private readonly AvailableRemnantsService $availableRemnants,
        private readonly AvailableBatchesService $availableBatches,
    ) {}

    /**
     * @return list<ProductShortage>
     */
    public function forOrder(ProductionOrder $order): array
    {
        $required = $this->requiredKg($order);

        if ($required === []) {
            return [];
        }

        $remnantsKg = [];
        foreach ($this->availableRemnants->forOrder($order) as $remnant) {
            $productId = $remnant['product_id'];
            $remnantsKg[$productId] = $this->calculator->add($remnantsKg[$productId] ?? '0', $remnant['available_quantity_kg'], 4);
        }

        $lotsKg = [];
        $unknownKg = [];
        foreach ($this->availableBatches->forOrder($order, includeCosts: false) as $batch) {
            $productId = $batch['product_id'];

            if ($batch['kg_per_unit'] === null) {
                $unknownKg[$productId] = true;

                continue;
            }

            $lotsKg[$productId] = $this->calculator->add(
                $lotsKg[$productId] ?? '0',
                $this->calculator->mul($batch['free_units'], $batch['kg_per_unit'], 4),
                4,
            );
        }

        // Lo que esta misma orden ya reservó (al editarla pendiente) también está disponible para ella: los saldos y lotes
        // libres ya lo descuentan como planeado en una orden abierta. Al crearla no tiene fuentes.
        foreach ($this->reservedByProduct($order) as $productId => $reserved) {
            $remnantsKg[$productId] = $this->calculator->add($remnantsKg[$productId] ?? '0', $reserved['remnants'], 4);
            $lotsKg[$productId] = $this->calculator->add($lotsKg[$productId] ?? '0', $reserved['lots'], 4);
            $unknownKg[$productId] = ($unknownKg[$productId] ?? false) || $reserved['unknown'];
        }

        $shortages = [];

        foreach ($required as $productId => $product) {
            $remnants = $remnantsKg[$productId] ?? '0.0000';
            $lots = $lotsKg[$productId] ?? '0.0000';
            $available = $this->calculator->add($remnants, $lots, 4);

            if ($this->calculator->cmp($available, $product['required'], 4) >= 0) {
                continue;
            }

            $shortages[] = [
                'product_id' => $productId,
                'name' => $product['name'],
                'unit' => 'kg',
                'required' => $product['required'],
                'available' => $available,
                'remnants_kg' => $remnants,
                'lots_kg' => $lots,
                'has_unknown_kg' => $unknownKg[$productId] ?? false,
                'missing' => $this->calculator->sub($product['required'], $available, 4),
            ];
        }

        return $shortages;
    }

    /**
     * Al bajar la cantidad de una orden pendiente, los productos que quedaron con fuentes de más: las que sobran se pueden
     * soltar para otra orden. Solo cuando sobra al menos una unidad entera de sus lotes (los cuñetes van enteros: 468 kg
     * para 462 no es soltable) o, si solo tiene saldos, cualquier kilo. Un lote sin peso no deja medirlo: no avisa.
     *
     * @return list<array{name: string, reserved: string, planned: string}>
     */
    public function overReserved(ProductionOrder $order): array
    {
        $required = $this->requiredKg($order);
        $over = [];

        foreach ($this->reservedByProduct($order) as $productId => $reserved) {
            if (! isset($required[$productId]) || $reserved['unknown']) {
                continue;
            }

            $total = $this->calculator->add($reserved['remnants'], $reserved['lots'], 4);
            $excess = $this->calculator->sub($total, $required[$productId]['required'], 4);
            $releasable = $reserved['smallest_unit_kg'] === null
                ? $this->calculator->isPositive($excess)
                : $this->calculator->cmp($excess, $reserved['smallest_unit_kg'], 4) >= 0;

            if ($releasable) {
                $over[] = ['name' => $required[$productId]['name'], 'reserved' => $total, 'planned' => $required[$productId]['required']];
            }
        }

        return $over;
    }

    /**
     * Lo planeado de cada producto en sus líneas de la fórmula. Las agregadas no cuentan: nacen sin plan.
     *
     * @return array<int, array{name: string, required: string}>
     */
    private function requiredKg(ProductionOrder $order): array
    {
        $order->load('productLines.product:id,name');

        $required = [];

        foreach ($order->productLines as $line) {
            /** @var ProductionOrderProductLine $line */
            if ($line->planned_kg === null || ! $this->calculator->isPositive((string) $line->planned_kg)) {
                continue;
            }

            $productId = (int) $line->product_id;
            $required[$productId] ??= ['name' => (string) $line->product?->name, 'required' => '0'];
            $required[$productId]['required'] = $this->calculator->add($required[$productId]['required'], (string) $line->planned_kg, 4);
        }

        return $required;
    }

    /**
     * Lo que la orden ya tiene planeado por producto: kilos de sus saldos y de sus lotes (unidades × kilos por unidad del
     * lote), si algún lote no tiene peso y los kilos de la unidad más chica de sus lotes.
     *
     * @return array<int, array{remnants: string, lots: string, unknown: bool, smallest_unit_kg: string|null}>
     */
    private function reservedByProduct(ProductionOrder $order): array
    {
        $reserved = [];

        $lines = $order->productLines()
            ->with([
                'remnantConsumptions' => fn ($query) => $query->planned(),
                'batchConsumptions' => fn ($query) => $query->whereNull('applied_at'),
                'batchConsumptions.batch.productVariant',
                'batchConsumptions.batch.productionOrder',
            ])
            ->get();

        foreach ($lines as $line) {
            /** @var ProductionOrderProductLine $line */
            $productId = (int) $line->product_id;

            foreach ($line->remnantConsumptions as $remnant) {
                $reserved[$productId] ??= ['remnants' => '0', 'lots' => '0', 'unknown' => false, 'smallest_unit_kg' => null];
                $reserved[$productId]['remnants'] = $this->calculator->add($reserved[$productId]['remnants'], (string) $remnant->quantity_kg, 4);
            }

            foreach ($line->batchConsumptions as $source) {
                $reserved[$productId] ??= ['remnants' => '0', 'lots' => '0', 'unknown' => false, 'smallest_unit_kg' => null];
                // Mientras está planeada no guarda sus kilos por unidad: se leen del lote, como en la lista de libres.
                $kgPerUnit = $source->batch?->kgPerUnit();

                if ($kgPerUnit === null) {
                    $reserved[$productId]['unknown'] = true;

                    continue;
                }

                $reserved[$productId]['lots'] = $this->calculator->add(
                    $reserved[$productId]['lots'],
                    $this->calculator->mul((string) $source->units, $kgPerUnit, 4),
                    4,
                );
                $smallest = $reserved[$productId]['smallest_unit_kg'];
                $reserved[$productId]['smallest_unit_kg'] = $smallest === null || $this->calculator->cmp($kgPerUnit, $smallest, 4) < 0
                    ? $kgPerUnit
                    : $smallest;
            }
        }

        return $reserved;
    }
}
