<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Enums\FinishedInventoryMovementReason;
use App\Enums\NumberType;
use App\Enums\ProductionOrderStatus;
use App\Enums\RemnantStatus;
use App\Jobs\GenerateQualityInspectionCertificateJob;
use App\Jobs\RecalculateRawMaterialReferencePrice;
use App\Models\FinishedProductBatch;
use App\Models\Product;
use App\Models\ProductionCost;
use App\Models\ProductionOrder;
use App\Models\ProductionRemnant;
use App\Models\User;
use App\Services\AlertService;
use App\Services\DecimalCalculator;
use App\Services\FinishedInventory\FinishedInventoryMovementService;
use App\Services\Inventory\FifoStockAllocatorService;
use App\Services\Pricing\ProductionCostCalculatorService;
use App\Services\Production\BatchSourceDrawdown;
use App\Services\Production\ProductionOrderCompletionLines;
use App\Services\Production\ProductionOrderConsumptionCheck;
use App\Services\Production\ProductionOrderLineUnits;
use App\Services\Production\ProductionOrderLock;
use App\Services\Production\ProductionOrderOverconsumptionAlert;
use App\Services\Production\RemnantDrawdown;
use App\Services\Production\RemnantLedger;
use App\Services\ProductionCostRecalculationService;
use App\Services\TimezoneService;
use Illuminate\Support\Facades\DB;

