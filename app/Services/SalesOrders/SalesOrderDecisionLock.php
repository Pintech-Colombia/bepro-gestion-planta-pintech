<?php

declare(strict_types=1);

namespace App\Services\SalesOrders;

use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Aprobar y retener pueden pulsarse a la vez (la coordinación comercial y Admin). Se bloquea la fila del pedido y se
 * vuelve a preguntar a la policy con el estado ya bloqueado: la de la petición se evaluó antes de esperar el bloqueo.
 */
class SalesOrderDecisionLock
{
    public const LINES_CHANGED = 'El pedido cambió mientras lo tenías abierto: ya se ven sus productos actuales. Revísalos y vuelve a intentarlo.';

    /**
     * Como `lockFor`, y además las líneas tienen que ser las que mostraba la pantalla (`SalesOrder::linesVersion`): sin
     * esto, aprobar firmaría cantidades que nadie vio (aprobado por 10, editado a 100) y guardar un formulario viejo
     * revertiría una aprobación parcial.
     */
    public function lockSeen(SalesOrder $order, User $user, string $ability, string $seenLinesVersion): SalesOrder
    {
        $lockedOrder = $this->lockFor($order, $user, $ability);

        if (! hash_equals($lockedOrder->linesVersion(), $seenLinesVersion)) {
            throw ValidationException::withMessages([
                'sales_order' => __(self::LINES_CHANGED),
            ]);
        }

        return $lockedOrder;
    }

    public function lockFor(SalesOrder $order, User $user, string $ability): SalesOrder
    {
        if (DB::transactionLevel() === 0) {
            // Fuera de una transacción el bloqueo se suelta en la misma consulta: no protegería nada.
            throw new \LogicException('SalesOrderDecisionLock::lockFor debe llamarse dentro de una transacción.');
        }

        $lockedOrder = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);

        if (Gate::forUser($user)->denies($ability, $lockedOrder)) {
            throw ValidationException::withMessages([
                'sales_order' => __('El pedido ya cambió de estado.'),
            ]);
        }

        return $lockedOrder;
    }
}
