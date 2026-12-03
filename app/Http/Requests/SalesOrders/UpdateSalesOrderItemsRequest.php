<?php

declare(strict_types=1);

namespace App\Http\Requests\SalesOrders;

use App\Http\Requests\Concerns\ChecksSeenSalesOrderLines;
use App\Http\Requests\Concerns\SalesOrderItemRules;
use App\Models\SalesOrder;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Editar las líneas de un pedido: las mismas reglas que al crearlo, aceptando los productos y presentaciones que ya
 * tiene aunque estén inactivos. Lo autoriza la misma ability que editar sus datos (`update`: Por aprobar, Retenido o
 * Pendiente); `UpdateSalesOrderItemsAction` la vuelve a revisar con el pedido bloqueado.
 */
class UpdateSalesOrderItemsRequest extends FormRequest
{
    use ChecksSeenSalesOrderLines, SalesOrderItemRules;

    public function authorize(): bool
    {
        $salesOrder = $this->route('sales_order');

        return $salesOrder instanceof SalesOrder && ($this->user()?->can('update', $salesOrder) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $salesOrder = $this->route('sales_order');
        $kept = $salesOrder instanceof SalesOrder
            ? $salesOrder->keptItemRecords()
            : ['product_ids' => [], 'variant_ids' => []];

        return [
            // La huella de las líneas con que se abrió el formulario (`SalesOrderDecisionLock::lockSeen`).
            'lines_version' => ['required', 'string', 'max:64'],
            ...$this->itemRules($kept['product_ids'], $kept['variant_ids']),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->itemMessages();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [...$this->itemAttributes(), 'lines_version' => 'versión del pedido'];
    }

    /**
     * Las líneas validadas, con la presentación y el color vacíos como `null`.
     *
     * @return list<array{product_id: int, product_variant_id: int|null, quantity: int, color: string|null}>
     */
    public function items(): array
    {
        return array_values(array_map(fn (array $item): array => [
            'product_id' => (int) $item['product_id'],
            'product_variant_id' => isset($item['product_variant_id']) ? (int) $item['product_variant_id'] : null,
            'quantity' => (int) $item['quantity'],
            'color' => isset($item['color']) && trim((string) $item['color']) !== '' ? trim((string) $item['color']) : null,
        ], $this->validated('items')));
    }
}
