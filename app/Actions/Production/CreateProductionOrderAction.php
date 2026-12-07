<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Enums\ProductionOrderStatus;
use App\Exceptions\StockShortageException;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderPackagingPlan;
use App\Services\Production\ProductionOrderPlanBuilder;
use App\Services\Production\ProductLinePlanner;
use App\Services\YearlySequenceNumberGenerator;
use Illuminate\Support\Facades\DB;

class CreateProductionOrderAction
{
    private const ORDER_NUMBER_LOCK_KEY = 801337;

    public function __construct(
        private readonly ProductionOrderPlanBuilder $plan,
        private readonly YearlySequenceNumberGenerator $sequence,
        private readonly ProductLinePlanner $productLines,
    ) {}

    /**
     * @param  array{
     *   product_id:int,
     *   formula_id:int,
     *   warehouse_id:int,
     *   quantity:float|int|string,
     *   planned_date:mixed,
     *   notes?:string|null,
     *   color?:string|null,
     *   packaging?:array<int, array{product_variant_id:int, planned_units:float|int}>,
     *   confirm_stock_shortage?:bool|int|string
     * }  $data
     *
     * @throws StockShortageException si falta materia prima y no se aceptó: no queda nada guardado
     */
    public function execute(array $data, int $userId): ProductionOrder
    {
        return DB::transaction(function () use ($data, $userId): ProductionOrder {
            $quantity = (string) $data['quantity'];
            $warehouseId = (int) $data['warehouse_id'];

            $this->plan->ensureStillActive((int) $data['product_id'], $warehouseId);
            $formula = $this->plan->stillActiveFormula((int) $data['formula_id'], (int) $data['product_id']);

            $order = ProductionOrder::create([
                'product_id' => $data['product_id'],
                'formula_id' => $data['formula_id'],
                'warehouse_id' => $warehouseId,
                'quantity' => $quantity,
                'planned_date' => $data['planned_date'],
                'notes' => $data['notes'] ?? null,
                'color' => $data['color'] ?? null,
                'order_number' => $this->generateOrderNumber(),
                'lot_number' => $this->generateLotNumber(),
                'status' => ProductionOrderStatus::Pending,
                'created_by' => $userId,
            ]);

            // Las líneas de materia prima van a `production_order_details`; las de producto, a «Productos a usar» (abajo).
            $requirementsByMaterialId = $this->plan->createMaterialLines($order, $formula, $quantity, $warehouseId);

            foreach (($data['packaging'] ?? []) as $packData) {
                ProductionOrderPackagingPlan::createForVariant((int) $order->id, (int) $packData['product_variant_id'], $packData['planned_units']);
            }

            // Los productos que la fórmula lleva como ingrediente, con sus kilos y sin fuentes: de dónde sale cada kilo lo
            // elige una persona en la orden. Enviar a revisión y completar exigen que cada línea tenga fuentes.
            $this->productLines->planFromFormula($order, $formula);

            $this->plan->ensureStockOrConfirmed($order, $requirementsByMaterialId, $warehouseId, (bool) ($data['confirm_stock_shortage'] ?? false));

            return $order;
        }, attempts: 3);
    }

    private function generateOrderNumber(): string
    {
        return $this->sequence->next(ProductionOrder::query(), 'order_number', 'OP', self::ORDER_NUMBER_LOCK_KEY);
    }

    private function generateLotNumber(): int
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [801338, 0]);
        }

        $startLot = (int) config('production.lot_start_number', 1);
        $maxLot = ProductionOrder::query()->max('lot_number');

        if ($maxLot === null) {
            return $startLot;
        }

        return max((int) $maxLot + 1, $startLot);
    }
}
