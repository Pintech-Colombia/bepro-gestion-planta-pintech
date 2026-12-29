<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderLineAdjustment;
use App\Models\User;
use App\Services\Production\ProductionOrderLock;

class AddLineAdjustmentAction
{
    public function __construct(
        private readonly ProductionOrderLock $orderLock,
    ) {}

    /**
     * Registra un ajuste de línea en una OP: la materia prima que se sumó al granel, el motivo y quién la agregó.
     *
     * @param  array<string, mixed>  $validated
     */
    public function execute(ProductionOrder $order, array $validated, User $user): ProductionOrderLineAdjustment
    {
        // Con la OP bloqueada: un ajuste que entra mientras se completa la orden quedaría sin consumir (OPX-03).
        return $this->orderLock->write(
            $order,
            $user,
            'updateOperationalData',
            "No se puede agregar un ajuste de línea a una orden en estado ':status'.",
            fn (ProductionOrder $lockedOrder) => ProductionOrderLineAdjustment::create([
                'production_order_id' => $lockedOrder->id,
                'raw_material_id' => $validated['raw_material_id'],
                'quantity' => $validated['quantity'],
                'reason' => $validated['reason'],
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user->id,
            ]),
        );
    }
}
