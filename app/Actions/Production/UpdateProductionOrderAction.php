<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Exceptions\StockShortageException;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderDetail;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\User;
use App\Services\DecimalCalculator;
use App\Services\Production\ProductionOrderLock;
use App\Services\Production\ProductionOrderPlanBuilder;
use App\Services\Production\ProductLinePlanner;
use App\Services\Production\ProductLineShortages;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * Editar una orden pendiente: todo lo del formulario de crear menos el producto (cambiarlo es otra orden). Es la misma
 * orden, con su número y su lote. Mientras está pendiente no se ha movido inventario y nada real se ha registrado, así que
 * el plan se vuelve a armar con la misma regla de crear (`ProductionOrderPlanBuilder`):
 *
 * - Fórmula, cantidad o bodega distintas: las líneas de materia prima se vuelven a calcular, con su costo estimado y el
 *   aviso de faltantes. Las de producto toman los kilos nuevos y conservan sus fuentes; las de un producto que la
 *   fórmula nueva ya no lleva se quitan y sus fuentes vuelven a quedar libres.
 * - Otra bodega: las fuentes planeadas de la anterior se liberan.
 * - Plan de envasado: la presentación que sigue conserva su fila (y su etiqueta); la que sale se quita.
 *
 * Si nada del plan cambia (fecha, color, notas, envasado), no se vuelve a calcular ni a exigir que la fórmula, el
 * producto o la bodega sigan activos.
 */
class UpdateProductionOrderAction
{
    public const NOT_EDITABLE = "No se puede editar una orden en estado ':status'.";

    public const CHANGED_WHILE_EDITING = 'La orden cambió mientras la editabas: abre Editar de nuevo para ver cómo quedó.';

    public function __construct(
        private readonly ProductionOrderLock $orderLock,
        private readonly ProductionOrderPlanBuilder $plan,
        private readonly ProductLinePlanner $productLines,
        private readonly DecimalCalculator $calculator,
        private readonly ProductLineShortages $productLineShortages,
    ) {}

