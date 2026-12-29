<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\User;
use App\Services\Production\ProductionOrderLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class AddPackagingPlanAction
{
    public function __construct(
        private readonly ProductionOrderLock $orderLock,
    ) {}

    /**
     * Agrega una presentación al plan de envasado de una OP, con su etiqueta habitual.
     *
     * @param  array<string, mixed>  $validated
     */
    public function execute(ProductionOrder $order, array $validated, User $user): ProductionOrderPackagingPlan
    {
        try {
            // Con la OP bloqueada: si otra petición la está completando, esta espera y ve el estado final (OPL-02).
            return $this->orderLock->write(
                $order,
                $user,
                'updateOperationalData',
                "No se puede agregar una presentación a una orden en estado ':status'.",
                fn (ProductionOrder $lockedOrder) => ProductionOrderPackagingPlan::createForVariant((int) $lockedOrder->id, (int) $validated['product_variant_id'], $validated['planned_units']),
            );
        } catch (UniqueConstraintViolationException) {
            // Dos peticiones a la vez con la misma presentación pasan las dos la validación; la segunda choca con el
            // índice único y recibe el mismo mensaje que la validación, no un error 500. El choque sale de la transacción
            // del bloqueo, que se revierte entera (no se reintenta: no es un error de concurrencia).
            throw ValidationException::withMessages([
                'product_variant_id' => __(ProductionOrderPackagingPlan::DUPLICATE_PRESENTATION_MESSAGE),
            ]);
        }
    }
}
