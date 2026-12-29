<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\DeactivationGuardService;
use App\Services\Pricing\ProductionCostRecalculationService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edita una presentación con la fila bloqueada: el contenido no cambia con historial, no se desactiva lo que algo en curso
 * necesita, y después se recalculan los costos que dependen de ella.
 */
class UpdateProductVariantAction
{
    public const HISTORY_LOCKS_CONTENT_MESSAGE = 'No se puede cambiar el valor de la presentación: ya tiene historial (lotes, inventario, órdenes, cotizaciones o pedidos). Crea otra presentación.';

    public function __construct(
        private readonly DeactivationGuardService $deactivationGuard,
        private readonly ProductionCostRecalculationService $productionCostRecalculationService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return ProductVariant sin el costo ni el precio recalculados: quedan en la base, no en este objeto.
     *
     * @throws DomainException si no se puede desactivar, con el motivo.
     * @throws ValidationException si cambia el contenido y ya tiene historial.
     */
    public function execute(Product $product, ProductVariant $variant, array $validated): ProductVariant
    {
        return DB::transaction(function () use ($product, $variant, $validated): ProductVariant {
            $locked = ProductVariant::query()->lockForUpdate()->findOrFail($variant->id);

            // El request ya lo revisó, pero sin bloqueo: un lote, una OP o una cotización que se crean a la vez apuntan a esta
            // fila (clave foránea) y esperan este bloqueo, así que lo que llegó antes se ve aquí.
            if (array_key_exists('presentation_value', $validated) && $locked->contentChangeBlocked($validated['presentation_value'])) {
                throw ValidationException::withMessages([
                    'presentation_value' => __(self::HISTORY_LOCKS_CONTENT_MESSAGE),
                ]);
            }

            if (array_key_exists('is_active', $validated) && ! $validated['is_active'] && $locked->is_active) {
                $blocker = $this->deactivationGuard->variantBlocker($locked);

                if ($blocker !== null) {
                    throw new DomainException($blocker);
                }
            }

            // La unidad es la del producto (la presentación no tiene una propia): una vieja distinta se corrige al editar.
            $locked->update([...$validated, 'unit_of_measure_id' => $product->unit_of_measure_id]);
            $this->productionCostRecalculationService->repriceEditedVariant($product, $locked);

            return $locked;
        });
    }
}
