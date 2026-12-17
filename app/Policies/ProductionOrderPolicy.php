<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\ProductionOrderStatus;
use App\Models\ProductionOrder;
use App\Models\User;

/**
 * Cada habilidad combina un permiso (docs/MATRIZ_RBAC.md) con la regla de estado de la orden.
 */
class ProductionOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ProductionOrdersView->value);
    }

    public function view(User $user, ProductionOrder $productionOrder): bool
    {
        return $user->can(Permission::ProductionOrdersView->value);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::ProductionOrdersCreate->value);
    }

    /**
     * Editar la orden (todo lo del formulario de crear menos el producto): quien puede crearla, mientras esté pendiente.
     * Al iniciarla se congela: desde ahí lo que cambia es lo real, y el lote escalado mide contra el plan.
     */
    public function update(User $user, ProductionOrder $productionOrder): bool
    {
        return $user->can(Permission::ProductionOrdersCreate->value)
            && $productionOrder->status === ProductionOrderStatus::Pending;
    }

    /**
     * Ajustes de línea y plan de empaque.
     */
    public function updateOperationalData(User $user, ProductionOrder $productionOrder): bool
    {
        if (! $user->can(Permission::ProductionOrdersOperate->value)) {
            return false;
        }

        return match ($productionOrder->status) {
            ProductionOrderStatus::InProgress => true,
            // En revisión solo sigue operando quien puede revisar la orden (docs/MATRIZ_RBAC.md §4).
            ProductionOrderStatus::PendingReview => $user->can(Permission::ProductionOrdersComplete->value),
            default => false,
        };
    }

    /**
     * Planear o quitar un saldo de PT en la orden, y ver la lista de los que se pueden usar. Es una línea planeada: se
     * agrega desde que la orden se crea (sale en el PDF que se imprime para planta) y su inventario se mueve al completar.
     * Pendiente o en curso, con el permiso de operar; en revisión, como los ajustes de línea, solo quien puede revisarla.
     */
    public function planRemnant(User $user, ProductionOrder $productionOrder): bool
    {
        if ($productionOrder->status === ProductionOrderStatus::Pending) {
            return $user->can(Permission::ProductionOrdersOperate->value);
        }

        return $this->updateOperationalData($user, $productionOrder);
    }

    public function startProduction(User $user, ProductionOrder $productionOrder): bool
    {
        return $productionOrder->status === ProductionOrderStatus::Pending
            && $user->can(Permission::ProductionOrdersOperate->value);
    }

    public function submitForReview(User $user, ProductionOrder $productionOrder): bool
    {
        return $productionOrder->status === ProductionOrderStatus::InProgress
            && $user->can(Permission::ProductionOrdersSubmitForReview->value);
    }

    public function rejectReview(User $user, ProductionOrder $productionOrder): bool
    {
        return $productionOrder->status === ProductionOrderStatus::PendingReview
            && $user->can(Permission::ProductionOrdersRejectReview->value);
    }

    /**
     * Solo desde revisión: toda orden se revisa antes de mover inventario, porque completada ya no se corrige. No exige dos
     * personas: quien tenga los dos permisos la envía y la aprueba.
     */
    public function complete(User $user, ProductionOrder $productionOrder): bool
    {
        return $productionOrder->status === ProductionOrderStatus::PendingReview
            && $user->can(Permission::ProductionOrdersComplete->value);
    }

    /**
     * Los estados cancelables los valida CancelProductionOrderAction, que devuelve un mensaje explicativo.
     */
    public function cancel(User $user, ProductionOrder $productionOrder): bool
    {
        return $user->can(Permission::ProductionOrdersCancel->value);
    }

    /**
     * El botón «Cancelar orden» (D-OPX2): el permiso de cancelar y una orden pendiente o en curso. Es aparte de `cancel`
     * a propósito: `cancel` autoriza la petición antes de bloquear la fila, y con el estado dentro una página vieja que
     * cancela una orden ya completada recibiría un 403 en vez del aviso de la acción.
     */
    public function cancelable(User $user, ProductionOrder $productionOrder): bool
    {
        return $this->cancel($user, $productionOrder)
            && in_array($productionOrder->status, ProductionOrderStatus::cancellable(), true);
    }

    /**
     * Corregir el color que pidió el cliente (3.4): quien puede crear la orden, mientras siga abierta (pendiente, en
     * curso o en revisión). Al completarla se congela: el certificado ya se guardó con el nombre de ese momento.
     */
    public function updateColor(User $user, ProductionOrder $productionOrder): bool
    {
        return $user->can(Permission::ProductionOrdersCreate->value)
            && in_array($productionOrder->status, ProductionOrderStatus::open(), true);
    }

    /**
     * Estampitas de lote: en cualquier estado menos cancelada. Se imprimen antes de completar (el lote y las fechas
     * existen desde que se crea la orden) y se reimprimen después.
     */
    public function printLabels(User $user, ProductionOrder $productionOrder): bool
    {
        return $productionOrder->status !== ProductionOrderStatus::Cancelled
            && $user->can(Permission::ProductionOrdersPrintLabels->value);
    }

    /**
     * Costos de la orden: vista previa, PDF y Excel.
     */
    public function previewCosts(User $user, ProductionOrder $productionOrder): bool
    {
        return $user->can(Permission::CostsView->value);
    }
}
