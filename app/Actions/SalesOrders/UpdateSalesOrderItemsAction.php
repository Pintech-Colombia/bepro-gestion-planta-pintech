<?php

declare(strict_types=1);

namespace App\Actions\SalesOrders;

use App\Enums\SalesOrderStatus;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\SalesOrders\SalesOrderDecisionLock;
use App\Services\SalesOrders\SalesOrderNotifier;
use App\Support\LinePairing;
use Illuminate\Support\Facades\DB;

/**
 * Edita las líneas de un pedido «Por aprobar», «Retenido» o «Pendiente» (la ability `update`, revisada con el pedido
 * bloqueado para no cruzarse con aprobar o retener a la vez).
 *
 * Las líneas se emparejan con las que había (`LinePairing`: por producto y presentación, desempatando por color y luego
 * por la línea idéntica) y se actualizan, crean o borran una por una por el modelo, para que cada cambio quede en la
 * auditoría. Un pedido «Pendiente» que cambia vuelve a «Por aprobar» sin los datos de la aprobación (quedan en la
 * auditoría) y se avisa a quien aprueba y a la planta: así no se salta la aprobación (aprobado por 10, editado a 100).
 */
class UpdateSalesOrderItemsAction
{
    public function __construct(
        private readonly SalesOrderDecisionLock $lock,
        private readonly SalesOrderNotifier $notifier,
    ) {}

    /**
     * @param  string  $seenLinesVersion  La huella de las líneas con que se abrió el formulario (`SalesOrder::linesVersion`).
     * @param  list<array{product_id: int, product_variant_id: int|null, quantity: int, color: string|null}>  $items
     */
    public function execute(SalesOrder $order, User $user, string $seenLinesVersion, array $items): SalesOrderItemsUpdateResult
    {
        return DB::transaction(function () use ($order, $user, $seenLinesVersion, $items): SalesOrderItemsUpdateResult {
            $lockedOrder = $this->lock->lockSeen($order, $user, 'update', $seenLinesVersion);

            if (! $this->syncItems($lockedOrder, $items)) {
                return SalesOrderItemsUpdateResult::Unchanged;
            }

            if ($lockedOrder->status !== SalesOrderStatus::Pending) {
                return SalesOrderItemsUpdateResult::Saved;
            }

            $lockedOrder->update([
                'status' => SalesOrderStatus::PendingApproval,
                'approved_by' => null,
                'approved_at' => null,
                'approval_note' => null,
                'is_partial_approval' => false,
            ]);

            $this->notifier->returnedToApproval($lockedOrder, $user);

            return SalesOrderItemsUpdateResult::ReturnedToApproval;
        }, attempts: 3);
    }

    /**
     * @param  list<array{product_id: int, product_variant_id: int|null, quantity: int, color: string|null}>  $items
     * @return bool si cambió alguna línea
     */
    private function syncItems(SalesOrder $order, array $items): bool
    {
        // Con el producto: la auditoría nombra cada línea con él («Pedido #20 · Esmalte blanco»).
        $existing = SalesOrderItem::query()
            ->where('sales_order_id', $order->id)
            ->with('product')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->values();

        $signature = fn (int $productId, ?int $variantId, int $quantity, ?string $color): array => [
            $productId.'|'.($variantId ?? ''),
            (string) $color,
            implode('|', [$productId, $variantId ?? '', $quantity, (string) $color]),
        ];

        $pairs = LinePairing::pair(
            $existing->map(fn (SalesOrderItem $line): array => $signature(
                (int) $line->product_id,
                $line->product_variant_id !== null ? (int) $line->product_variant_id : null,
                (int) $line->quantity,
                $line->color,
            ))->all(),
            array_map(fn (array $item): array => $signature(
                $item['product_id'],
                $item['product_variant_id'],
                $item['quantity'],
                $item['color'],
            ), $items),
        );
        $pairedExisting = array_flip($pairs);
        $changed = false;

        foreach ($existing as $index => $line) {
            if (! isset($pairedExisting[$index])) {
                $line->delete();
                $changed = true;
            }
        }

        // Los productos de las líneas nuevas en una consulta: la auditoría de cada una los nombra.
        $newProductIds = collect($items)->reject(fn (array $item, int $index): bool => isset($pairs[$index]))->pluck('product_id');
        $newProducts = $newProductIds->isEmpty()
            ? collect()
            : Product::query()->whereKey($newProductIds->unique()->all())->get()->keyBy('id');

        foreach ($items as $index => $item) {
            $line = isset($pairs[$index]) ? $existing[$pairs[$index]] : null;

            if ($line === null) {
                $line = new SalesOrderItem(['sales_order_id' => $order->id]);
                $line->setRelation('product', $newProducts->get($item['product_id']));
            }

            $line->fill($item);

            if ($line->exists && ! $line->isDirty()) {
                continue;
            }

            $line->save();
            $changed = true;
        }

        return $changed;
    }
}
