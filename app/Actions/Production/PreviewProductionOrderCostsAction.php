<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Models\ProductionOrder;
use App\Services\DecimalCalculator;
use App\Services\Inventory\FifoStockAllocatorService;
use App\Services\Pricing\ProductionCostCalculatorService;
use App\Services\Production\BatchSourceDrawdown;
use App\Services\Production\ProductionOrderCompletionLines;
use App\Services\Production\ProductionOrderLineUnits;
use App\Services\Production\ProductLineCosts;
use App\Services\Production\RemnantDrawdown;

class PreviewProductionOrderCostsAction
{
    public function __construct(
        private readonly FifoStockAllocatorService $fifoStockAllocator,
        private readonly ProductionCostCalculatorService $productionCostCalculator,
        private readonly DecimalCalculator $calculator,
        private readonly ProductionOrderCompletionLines $completionLines,
        private readonly ProductionOrderLineUnits $lineUnits,
        private readonly RemnantDrawdown $remnantDrawdown,
        private readonly BatchSourceDrawdown $batchSources,
        private readonly ProductLineCosts $productLineCosts,
    ) {}

    /**
     * Lo digitado en la pantalla: las cantidades vienen en la unidad de cada línea.
     *
     * @param  array<int, array{id:int,actual_quantity:string|int|float}>  $ingredients  lo digitado, en la unidad de la línea
     * @param  array<int, array{id:int,actual_units:float|int|string,new_containers_used?:string|int|float|null,labels_used?:string|int|float|null,label_raw_material_id?:int|null}>  $packaging
     * @param  array<int, array{leftover_kg: string|null}>|null  $batchUsage  lo que quedó en un envase abierto, por fuente de lote, tal como se escribe
     * @return array<string, mixed> ver calculate()
     */
    public function execute(ProductionOrder $order, array $ingredients, array $packaging, ?string $remnantQuantity = null, ?array $batchUsage = null): array
    {
        return $this->calculate($order, $this->lineUnits->ingredientsInMaterialUnit($order, $ingredients), $packaging, $remnantQuantity, $batchUsage);
    }

