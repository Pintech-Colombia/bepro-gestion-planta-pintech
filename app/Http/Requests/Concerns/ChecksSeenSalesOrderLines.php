<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\SalesOrder;
use App\Services\SalesOrders\SalesOrderDecisionLock;
use Illuminate\Validation\Validator;

/**
 * Aprobar y editar productos traen la huella de las líneas que se veían (`lines_version`). Si el pedido ya tiene otras,
 * las demás reglas no aplican: compararían lo enviado con líneas que nadie vio («no puedes aprobar más de lo pedido»
 * por una cantidad que cambió) y el aviso de verdad se perdería. Se responde solo «El pedido cambió…», con la misma
 * llave que el bloqueo; la acción lo vuelve a revisar con el pedido bloqueado (`SalesOrderDecisionLock::lockSeen`).
 */
trait ChecksSeenSalesOrderLines
{
    public function withValidator(Validator $validator): void
    {
        $order = $this->route('sales_order');
        $seen = $this->input('lines_version');

        if (! $order instanceof SalesOrder || ! is_string($seen) || hash_equals($order->linesVersion(), $seen)) {
            return;
        }

        $validator->setRules([]);
        $validator->after(fn (Validator $validator) => $validator->errors()->add(
            'sales_order',
            __(SalesOrderDecisionLock::LINES_CHANGED),
        ));
    }
}
