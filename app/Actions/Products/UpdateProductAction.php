<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Models\Product;
use App\Services\DeactivationGuardService;
use App\Services\Pricing\ProductionCostRecalculationService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edita un producto: no cambia de estado si algo en curso lo impide ni de unidad con historial, sus presentaciones siguen
 * su unidad, y después se recalculan los costos y precios que dependen de lo que cambió.
 *
 * Quién puede cambiar el CIF, el umbral o el estado lo decide el controlador antes de llamarla.
 */
class UpdateProductAction
{
    public function __construct(
        private readonly DeactivationGuardService $deactivationGuard,
        private readonly ProductionCostRecalculationService $productionCostRecalculationService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     *
     * @throws DomainException si no se puede desactivar o reactivar, con el motivo.
     * @throws ValidationException si cambia la unidad y ya tiene historial.
     */
    public function execute(Product $product, array $validated): Product
    {
        $activeChanged = array_key_exists('is_active', $validated)
            && (bool) $validated['is_active'] !== (bool) $product->is_active;

        return DB::transaction(function () use ($product, $validated, $activeChanged): Product {
            // Con la fila bloqueada, una orden que se crea a la vez espera (CreateProductionOrderAction toma un bloqueo
            // compartido sobre el producto) y no puede colarse entre la comprobación y la desactivación.
            if ($activeChanged) {
                $locked = Product::query()->lockForUpdate()->findOrFail($product->id);
                $blocker = $validated['is_active']
                    ? $this->deactivationGuard->productActivationBlocker($locked)
                    : $this->deactivationGuard->productBlocker($locked);

                if ($blocker !== null) {
                    throw new DomainException($blocker);
                }
            }

            // El request ya lo revisó, pero sin bloqueo: una OP que se crea a la vez toma un bloqueo compartido sobre el
            // producto y espera este, así que lo que llegó antes se ve aquí.
            if (array_key_exists('unit_of_measure_id', $validated)
                && (int) $validated['unit_of_measure_id'] !== $product->unit_of_measure_id
                && Product::query()->lockForUpdate()->findOrFail($product->id)->unitLocked()) {
                throw ValidationException::withMessages(['unit_of_measure_id' => __(Product::UNIT_LOCKED_MESSAGE)]);
            }

            $product->update($validated);

            // El contenido de una presentación está en la unidad del producto: su unidad es siempre la de él.
            if ($product->wasChanged('unit_of_measure_id')) {
                $product->variants()->get()->each->update(['unit_of_measure_id' => $product->unit_of_measure_id]);
            }

            if ($product->wasChanged('cif_percentage') || $product->wasChanged('price_threshold')) {
                // `OrLog`: con productos en su fórmula, una línea que no se puede costear (sin peso, sin costo del producto
                // fuente) no tumba el guardado; queda en el log y se reprecia con el costo que ya tiene.
                $costRecord = $this->productionCostRecalculationService->recalculateForProductOrLog(
                    (int) $product->id,
                    ['cif_or_threshold_changed' => (int) $product->id],
                    forcePriceRefresh: true,
                );

                // Sin fórmula de referencia: el precio del producto y el de sus presentaciones con el costo que ya tiene.
                if ($costRecord === null) {
                    $this->productionCostRecalculationService->repriceProductWithoutFormula($product);
                }
            } elseif ($product->wasChanged(['reference_kg_per_product_unit', 'unit_of_measure_id'])) {
                // El peso de referencia (o el fijo de una unidad de peso) mueve el costo de los productos que lo llevan en
                // su fórmula (P13).
                $this->productionCostRecalculationService->dispatchDependentsOf((int) $product->id);
            }

            return $product;
        });
    }
}