    /**
     * @param  array{
     *   formula_id:int|string,
     *   warehouse_id:int|string,
     *   quantity:float|int|string,
     *   planned_date:mixed,
     *   notes?:string|null,
     *   color?:string|null,
     *   packaging?:array<int, array{product_variant_id:int|string, planned_units:float|int|string}>,
     *   confirm_stock_shortage?:bool|int|string,
     *   seen_updated_at?:string
     * }  $data
     * @return array{order: ProductionOrder, released: list<string>, replanned: bool, removed_printed_presentations: bool, over_reserved: list<array{name: string, reserved: string, planned: string}>}
     *
     * @throws StockShortageException si falta materia prima o producto y no se aceptó: no queda nada guardado
     * @throws \DomainException si la orden ya no está pendiente o cambió desde que se abrió el formulario
     */
    public function execute(ProductionOrder $order, array $data, User $user): array
    {
        return DB::transaction(function () use ($order, $data, $user): array {
            $lockedOrder = $this->orderLock->lockFor($order, $user, 'update', self::NOT_EDITABLE);

            // El formulario se armó con otra versión de la orden (el color cambió desde el detalle, otra persona la
            // editó): guardar pondría encima lo que el formulario traía.
            if ($lockedOrder->updated_at?->toJSON() !== ($data['seen_updated_at'] ?? null)) {
                throw new \DomainException(__(self::CHANGED_WHILE_EDITING));
            }

            $formulaId = (int) $data['formula_id'];
            $warehouseId = (int) $data['warehouse_id'];
            $quantity = (string) $data['quantity'];
            $warehouseChanged = $warehouseId !== (int) $lockedOrder->warehouse_id;
            $replan = $warehouseChanged
                || $formulaId !== (int) $lockedOrder->formula_id
                || $this->calculator->cmp($quantity, (string) $lockedOrder->quantity, 4) !== 0;

            $formula = null;

            if ($replan) {
                // La fórmula que ya tenía la orden se acepta sin cambios aunque esté inactiva, pero no para recalcular.
                if ($formulaId === (int) $lockedOrder->formula_id && ! (bool) $lockedOrder->formula?->is_active) {
                    throw ValidationException::withMessages([
                        'formula_id' => __('La fórmula de la orden ya no está activa: elige otra para cambiar la cantidad o la bodega.'),
                    ]);
                }

                $this->plan->ensureStillActive((int) $lockedOrder->product_id, $warehouseId);
                $formula = $this->plan->stillActiveFormula($formulaId, (int) $lockedOrder->product_id);
            }

            // Antes de las líneas: los kilos de las de producto salen de la cantidad de la orden.
            $lockedOrder->update([
                'formula_id' => $formulaId,
                'warehouse_id' => $warehouseId,
                'quantity' => $quantity,
                'planned_date' => $data['planned_date'],
                'notes' => $data['notes'] ?? null,
                'color' => $data['color'] ?? null,
            ]);

            $released = $warehouseChanged ? $this->productLines->releaseSourcesOutsideWarehouse($lockedOrder, $warehouseId) : [];
            $requirementsByMaterialId = [];

            if ($formula !== null) {
                // Una por una, para que la auditoría registre las líneas que se quitan.
                ProductionOrderDetail::query()->where('production_order_id', $lockedOrder->id)->get()->each->delete();
                $requirementsByMaterialId = $this->plan->createMaterialLines($lockedOrder, $formula, $quantity, $warehouseId);
                $released = [...$released, ...$this->productLines->syncWithFormula($lockedOrder, $formula)];
            }

            $removedPlanIds = $this->syncPackaging($lockedOrder, $data['packaging'] ?? []);

            // Siempre, aunque solo cambie el envasado (sus filas no tocan la orden): así otro formulario abierto de esta
            // orden ve que cambió y no la pisa.
            $lockedOrder->touch();

            if ($formula !== null) {
                $this->plan->ensureStockOrConfirmed($lockedOrder, $requirementsByMaterialId, $warehouseId, (bool) ($data['confirm_stock_shortage'] ?? false));
            }

            return [
                'order' => $lockedOrder->refresh(),
                'released' => array_values(array_unique($released)),
                'replanned' => $replan,
                'removed_printed_presentations' => $this->hadPrintedLabels($lockedOrder, $removedPlanIds),
                // Con menos cantidad, las fuentes que quedaron de más: se avisa, la persona decide cuáles suelta.
                'over_reserved' => $formula !== null ? $this->productLineShortages->overReserved($lockedOrder) : [],
            ];
        }, attempts: 3);
    }

    /**
     * Si de alguna de las presentaciones quitadas ya se imprimieron estampitas: cada impresión queda en la auditoría de la
     * orden con su plan de envasado (`PrintProductionLabelsAction`).
     *
     * @param  list<int>  $removedPlanIds
     */
    private function hadPrintedLabels(ProductionOrder $order, array $removedPlanIds): bool
    {
        if ($removedPlanIds === []) {
            return false;
        }

        // Se filtra en PHP: son pocas filas por orden, y comparar dentro del JSON cambia de tipo entre SQLite y PostgreSQL.
        return Activity::query()
            ->where('subject_type', $order->getMorphClass())
            ->where('subject_id', $order->id)
            ->where('event', 'labels_printed')
            ->get(['properties'])
            ->contains(fn (Activity $print): bool => in_array((int) ($print->properties['packaging_plan_id'] ?? 0), $removedPlanIds, true));
    }

    /**
     * El plan de envasado queda como el del formulario. Devuelve las filas que se quitaron.
     *
     * @param  array<int, array{product_variant_id:int|string, planned_units:float|int|string}>  $packaging
     * @return list<int>
     */
    private function syncPackaging(ProductionOrder $order, array $packaging): array
    {
        $wanted = collect($packaging)->keyBy(fn (array $row): int => (int) $row['product_variant_id']);
        $removed = [];

        foreach ($order->packagingPlans()->get() as $plan) {
            /** @var ProductionOrderPackagingPlan $plan */
            $variantId = (int) $plan->product_variant_id;

            if (! $wanted->has($variantId)) {
                $removed[] = (int) $plan->id;
                $plan->delete();

                continue;
            }

            $plan->update(['planned_units' => $wanted->get($variantId)['planned_units']]);
            $wanted->forget($variantId);
        }

        foreach ($wanted as $variantId => $row) {
            ProductionOrderPackagingPlan::createForVariant((int) $order->id, (int) $variantId, $row['planned_units']);
        }

        return $removed;
    }
}