    /**
     * La cuenta, con las cantidades ya en la unidad de la materia prima (lo guardado en la orden, o lo digitado ya
     * convertido). La usan la vista previa y el resumen de costos de una orden abierta o pendiente.
     *
     * @param  array<int, array{id:int,actual_quantity:string|int|float}>  $ingredients  en la unidad de la materia prima
     * @param  array<int, array{id:int,actual_units:float|int|string,new_containers_used?:string|int|float|null,labels_used?:string|int|float|null,label_raw_material_id?:int|null}>  $packaging
     * @param  array<int, array{leftover_kg: string|null}>|null  $batchUsage  id de la fuente de lote => lo que quedó escrito; sin la
     *                                                                        fuente (o null), lo guardado al enviar a revisión
     * @return array{
     *   ingredients: array<int, array{id:int,unit_cost:string,total_cost:string,actual_quantity:float}>,
     *   products: list<array{id:int,cost:string|null}>,
     *   product_lines: list<array{id:int,cost:string|null,unit_cost:string|null}>,
     *   packaging: array<int, array{id:int,product_variant_id:int,actual_units:string,bulk_unit_cost:string,cost_price:string,total_cost:string,equivalent:string}>,
     *   raw_materials_cost: string,
     *   line_adjustments_cost: string,
     *   remnants_cost: string,
     *   products_cost: string,
     *   total_bulk_cost: string,
     *   total_finished_cost: string,
     *   total_equivalent: string,
     *   real_yield: string,
     *   bulk_cost_per_unit: string|null,
     *   cif_percentage: string|null,
     *   remnant_quantity: string|null,
     *   remnant_bulk_cost: string|null
     * }
     */
    public function calculate(ProductionOrder $order, array $ingredients, array $packaging, ?string $remnantQuantity = null, ?array $batchUsage = null): array
    {
        $order->loadMissing([
            'details',
            'packagingPlans.productVariant',
            'product',
            'remnantConsumptions.remnant',
            'batchConsumptions.batch.productionOrder',
        ]);

        $detailsById = $order->details->keyBy('id');
        $ingredientRequirements = [];
        $ingredientRows = [];
        $totalBulkCost = '0';

        foreach ($ingredients as $ingredientData) {
            $detailId = (int) ($ingredientData['id'] ?? 0);
            // Como texto decimal, sin pasar por float (la validación ya descarta negativos y valores fuera de la columna).
            $actualQuantity = $this->calculator->normalize($ingredientData['actual_quantity'] ?? '0');
            $detail = $detailsById->get($detailId);

            if ($detail === null) {
                continue;
            }

            $ingredientMaterialId = (int) $detail->raw_material_id;
            $ingredientRequirements[$ingredientMaterialId] = $this->calculator->add(
                $ingredientRequirements[$ingredientMaterialId] ?? '0',
                $actualQuantity,
                4
            );

            $ingredientRows[] = [
                'id' => $detailId,
                'raw_material_id' => (int) $detail->raw_material_id,
                'actual_quantity' => $actualQuantity,
            ];
        }

        $ingredientUnitCosts = $this->fifoStockAllocator->estimateMaterialUnitCostsForPlanning(
            warehouseId: (int) $order->warehouse_id,
            requirementsByMaterialId: $ingredientRequirements
        );

        $ingredientResults = [];
        $rawMaterialsCost = '0';

        foreach ($ingredientRows as $row) {
            $unitCost = (string) ($ingredientUnitCosts[$row['raw_material_id']] ?? '0');
            $totalCostStr = $this->calculator->mul($row['actual_quantity'], $unitCost, 4);
            $totalBulkCost = $this->calculator->add($totalBulkCost, $totalCostStr, 4);
            $rawMaterialsCost = $this->calculator->add($rawMaterialsCost, $totalCostStr, 4);

            $ingredientResults[] = [
                'id' => $row['id'],
                'actual_quantity' => (float) $row['actual_quantity'],
                'unit_cost' => $unitCost,
                'total_cost' => $totalCostStr,
            ];
        }

        $order->loadMissing('lineAdjustments');
        $adjustmentRequirements = [];
        $lineAdjustmentsCost = '0';

        foreach ($order->lineAdjustments as $adjustment) {
            $adjustmentMaterialId = (int) $adjustment->raw_material_id;
            $adjustmentRequirements[$adjustmentMaterialId] = $this->calculator->add(
                $adjustmentRequirements[$adjustmentMaterialId] ?? '0',
                (string) $adjustment->quantity,
                4
            );
        }

        if ($adjustmentRequirements !== []) {
            // Al completar, los ajustes salen después de la fórmula: de una MP que está en las dos, los lotes que la fórmula
            // gasta ya no están. Se estima lo de las dos juntas y el ajuste es lo que suma sobre lo de la fórmula sola.
            $combinedRequirements = $ingredientRequirements;

            foreach ($adjustmentRequirements as $materialId => $quantity) {
                $combinedRequirements[$materialId] = $this->calculator->add($combinedRequirements[$materialId] ?? '0', (string) $quantity, 4);
            }

            $combinedCosts = $this->fifoStockAllocator->estimateMaterialCostsForPlanning(
                warehouseId: (int) $order->warehouse_id,
                requirementsByMaterialId: $combinedRequirements
            );
            $ingredientCosts = $this->fifoStockAllocator->estimateMaterialCostsForPlanning(
                warehouseId: (int) $order->warehouse_id,
                requirementsByMaterialId: array_intersect_key($ingredientRequirements, $adjustmentRequirements)
            );

            foreach (array_keys($adjustmentRequirements) as $materialId) {
                $adjustmentCostStr = $this->calculator->sub($combinedCosts[$materialId] ?? '0', $ingredientCosts[$materialId] ?? '0', 4);
                $totalBulkCost = $this->calculator->add($totalBulkCost, $adjustmentCostStr, 4);
                $lineAdjustmentsCost = $this->calculator->add($lineAdjustmentsCost, $adjustmentCostStr, 4);
            }
        }

        // Una línea planeada todavía no tiene costo: se estima con la misma regla con que se aplicará al completar.
        $remnantsCost = '0';

        foreach ($order->remnantConsumptions as $consumption) {
            $remnantCost = $this->remnantDrawdown->lineCost($consumption);

            if ($remnantCost !== null) {
                $totalBulkCost = $this->calculator->add($totalBulkCost, (string) $remnantCost, 4);
                $remnantsCost = $this->calculator->add($remnantsCost, (string) $remnantCost, 4);
            }
        }

        // Los lotes de PT usados, con la misma regla con que se aplicarán al completar: unidades × costo de traslado,
        // menos lo que vuelve al saldo de origen (lo que se está escribiendo, o lo guardado). Sin estimado (null), la fuente
        // no suma y la pantalla lo dice en su fila.
        $productsCost = '0';
        $productRows = [];

        foreach ($order->batchConsumptions->sortBy('id') as $source) {
            $sourceCost = $this->batchSources->lineCost($source, $batchUsage[$source->id] ?? null);
            $productRows[] = ['id' => (int) $source->id, 'cost' => $sourceCost];

            if ($sourceCost !== null) {
                $totalBulkCost = $this->calculator->add($totalBulkCost, $sourceCost, 4);
                $productsCost = $this->calculator->add($productsCost, $sourceCost, 4);
            }
        }

        $costDistribution = $this->productionCostCalculator->calculateDistributedBulkCosts(
            order: $order,
            packagingData: $packaging,
            totalBulkCost: $totalBulkCost,
            remnantQuantity: $remnantQuantity
        );
        $distributedBulkCosts = $costDistribution['distributedCosts'];
        $globalBulkCostPerUnit = $costDistribution['bulkCostPerUnit'];

        $cifPercentage = $order->product?->cif_percentage !== null
            ? (string) $order->product->cif_percentage
            : null;

        $remnantBulkCost = null;

        // La misma lectura de «hay saldo» que al completar: la vista previa no puede mostrar un costo y el cierre firmar otro.
        if ($this->completionLines->hasRemnant($remnantQuantity) && $globalBulkCostPerUnit !== null) {
            $remnantUnitCost = $this->productionCostCalculator->transferCost($globalBulkCostPerUnit, $cifPercentage);

            $remnantBulkCost = $this->calculator->mul($remnantUnitCost, $remnantQuantity, 4);
        }

        $plansById = $order->packagingPlans->keyBy('id');
        $packagingRequirements = [];
        $packagingRows = [];

        foreach ($packaging as $packagingData) {
            $planId = (int) ($packagingData['id'] ?? 0);
            // Como texto: el JSON trae floats y bcmath no acepta «1.0E-5».
            $actualUnits = $this->calculator->normalize($packagingData['actual_units'] ?? '0');
            $plan = $plansById->get($planId);

            if ($plan === null || ! $this->calculator->isPositive($actualUnits)) {
                continue;
            }

            // Empaque (3.7) con la misma regla que al completar; aquí también cuenta lo que el operario aún no guardó.
            $requested = collect($packagingData)
                ->only(['new_containers_used', 'label_raw_material_id', 'labels_used'])
                ->map(fn ($value) => is_float($value) ? $this->calculator->normalize($value) : $value)
                ->all();
            $consumption = $plan->packagingConsumption($actualUnits, $requested);

            foreach ([[$consumption['package_id'], $consumption['new_containers']], [$consumption['label_id'], $consumption['labels_used']]] as [$materialId, $quantity]) {
                if ($materialId !== null && $quantity !== null) {
                    $packagingRequirements[$materialId] = $this->calculator->add($packagingRequirements[$materialId] ?? '0', $quantity, 4);
                }
            }

            $packagingRows[] = [
                'id' => $planId,
                'actual_units' => $actualUnits,
                'product_variant_id' => (int) $plan->product_variant_id,
                'presentation_value' => (string) $plan->productVariant->presentation_value,
                'package_raw_material_id' => $consumption['package_id'],
                'new_containers' => $consumption['new_containers'] ?? '0',
                'label_raw_material_id' => $consumption['label_id'],
                'labels_used' => $consumption['labels_used'] ?? '0',
            ];
        }

        $packagingUnitCosts = $this->fifoStockAllocator->estimateMaterialUnitCostsForPlanning(
            warehouseId: (int) $order->warehouse_id,
            requirementsByMaterialId: $packagingRequirements
        );

        $packagingResults = [];
        $totalFinishedCost = '0';

        foreach ($packagingRows as $row) {
            $variantBulkCost = (string) ($distributedBulkCosts[$row['product_variant_id']] ?? '0');
            $materialCost = fn (?int $materialId, string $quantity): string => $materialId !== null
                ? $this->calculator->mul($quantity, (string) ($packagingUnitCosts[$materialId] ?? '0'), 4)
                : '0';
            // Envases nuevos y etiquetas, repartidos entre las unidades envasadas.
            $packagingTotalCost = $this->calculator->add(
                $materialCost($row['package_raw_material_id'], $row['new_containers']),
                $materialCost($row['label_raw_material_id'], $row['labels_used']),
                4
            );
            $packagingUnitCost = $this->calculator->div($packagingTotalCost, (string) $row['actual_units'], 4);

            $costPrice = $this->calculator->add($variantBulkCost, $packagingUnitCost, 4);
            $totalCostStr = $this->calculator->mul((string) $row['actual_units'], $costPrice, 4);
            $equivalentStr = $this->calculator->mul((string) $row['actual_units'], (string) $row['presentation_value'], 4);

            $totalFinishedCost = $this->calculator->add($totalFinishedCost, $totalCostStr, 4);

            $packagingResults[] = [
                'id' => $row['id'],
                'product_variant_id' => $row['product_variant_id'],
                'actual_units' => $row['actual_units'],
                // El granel de una unidad: el resto del costo unitario son el envase y la etiqueta.
                'bulk_unit_cost' => $variantBulkCost,
                'cost_price' => $costPrice,
                'total_cost' => $totalCostStr,
                'equivalent' => $equivalentStr,
            ];
        }

        return [
            'ingredients' => $ingredientResults,
            'products' => $productRows,
            // El renglón de cada producto en la tabla de consumo, con lo que quedó escrito: la misma cuenta del detalle.
            'product_lines' => collect($this->productLineCosts->forOrder($order, true, $batchUsage))
                ->map(fn (array $row, int $lineId): array => ['id' => $lineId, 'cost' => $row['cost'], 'unit_cost' => $row['unit_cost']])
                ->values()
                ->all(),
            'packaging' => $packagingResults,
            'raw_materials_cost' => $rawMaterialsCost,
            'line_adjustments_cost' => $lineAdjustmentsCost,
            'remnants_cost' => $remnantsCost,
            'products_cost' => $productsCost,
            'total_bulk_cost' => $totalBulkCost,
            'total_finished_cost' => $totalFinishedCost,
            'total_equivalent' => $this->completionLines->packagedEquivalent($order, $packaging),
            'real_yield' => $this->completionLines->realYield($order, $packaging, $remnantQuantity),
            'bulk_cost_per_unit' => $globalBulkCostPerUnit,
            'cif_percentage' => $cifPercentage,
            'remnant_quantity' => $this->completionLines->hasRemnant($remnantQuantity) ? $remnantQuantity : null,
            'remnant_bulk_cost' => $remnantBulkCost,
        ];
    }
}
