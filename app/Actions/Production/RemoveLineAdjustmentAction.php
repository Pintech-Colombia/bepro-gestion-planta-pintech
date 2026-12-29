<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderLineAdjustment;
use App\Models\User;
use App\Services\Production\ProductionOrderLock;

class RemoveLineAdjustmentAction
{
    public function __construct(
        private readonly ProductionOrderLock $orderLock,
    ) {}

    /**
     * Quita un ajuste de línea de una OP (solo si la orden no está cerrada).
     */
    public function execute(ProductionOrder $order, ProductionOrderLineAdjustment $adjustment, User $user): void
    {
        // Un ajuste borrado mientras se completa la orden dejaría una salida de MP sin el ajuste que la explica.
        $this->orderLock->write(
            $order,
            $user,
            'updateOperationalData',
            "No se puede quitar un ajuste de línea de una orden en estado ':status'.",
            fn () => $adjustment->delete(),
        );
    }
}
