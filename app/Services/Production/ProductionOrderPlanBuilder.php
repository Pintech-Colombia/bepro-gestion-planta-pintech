<?php

declare(strict_types=1);

namespace App\Services\Production;

use App\Enums\NumberType;
use App\Exceptions\StockShortageException;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderDetail;
use App\Models\Warehouse;
use App\Services\DecimalCalculator;
use App\Services\Formulas\FormulaService;
use App\Services\Inventory\FifoStockAllocatorService;
use Illuminate\Validation\ValidationException;

/**
 * El plan de una OP a partir de su fórmula y su cantidad: las líneas de materia prima con su costo estimado y el aviso de
 * faltantes. Lo usan crear la orden y editarla mientras está pendiente, para que las dos armen el plan con la misma regla.
 */
class ProductionOrderPlanBuilder
{
    public function __construct(
        private readonly FifoStockAllocatorService $fifoStockAllocator,
        private readonly FormulaService $formulaService,
        private readonly DecimalCalculator $calculator,
        private readonly ProductLineShortages $productLineShortages,
    ) {}

    /**
     * Bloqueo compartido: si alguien desactiva el producto o la bodega a la vez (lockForUpdate sobre la misma fila), una
     * de las dos operaciones espera a la otra y ve su resultado (docs/POLITICA_ELIMINACION.md §3.1).
     */
    public function ensureStillActive(int $productId, int $warehouseId): void
    {
        $productActive = Product::query()->whereKey($productId)->where('is_active', true)->sharedLock()->first(['id']) !== null;
        $warehouseActive = Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->sharedLock()->first(['id']) !== null;

        if (! $productActive) {
            throw ValidationException::withMessages(['product_id' => __('El producto se desactivó mientras se guardaba la orden.')]);
        }

        if (! $warehouseActive) {
            throw ValidationException::withMessages(['warehouse_id' => __('La bodega se desactivó mientras se guardaba la orden.')]);
        }
    }

    /**
     * La fórmula y sus líneas se leen después del bloqueo del producto: desactivarla o editar sus líneas también lo
     * bloquean (acciones de fórmulas), así que la orden ve lo ya guardado y no una versión vieja.
     */
    public function stillActiveFormula(int $formulaId, int $productId): Formula
    {
        $formula = Formula::query()
            ->whereKey($formulaId)
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->with(['details.unitOfMeasure', 'details.rawMaterial.unitOfMeasure', 'details.product'])
            ->first();

        if ($formula === null) {
            throw ValidationException::withMessages(['formula_id' => __('La fórmula se desactivó mientras se guardaba la orden.')]);
        }

        return $formula;
    }

    /**
     * Crea las líneas de materia prima de la orden (las de producto van a «Productos a usar», `ProductLinePlanner`), con
     * la equivalencia de su unidad y el costo estimado en la bodega. Devuelve lo requerido por materia prima.
     *
     * @return array<int, string>
     */
    public function createMaterialLines(ProductionOrder $order, Formula $formula, string $quantity, int $warehouseId): array
    {
        $requirementsByMaterialId = [];
        $computedDetails = [];

        foreach ($formula->details->reject(fn (FormulaDetail $detail): bool => $detail->isProductLine()) as $detail) {
            $materialId = (int) $detail->raw_material_id;
            ['planned_quantity' => $detailTotal, 'conversion_factor' => $factor] = $this->formulaService->orderLineRequirement($detail, $quantity);

            // La fórmula por unidad × la cantidad de la OP: cada uno cabe en su regla, el producto puede no caber. Crear la
            // orden no exige stock, así que nada más lo frena antes.
            NumberType::Quantity->ensureFits(
                $detailTotal,
                'quantity',
                __('La cantidad de :code para esta orden no cabe en el registro. Revisa la cantidad a producir.', [
                    'code' => $detail->rawMaterial->code,
                ]),
            );

            $requirementsByMaterialId[$materialId] = isset($requirementsByMaterialId[$materialId])
                ? $this->calculator->add($requirementsByMaterialId[$materialId], $detailTotal, 4)
                : $detailTotal;

            $computedDetails[] = [
                'detail' => $detail,
                'planned_quantity' => $detailTotal,
                'conversion_factor' => $factor,
            ];
        }

        $estimatedUnitCosts = $this->fifoStockAllocator->estimateMaterialUnitCostsForPlanning(
            warehouseId: $warehouseId,
            requirementsByMaterialId: $requirementsByMaterialId
        );

        foreach ($computedDetails as $computed) {
            $detail = $computed['detail'];
            $plannedQuantity = $computed['planned_quantity'];
            $estimatedUnitCost = (string) ($estimatedUnitCosts[(int) $detail->raw_material_id] ?? '0');
            $totalCost = $this->calculator->mul($plannedQuantity, $estimatedUnitCost, 4);

            NumberType::Money->ensureFits(
                $totalCost,
                'quantity',
                __('El costo de :code para esta orden no cabe en el registro. Revisa la cantidad a producir.', [
                    'code' => $detail->rawMaterial->code,
                ]),
            );

            ProductionOrderDetail::create([
                'production_order_id' => $order->id,
                'raw_material_id' => $detail->raw_material_id,
                'batch_id' => null,
                'step_order' => $detail->step_order,
                'planned_quantity' => $plannedQuantity,
                // Se guarda la equivalencia usada: la OP no depende de que la unidad cambie en el catálogo.
                'conversion_factor' => $computed['conversion_factor'],
                'unit_cost' => $estimatedUnitCost,
                'total_cost' => $totalCost,
            ]);
        }

        return $requirementsByMaterialId;
    }

    /**
     * Al final del plan: lo que impide guardarlo se avisa antes de preguntar si se acepta lo que falta. El plan no exige
     * stock, porque puede usar saldo y gastar menos que la fórmula: lo que no deja completar es el consumo real. Lo mismo
     * con el producto terminado que lleva la fórmula: saldos y lotes libres de la bodega.
     *
     * @param  array<int, string>  $requirementsByMaterialId
     *
     * @throws StockShortageException si falta algo y no se aceptó: quien llama deshace la transacción
     */
    public function ensureStockOrConfirmed(ProductionOrder $order, array $requirementsByMaterialId, int $warehouseId, bool $confirmed): void
    {
        if ($confirmed) {
            return;
        }

        $shortages = $this->fifoStockAllocator->stockShortages($requirementsByMaterialId, $warehouseId);
        $productShortages = $this->productLineShortages->forOrder($order);

        if ($shortages !== [] || $productShortages !== []) {
            throw new StockShortageException($shortages, $productShortages);
        }
    }
}
