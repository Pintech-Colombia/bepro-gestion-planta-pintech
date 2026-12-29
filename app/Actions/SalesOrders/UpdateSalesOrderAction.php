<?php

declare(strict_types=1);

namespace App\Actions\SalesOrders;

use App\Models\SalesOrder;
use App\Models\User;
use App\Services\SalesOrders\SalesOrderDecisionLock;
use Illuminate\Support\Facades\DB;

/**
 * Guarda los datos del pedido (contacto, dirección, prioridad, fecha estimada, notas) con el pedido bloqueado y la
 * policy `update` revisada otra vez, como `UpdateSalesOrderItemsAction`. Sin el bloqueo, un comercial con
 * `sales_orders.edit_own` que guarda justo cuando coordinación aprueba cambiaría un pedido ya aprobado.
 */
class UpdateSalesOrderAction
{
    public function __construct(
        private readonly SalesOrderDecisionLock $lock,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  Lo validado por `UpdateSalesOrderRequest`.
     */
    public function execute(SalesOrder $order, User $user, array $attributes): SalesOrder
    {
        return DB::transaction(function () use ($order, $user, $attributes): SalesOrder {
            $lockedOrder = $this->lock->lockFor($order, $user, 'update');
            $lockedOrder->update($attributes);

            return $lockedOrder;
        }, attempts: 3);
    }
}
