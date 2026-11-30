<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\SalesOrderStatus;
use App\Models\SalesOrder;
use App\Models\User;
use App\Policies\Concerns\AuthorizesOwnedRecords;

class SalesOrderPolicy
{
    use AuthorizesOwnedRecords;

    public function viewAny(User $user): bool
    {
        return $user->canAny([Permission::SalesOrdersViewOwn->value, Permission::SalesOrdersViewAll->value]);
    }

    public function view(User $user, SalesOrder $salesOrder): bool
    {
        return $this->canAccess($user, $salesOrder);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::SalesOrdersCreate->value);
    }

    /**
     * Datos y productos del pedido. Con `sales_orders.edit` (coordinación, Admin): cualquiera que vea, mientras no ha
     * arrancado («Por aprobar», «Retenido» o «Pendiente»); así quien aprueba corrige antes de aprobar. Con
     * `sales_orders.edit_own` (Comercial): solo los que creó y antes de la aprobación («Por aprobar» o «Retenido»), para
     * que no cambie lo ya aprobado. La fecha estimada de entrega aparte: `updateDeliveryEstimate`.
     */
    public function update(User $user, SalesOrder $salesOrder): bool
    {
        if (! $this->canAccess($user, $salesOrder)) {
            return false;
        }

        if ($user->can(Permission::SalesOrdersEdit->value)) {
            return in_array($salesOrder->status, [SalesOrderStatus::PendingApproval, SalesOrderStatus::OnHold, SalesOrderStatus::Pending], true);
        }

        return $user->can(Permission::SalesOrdersEditOwn->value)
            && (int) $salesOrder->created_by === $user->id
            && in_array($salesOrder->status, [SalesOrderStatus::PendingApproval, SalesOrderStatus::OnHold], true);
    }

    /**
     * La fecha estimada de entrega es la respuesta de la planta y de coordinación al cliente: solo con
     * `sales_orders.edit`, no con `edit_own`.
     */
    public function updateDeliveryEstimate(User $user, SalesOrder $salesOrder): bool
    {
        return $user->can(Permission::SalesOrdersEdit->value) && $this->update($user, $salesOrder);
    }

    /**
     * Aprobar: un pedido «Por aprobar», o uno «Retenido» cuando el cliente se pone al día.
     */
    public function approve(User $user, SalesOrder $salesOrder): bool
    {
        return in_array($salesOrder->status, [SalesOrderStatus::PendingApproval, SalesOrderStatus::OnHold], true)
            && $user->can(Permission::SalesOrdersApprove->value)
            && $this->canAccess($user, $salesOrder);
    }

    /**
     * Retener: solo un pedido «Por aprobar». Uno retenido ya está en espera.
     */
    public function hold(User $user, SalesOrder $salesOrder): bool
    {
        return $salesOrder->status === SalesOrderStatus::PendingApproval
            && $user->can(Permission::SalesOrdersApprove->value)
            && $this->canAccess($user, $salesOrder);
    }

    /**
     * Un pedido «Retenido» solo se cancela por una decisión de cartera: lo hace quien aprueba, no la planta.
     */
    public function updateStatus(User $user, SalesOrder $salesOrder): bool
    {
        return $salesOrder->status->nextTransitions() !== []
            && $user->can(Permission::SalesOrdersUpdateStatus->value)
            && ($salesOrder->status !== SalesOrderStatus::OnHold || $user->can(Permission::SalesOrdersApprove->value))
            && $this->canAccess($user, $salesOrder);
    }

    private function canAccess(User $user, SalesOrder $salesOrder): bool
    {
        return $this->canAccessOwnedRecord(
            $user,
            $salesOrder->created_by,
            Permission::SalesOrdersViewAll,
            Permission::SalesOrdersViewOwn,
        );
    }
}