class CompleteProductionOrderAction
{
    public function __construct(
        private readonly FifoStockAllocatorService $fifoStockAllocator,
        private readonly ProductionCostCalculatorService $productionCostCalculator,
        private readonly DecimalCalculator $calculator,
        private readonly AlertService $alertService,
        private readonly SaveProductionOrderOperationalDataAction $saveOperationalData,
        private readonly FinishedInventoryMovementService $finishedInventoryMovementService,
        private readonly TimezoneService $timezone,
        private readonly ProductionOrderLock $orderLock,
        private readonly ProductionOrderCompletionLines $completionLines,
        private readonly ProductionOrderLineUnits $lineUnits,
        private readonly RemnantDrawdown $remnantDrawdown,
        private readonly RemnantLedger $remnantLedger,
        private readonly ProductionOrderConsumptionCheck $consumptionCheck,
        private readonly ProductionOrderOverconsumptionAlert $overconsumptionAlert,
        private readonly BatchSourceDrawdown $batchSources,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(ProductionOrder $order, array $data, User $user): ProductionOrder
    {
        $userId = (int) $user->id;

        $completedOrder = DB::transaction(function () use ($order, $data, $user, $userId): ProductionOrder {
            $lockedOrder = $this->orderLock->lockFor($order, $user, 'complete', "No se puede completar una orden en estado ':status'.");

            // Con la fila bloqueada nadie agrega ni quita líneas: lo enviado debe ser exactamente lo de la orden.
            $this->completionLines->ensureMatches($lockedOrder, $data);

            // Después de la lista: si la orden cambió, eso se avisa antes que un error de cantidad.
            $data['ingredients'] = $this->lineUnits->ingredientsToRecord($lockedOrder, $data['ingredients']);

            // El % con que se evalúa el consumo queda guardado: el general en la orden (el del producto terminado) y el de
            // cada materia prima (el de su familia) en sus líneas. Si cambia después, la completada sigue mostrando lo que
            // se evaluó. Quien completa escribe o corrige el motivo de lo que se pasó: 422 si falta uno.
            $consumptionTolerance = $this->consumptionCheck->currentTolerancePercentage();
            // De las líneas cargadas, no con `details()->distinct()`: la relación ordena por paso, y PostgreSQL no acepta
            // `DISTINCT` con un orden que no está en el `select`.
            $lineTolerances = $this->consumptionCheck->tolerancesByMaterial(
                $lockedOrder->loadMissing('details')->details->map(fn ($detail): int => (int) $detail->raw_material_id)->unique()->values()->all(),
            );
            $this->consumptionCheck->recordReasons(
                $lockedOrder,
                $data['ingredients'],
                $data['overconsumption_reasons'] ?? [],
                $userId,
                $data['product_lines'] ?? [],
                $data['product_overconsumption_reasons'] ?? [],
                // El mismo % que se guarda en las líneas: calculado una vez, no puede diferir del que decidió los motivos.
                $lineTolerances,
                // Lo que salió y lo derramado, para medir el lote escalado: se guardan después, con los datos de planta.
                $this->completionLines->yieldFromData($lockedOrder, $data),
                $this->completionLines->spilledFromData($lockedOrder, $data),
            );

            // Lo real gastado de cada producto y, por lote, lo que quedó pesado. Toda línea de la fórmula con alguna fuente.
            $this->batchSources->recordUsage($lockedOrder, $data['batch_consumptions'] ?? [], $data['product_lines'] ?? []);

            $wasPendingReview = $lockedOrder->status === ProductionOrderStatus::PendingReview;

            $this->saveOperationalData->execute($lockedOrder, $data);

            // Fecha de planta, no UTC: completada a las 8 p. m. en Bogotá ya es el día siguiente en UTC, y el dashboard
            // («completadas hoy»), el detalle y el QR la mostrarían un día después. Es la fecha de todo lo que escribe
            // completar la orden (la orden, sus consumos, sus lotes de PT y sus entradas), calculada una sola vez para
            // que una orden completada cerca de la medianoche no reparta sus registros en dos días (B54, B55).
            $completionDate = $this->timezone->todayInPlant();

            $updateData = [
                'status' => ProductionOrderStatus::Completed,
                'completion_date' => $completionDate,
                'quality_responsible_user_id' => $data['quality_responsible_user_id'] ?? null,
            ];

            if ($wasPendingReview) {
                $updateData['reviewed_by'] = $userId;
                $updateData['reviewed_at'] = now();
            }

            $lockedOrder->update($updateData);

            $lockedOrder->loadMissing(['details.rawMaterial:id,code', 'packagingPlans.productVariant', 'lineAdjustments', 'remnantConsumptions', 'batchConsumptions']);
            // La auditoría de cada línea nombra la OP: sin esto la consultaría una vez por línea, con la orden bloqueada.
            $lockedOrder->details->each->setRelation('productionOrder', $lockedOrder);
            $lockedOrder->packagingPlans->each->setRelation('productionOrder', $lockedOrder);
            $lockedOrder->remnantConsumptions->each->setRelation('targetOrder', $lockedOrder);
            // ensureMatches garantizó una cantidad real por cada línea: se recorren las de la orden, no las enviadas.
            $actualQuantities = collect($data['ingredients'])->mapWithKeys(fn (array $row) => [(int) $row['id'] => (string) $row['actual_quantity']]);
            $totalBulkCost = '0';
            $consumedRawMaterialIds = [];

            foreach ($lockedOrder->details as $detail) {
                $actualQuantity = $actualQuantities[(int) $detail->id];
                $consumedRawMaterialIds[] = (int) $detail->raw_material_id;

                $consumedCost = $this->fifoStockAllocator->consumeProductionOrderDetail(
                    order: $lockedOrder,
                    detail: $detail,
                    requiredQuantity: $actualQuantity,
                    userId: $userId,
                    movementDate: $completionDate,
                );
                // Cantidad real × precio: cada uno cabe en su regla, el producto puede no caber. Una MP sin control de
                // inventario no tiene stock que lo frene antes. `ingredients`: la clave que muestra la pantalla.
                NumberType::Money->ensureFits(
                    $consumedCost,
                    'ingredients',
                    __('El costo de :code no cabe en el registro. Revisa la cantidad real consumida.', [
                        'code' => $detail->rawMaterial?->code,
                    ]),
                );

                $realUnitCost = $this->calculator->cmp($actualQuantity, '0', 4) > 0
                    ? $this->calculator->div($consumedCost, $actualQuantity, 4)
                    : '0';

                $detail->update([
                    'actual_quantity' => $actualQuantity,
                    'unit_cost' => $realUnitCost,
                    'total_cost' => $consumedCost,
                    'consumption_tolerance_percentage' => $lineTolerances[(int) $detail->raw_material_id],
                ]);

                $totalBulkCost = $this->calculator->add($totalBulkCost, $consumedCost, 4);
            }

            foreach ($lockedOrder->lineAdjustments as $adjustment) {
                $consumedRawMaterialIds[] = (int) $adjustment->raw_material_id;

                $totalBulkCost = $this->calculator->add($totalBulkCost, (string) $this->fifoStockAllocator->consumeRawMaterialForProduction(
                    order: $lockedOrder,
                    rawMaterialId: (int) $adjustment->raw_material_id,
                    requiredQuantity: (string) $adjustment->quantity,
                    userId: $userId,
                    errorKey: 'line_adjustments',
                    contextLabel: 'ajuste de línea',
                    movementDate: $completionDate,
                ), 4);
            }

            $this->applyProductSources($lockedOrder, $userId, $completionDate);

            // Saldos y lotes de PT usados («Productos a usar»): su costo entra al granel con la MP y los ajustes.
            foreach ([...$lockedOrder->remnantConsumptions, ...$lockedOrder->batchConsumptions] as $consumption) {
                if ($consumption->consumed_cost !== null) {
                    $totalBulkCost = $this->calculator->add(
                        $totalBulkCost,
                        (string) $consumption->consumed_cost,
                        4
                    );
                }
            }

            // El total suma ingredientes, ajustes de línea y saldos consumidos: puede no caber aunque cada línea quepa. Se
            // revisa antes de repartirlo entre las presentaciones, que guardan su parte en el PT.
            NumberType::Money->ensureFits(
                $totalBulkCost,
                'ingredients',
                __('El costo total de la orden no cabe en el registro. Revisa las cantidades reales consumidas.'),
            );

            $remnantQuantity = $this->completionLines->remnantQuantity($data['remnant_quantity_kg'] ?? null, $lockedOrder->kg_per_product_unit);

            $costDistribution = $this->productionCostCalculator->calculateDistributedBulkCosts(
                order: $lockedOrder,
                packagingData: $data['packaging'] ?? [],
                totalBulkCost: $totalBulkCost,
                remnantQuantity: $remnantQuantity
            );
            $distributedBulkCosts = $costDistribution['distributedCosts'];
            $bulkCostPerUnit = $costDistribution['bulkCostPerUnit'];

            // Sin peso de referencia, este lote pasa a ser el «último lote» del producto: su densidad mueve el costo teórico
            // de los productos que lo llevan en su fórmula (P13). Se encola después de confirmar. En una unidad de peso los
            // kilos por unidad son fijos: el lote no mueve nada.
            $producedProduct = Product::query()->with('unitOfMeasure:id,to_kg_conversion')->find($lockedOrder->product_id, ['id', 'unit_of_measure_id', 'reference_kg_per_product_unit']);

            if ($producedProduct !== null && $producedProduct->reference_kg_per_product_unit === null && $producedProduct->fixedKgPerUnit() === null) {
                app(ProductionCostRecalculationService::class)->dispatchDependentsOf((int) $lockedOrder->product_id);
            }

            $productForPricing = Product::query()
                ->select(['id', 'cif_percentage'])
                ->find($lockedOrder->product_id);
            $productCifPercentage = $productForPricing?->cif_percentage !== null
                ? (string) $productForPricing->cif_percentage
                : null;

            $actualUnitsByPlan = collect($data['packaging'] ?? [])->mapWithKeys(fn (array $row) => [(int) $row['id'] => (string) $row['actual_units']]);

            foreach ($lockedOrder->packagingPlans as $plan) {
                $actualUnits = $actualUnitsByPlan[(int) $plan->id];

                if ($this->calculator->cmp($actualUnits, '0', 4) <= 0) {
                    // Sin unidades no se consume nada, y el plan cerrado lo dice: sin envases nuevos ni etiquetas usadas
                    // (un avance guardado antes con unidades pudo dejarlos). El envase se guarda igual: el documento
                    // cerrado no debe cambiar si después se cambia el de la presentación.
                    $plan->update([
                        'actual_units' => $actualUnits,
                        'package_raw_material_id' => $plan->packagingConsumption($actualUnits)['package_id'],
                        'new_containers_used' => null,
                        'labels_used' => null,
                    ]);

                    continue;
                }

                // Empaque (3.7). Los datos del plan ya vienen guardados por saveOperationalData. Se guarda lo que se usó,
                // incluido el envase: el documento no cambia si después se cambia el de la presentación.
                $consumption = $plan->packagingConsumption($actualUnits);
                $newContainers = $consumption['new_containers'];
                $labelsUsed = $consumption['labels_used'];

                $plan->update([
                    'actual_units' => $actualUnits,
                    'package_raw_material_id' => $consumption['package_id'],
                    'new_containers_used' => $newContainers,
                    'labels_used' => $labelsUsed,
                ]);

                $packagingTotalCost = $this->calculator->add(
                    $this->consumePackagingMaterial($lockedOrder, $consumption['package_id'], $newContainers, 'envase', $userId, $completionDate, $consumedRawMaterialIds),
                    $this->consumePackagingMaterial($lockedOrder, $consumption['label_id'], $labelsUsed, 'etiqueta', $userId, $completionDate, $consumedRawMaterialIds),
                    4
                );

                // Envases nuevos y etiquetas, repartidos entre las unidades envasadas.
                $packagingUnitCost = $this->calculator->div($packagingTotalCost, $actualUnits, 4);

                $bulkCostForVariant = (string) ($distributedBulkCosts[$plan->product_variant_id] ?? '0');
                $costPriceForVariant = $this->calculator->add($bulkCostForVariant, $packagingUnitCost, 4);

                // Costo de traslado del lote: el de la entrada con el CIF del producto, con la regla del saldo. Queda
                // fijo desde hoy; el movimiento de entrada sigue sin CIF. Un envase reutilizado no suma: su costo ya
                // viajó con el lote del que salió.
                $transferUnitCost = $this->productionCostCalculator->transferCost($costPriceForVariant, $productCifPercentage);
                NumberType::Money->ensureFits(
                    $transferUnitCost,
                    'packaging',
                    __('El costo por unidad con CIF de :presentation no cabe en el registro: revisa los precios del granel, el envase y la etiqueta, y el CIF del producto.', [
                        'presentation' => $plan->productVariant->presentation_label,
                    ]),
                );

                $batch = FinishedProductBatch::create([
                    'product_id' => $lockedOrder->product_id,
                    'product_variant_id' => $plan->product_variant_id,
                    'production_order_id' => $lockedOrder->id,
                    'initial_quantity' => $actualUnits,
                    'transfer_unit_cost' => $transferUnitCost,
                    'transfer_cost_estimated' => false,
                    'entry_date' => $completionDate,
                ]);

                $this->finishedInventoryMovementService->registerEntry(
                    batchId: (int) $batch->id,
                    warehouseId: (int) $lockedOrder->warehouse_id,
                    quantity: (string) $actualUnits,
                    reason: FinishedInventoryMovementReason::Production,
                    userId: $userId,
                    productionOrderId: (int) $lockedOrder->id,
                    costPrice: $costPriceForVariant,
                    notes: "Finalización OP #{$lockedOrder->order_number}",
                    movementDate: $completionDate,
                );
            }

            // Lo calculó y guardó saveOperationalData: lo envasado más el sobrante.
            $yieldRealQuantity = (string) $lockedOrder->actual_quantity;
            $yieldTheoreticalQuantity = (string) $lockedOrder->quantity;
            $yieldVarianceQuantity = $this->calculator->sub($yieldRealQuantity, $yieldTheoreticalQuantity, 4);
            $yieldPercentage = $this->calculator->cmp($yieldTheoreticalQuantity, '0', 4) > 0
                ? $this->calculator->mul($this->calculator->div($yieldRealQuantity, $yieldTheoreticalQuantity, 4), '100', 4)
                : null;

            $lockedOrder->update([
                'yield_real_quantity' => $yieldRealQuantity,
                'yield_theoretical_quantity' => $yieldTheoreticalQuantity,
                'yield_variance_quantity' => $yieldVarianceQuantity,
                'yield_percentage' => $yieldPercentage,
                // El CIF con que se fijaron los lotes y el saldo: la OP completada lo muestra aunque el producto cambie.
                'cif_percentage' => $productCifPercentage,
                'cif_percentage_estimated' => false,
                'consumption_tolerance_percentage' => $consumptionTolerance,
            ]);

            // TODO: Revisar si estas comparaciones con scale 4 deberían usar
            // una escala mayor para evitar tratar valores < 0.0001 como cero.
            if ($this->calculator->isPositive($totalBulkCost)) {
                $costPerYieldUnit = $this->calculator->cmp($yieldRealQuantity, '0', 4) > 0
                    ? $this->calculator->div($totalBulkCost, $yieldRealQuantity, 4)
                    : null;

                ProductionCost::updateOrCreate(
                    ['production_order_id' => $lockedOrder->id],
                    [
                        'product_id' => $lockedOrder->product_id,
                        'formula_id' => $lockedOrder->formula_id,
                        'cost' => $totalBulkCost,
                        'unit_cost' => $costPerYieldUnit,
                        'calculated_at' => now(),
                    ]
                );
            }

            $this->registerRemnantIfApplicable(
                order: $lockedOrder,
                remnantQuantity: $remnantQuantity,
                remnantKg: $data['remnant_quantity_kg'] ?? null,
                data: $data,
                bulkCostPerUnit: $bulkCostPerUnit,
                cifPercentage: $productCifPercentage,
                userId: $userId
            );

            // Con todo guardado (costos, lotes y saldo): la alerta toma el costo y el margen reales del resumen de la OP.
            $this->overconsumptionAlert->evaluate($lockedOrder->fresh());

            $uniqueConsumedRawMaterialIds = collect($consumedRawMaterialIds)->unique()->values();

            $uniqueConsumedRawMaterialIds
                ->each(fn (int $id) => RecalculateRawMaterialReferencePrice::dispatchAfterCommit($id));

            $uniqueConsumedRawMaterialIds
                ->each(fn (int $id) => $this->alertService->evaluateLowStock($id));

            return $lockedOrder->refresh();
        }, attempts: 3);

        GenerateQualityInspectionCertificateJob::dispatch($completedOrder, $userId)->afterCommit();

        return $completedOrder;
    }

    /**
     * Aplica las fuentes de «Productos a usar» sin aplicar: descuenta de cada saldo sus líneas planeadas y saca de cada
     * lote sus unidades, devolviendo al saldo de la OP de origen lo que quedó en un envase abierto. Bloqueos en orden fijo,
     * después de la OP: los saldos por id (los planeados y los de origen de los lotes con producto que quedó, juntos) y
     * después los lotes por id; las filas de stock las bloquea la salida. Así ninguna transacción espera en el orden
     * contrario (planear un saldo o un lote bloquea la OP y luego la fuente). Si algo ya no alcanza, 422 y la transacción
     * no deja nada escrito. Las líneas ya aplicadas (registradas antes de que se planearan) solo suman su costo.
     */
    private function applyProductSources(ProductionOrder $lockedOrder, int $userId, string $movementDate): void
    {
        $plannedRemnantLines = $lockedOrder->remnantConsumptions
            ->reject(fn ($consumption) => $consumption->isApplied())
            ->sortBy([['remnant_id', 'asc'], ['id', 'asc']]);
        $plannedBatchSources = $lockedOrder->batchConsumptions
            ->reject(fn ($source) => $source->isApplied())
            ->sortBy([['finished_product_batch_id', 'asc'], ['id', 'asc']]);

        // Los saldos de las OP que fabricaron los lotes de los que quedó producto: ahí vuelve lo pesado.
        $originOrderIds = FinishedProductBatch::query()
            ->whereIn('id', $plannedBatchSources->whereNotNull('leftover_kg')->pluck('finished_product_batch_id')->all())
            ->pluck('production_order_id')
            ->unique()
            ->all();
        $originRemnantIds = $originOrderIds === []
            ? []
            : ProductionRemnant::query()->whereIn('source_order_id', $originOrderIds)->pluck('id')->all();

        $remnantIds = collect($plannedRemnantLines->pluck('remnant_id'))
            ->merge($originRemnantIds)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values();

        $lockedRemnants = $remnantIds->mapWithKeys(fn (int $remnantId): array => [
            $remnantId => ProductionRemnant::query()
                ->with('sourceOrder:id,order_number')
                ->lockForUpdate()
                ->findOrFail($remnantId),
        ]);

        foreach ($plannedRemnantLines as $line) {
            $this->remnantDrawdown->apply($line, $lockedRemnants[(int) $line->remnant_id], $userId);
        }

        $originRemnants = $lockedRemnants->keyBy('source_order_id');
        $lockedBatches = $plannedBatchSources->pluck('finished_product_batch_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->mapWithKeys(fn (int $batchId): array => [
                $batchId => FinishedProductBatch::query()->lockForUpdate()->findOrFail($batchId),
            ]);

        foreach ($plannedBatchSources as $source) {
            $lockedBatch = $lockedBatches[(int) $source->finished_product_batch_id];
            $originOrderId = (int) $lockedBatch->production_order_id;

            $originRemnant = $this->batchSources->apply(
                $source,
                $lockedBatch,
                $originRemnants->get($originOrderId),
                $lockedOrder,
                $userId,
                $movementDate,
            );

            // Un saldo que nació aquí recibe lo que quede de otro envase del mismo origen.
            if ($originRemnant !== null) {
                $originRemnants->put($originOrderId, $originRemnant);
            }
        }
    }

