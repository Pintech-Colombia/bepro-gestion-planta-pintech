<?php

declare(strict_types=1);

namespace App\Actions\SalesOrders;

use App\Enums\SalesOrderStatus;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\SalesOrders\SalesOrderDecisionLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cambia el estado de un pedido (En progreso, Lista, Entregada, Cancelada) con el pedido bloqueado. El request valida la
 * transición con el estado que leyó; entre tanto, editar sus productos pudo devolverlo a «Por aprobar» o aprobarlo
 * alguien más. Sin el bloqueo, «En progreso» pisaría ese «Por aprobar» y el pedido arrancaría con cantidades sin aprobar.
 */
class UpdateSalesOrderStatusAction
{
    public function __construct(
        private readonly SalesOrderDecisionLock $lock,
    ) {}

    public function execute(SalesOrder $order, User $user, SalesOrderStatus $target): SalesOrder
    {
        return DB::transaction(function () use ($order, $user, $target): SalesOrder {
            // La policy, con el pedido releído: un «Por aprobar» no tiene transiciones y aquí ya se rechaza.
            $lockedOrder = $this->lock->lockFor($order, $user, 'updateStatus');

            if ($lockedOrder->status === $target) {
                return $lockedOrder;
            }

            if (! $lockedOrder->status->canTransitionTo($target)) {
                throw ValidationException::withMessages([
                    'status' => __('El pedido ya cambió de estado.'),
                ]);
            }

            $lockedOrder->update(['status' => $target]);

            return $lockedOrder;
        }, attempts: 3);
    }
}
