<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\SalesOrders\CreateSalesOrderAction;
use App\Enums\QuotationStatus;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuotationService
{
    public function __construct(
        private readonly CreateSalesOrderAction $createSalesOrder,
    ) {}

    public function updateStatus(Quotation $quotation, QuotationStatus $status): Quotation
    {
        return DB::transaction(function () use ($quotation, $status): Quotation {
            $lockedQuotation = Quotation::query()->where('id', $quotation->id)->lockForUpdate()->first();

            if ($lockedQuotation === null) {
                throw ValidationException::withMessages([
                    'status' => __('La cotización ya no existe.'),
                ]);
            }

            if ($lockedQuotation->convert_to_order_id !== null) {
                throw ValidationException::withMessages([
                    'status' => __('No se puede cambiar el estado de una cotización convertida en pedido.'),
                ]);
            }

            if (! $lockedQuotation->status->canTransitionTo($status)) {
                throw ValidationException::withMessages([
                    'status' => __('La transición de estado no es válida.'),
                ]);
            }

            $lockedQuotation->update(['status' => $status]);

            return $lockedQuotation->fresh();
        });
    }

    /**
     * Convierte la cotización aceptada en un pedido con CreateSalesOrderAction, la misma que crea un pedido directo: nace
     * por aprobar y avisa a quien aprueba. `$actor` es quien convierte (no recibe su propio aviso). A diferencia de crear
     * directo, no exige cliente ni productos activos: una cotización abierta conserva lo que ya usa
     * (docs/POLITICA_ELIMINACION.md §3.1, `Quotation::keptRecords()`).
     *
     * @param  array<string, mixed>  $data
     */
    public function convertToOrder(Quotation $quotation, array $data, ?User $actor = null): SalesOrder
    {
        return DB::transaction(function () use ($quotation, $data, $actor): SalesOrder {
            $lockedQuotation = Quotation::query()->where('id', $quotation->id)->lockForUpdate()->first();

            if ($lockedQuotation?->status !== QuotationStatus::Accepted) {
                throw ValidationException::withMessages([
                    'status' => __('Solo se pueden convertir cotizaciones aceptadas.'),
                ]);
            }

            if ($lockedQuotation?->convert_to_order_id !== null) {
                throw ValidationException::withMessages([
                    'status' => __('Esta cotización ya fue convertida en un pedido.'),
                ]);
            }

            $lockedQuotation->loadMissing('items');

            if ($lockedQuotation->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'status' => __('La cotización no tiene productos para convertir en pedido.'),
                ]);
            }

            $order = $this->createSalesOrder->execute([
                'client_id' => $lockedQuotation->client_id,
                'priority' => $data['priority'],
                'required_date' => $data['required_date'],
                'notes' => $data['notes'] ?? null,
                'client_business_name' => $lockedQuotation->client_business_name,
                'client_nit' => $lockedQuotation->client_nit,
                'client_contact_name' => $lockedQuotation->client_contact_name,
                'client_phone' => $lockedQuotation->client_phone,
                'shipping_address' => $data['shipping_address'] ?? null,
                'quotation_id' => $lockedQuotation->id,
                // El pedido es del comercial que hizo la cotización, no de quien la convierte: sigue siendo el
                // responsable del cliente.
                'created_by' => $lockedQuotation->created_by,
            ], $lockedQuotation->items->map(fn (QuotationItem $item): array => [
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'quantity' => $item->quantity,
                // El color que pidió el cliente pasa al pedido (3.4).
                'color' => $item->color,
            ]), $actor);

            $lockedQuotation->update(['convert_to_order_id' => $order->id]);

            return $order->load(['client', 'creator', 'items.product', 'items.productVariant']);
        });
    }
}
