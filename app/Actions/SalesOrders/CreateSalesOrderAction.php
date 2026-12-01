<?php

declare(strict_types=1);

namespace App\Actions\SalesOrders;

use App\Enums\SalesOrderStatus;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\SalesOrders\SalesOrderNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Crea un pedido, venga del formulario o de una cotización (QuotationService::convertToOrder): todo pedido nace por
 * aprobar, con sus líneas y con el aviso a quien aprueba. Lo propio de cada camino (validar el formulario; bloquear la
 * cotización, revisar que se pueda convertir y marcarla) queda en quien llama. El resto de una aprobación parcial no pasa
 * por aquí: nace retenido y sale de otro pedido (SplitSalesOrderRemainder).
 */
class CreateSalesOrderAction
{
    public function __construct(
        private readonly SalesOrderNotifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  columnas del pedido, sin `status`: siempre nace por aprobar
     * @param  iterable<array{product_id: int, product_variant_id?: int|null, quantity: int|string, color?: string|null}>  $items
     * @param  User|null  $actor  quien lo crea o convierte: no recibe su propio aviso
     */
    public function execute(array $attributes, iterable $items, ?User $actor): SalesOrder
    {
        return DB::transaction(function () use ($attributes, $items, $actor): SalesOrder {
            $order = SalesOrder::create([
                ...$attributes,
                'status' => SalesOrderStatus::PendingApproval,
            ]);

            foreach ($items as $item) {
                // Sin auditoría por línea: el pedido ya registra su creación (`SalesOrderItem::$recordEvents`).
                $order->items()->make([
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'] ?? null,
                    'quantity' => $item['quantity'],
                    'color' => $item['color'] ?? null,
                ])->disableLogging()->save();
            }

            $this->notifier->awaitingApproval($order, $actor);

            return $order;
        });
    }
}
