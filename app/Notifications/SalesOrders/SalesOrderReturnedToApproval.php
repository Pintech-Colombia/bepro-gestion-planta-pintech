<?php

declare(strict_types=1);

namespace App\Notifications\SalesOrders;

/**
 * Pedido aprobado al que le cambiaron los productos: vuelve a «Por aprobar». A la planta, que recibió el aviso de
 * aprobado y pudo empezar a planear con las cantidades viejas.
 */
class SalesOrderReturnedToApproval extends SalesOrderNotification
{
    public function kind(): string
    {
        return 'returned_to_approval';
    }

    protected function outcome(): string
    {
        return 'volvió a aprobación: cambiaron sus productos';
    }
}
