<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\User;
use App\Services\Production\ProductionOrderLock;

class RemovePackagingPlanAction
{
    public function __construct(
        private readonly ProductionOrderLock $orderLock,
    ) {}

    /**
     * Quita una presentación del plan de envasado de una OP (solo si la orden no está cerrada).
     */
    public function execute(ProductionOrder $order, ProductionOrderPackagingPlan $plan, User $user): void
    {
        $this->orderLock->write(
            $order,
            $user,
            'updateOperationalData',
            "No se puede quitar una presentación de una orden en estado ':status'.",
            fn () => $plan->delete(),
        );
    }
}