    /**
     * Consume un material de empaque del plan (envase nuevo, etiqueta) con la regla de cualquier materia prima: por FIFO
     * si controla inventario, a su precio de referencia si no. Devuelve su costo total ('0' si no hay nada que consumir).
     * Un material nuevo del empaque se consume por aquí, no copiando el bloque.
     *
     * @param  list<int>  $consumedRawMaterialIds  se le agrega la materia prima, para recalcular su precio y su stock
     */
    private function consumePackagingMaterial(
        ProductionOrder $order,
        ?int $rawMaterialId,
        ?string $quantity,
        string $contextLabel,
        int $userId,
        string $movementDate,
        array &$consumedRawMaterialIds,
    ): string {
        if ($rawMaterialId === null || $quantity === null || ! $this->calculator->isPositive($quantity)) {
            return '0';
        }

        $consumedRawMaterialIds[] = $rawMaterialId;

        return (string) $this->fifoStockAllocator->consumeRawMaterialForProduction(
            order: $order,
            rawMaterialId: $rawMaterialId,
            requiredQuantity: $quantity,
            userId: $userId,
            errorKey: 'packaging',
            contextLabel: $contextLabel,
            movementDate: $movementDate,
        );
    }

    /**
     * Si quedó sobrante, crear un registro de saldo de PT con su movimiento de nacimiento (`RemnantLedger`). Los kilos
     * son los pesados, tal cual: reconstruirlos desde los galones calculados perdería decimales.
     *
     * @param  ?string  $remnantQuantity  null si no quedó saldo
     * @param  array<string, mixed>  $data
     */
    private function registerRemnantIfApplicable(
        ProductionOrder $order,
        ?string $remnantQuantity,
        mixed $remnantKg,
        array $data,
        ?string $bulkCostPerUnit,
        ?string $cifPercentage,
        int $userId
    ): void {
        if ($remnantQuantity === null) {
            return;
        }

        $remnantUnitCost = $this->productionCostCalculator->transferCost($bulkCostPerUnit ?? '0', $cifPercentage);

        $this->remnantLedger->born([
            'source_order_id' => $order->id,
            'product_id' => $order->product_id,
            'warehouse_id' => $order->warehouse_id,
            'original_quantity' => $remnantQuantity,
            'original_quantity_kg' => $remnantKg,
            'available_quantity' => $remnantQuantity,
            'available_quantity_kg' => $remnantKg,
            'kg_per_product_unit' => $order->kg_per_product_unit,
            'unit_cost' => $remnantUnitCost,
            'status' => RemnantStatus::Available,
            'notes' => $data['remnant_notes'] ?? null,
            'created_by' => $userId,
        ], $userId);
    }
}
