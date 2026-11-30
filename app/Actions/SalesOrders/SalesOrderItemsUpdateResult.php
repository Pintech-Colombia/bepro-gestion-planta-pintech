<?php

declare(strict_types=1);

namespace App\Actions\SalesOrders;

/**
 * Qué pasó al editar las líneas de un pedido: decide el mensaje que ve el usuario.
 */
enum SalesOrderItemsUpdateResult
{
    /** Las líneas quedaron igual: no se tocó nada. */
    case Unchanged;

    /** Se guardaron los cambios y el pedido sigue en su estado (Por aprobar o Retenido). */
    case Saved;

    /** Era «Pendiente»: se guardaron los cambios y volvió a «Por aprobar». */
    case ReturnedToApproval;
}
