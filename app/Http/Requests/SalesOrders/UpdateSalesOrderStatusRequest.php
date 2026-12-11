<?php

declare(strict_types=1);

namespace App\Http\Requests\SalesOrders;

use App\Models\SalesOrder;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSalesOrderStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $salesOrder = $this->route('sales_order');

        return $salesOrder instanceof SalesOrder
            && ($this->user()?->can('updateStatus', $salesOrder) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var SalesOrder $salesOrder */
        $salesOrder = $this->route('sales_order');

        // El estado actual también vale: guardar sin cambiarlo no es un error (la Action no hace nada).
        return [
            'status' => ['required', $salesOrder->status->transitionRule(allowCurrent: true)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['status.enum' => __('La transición de estado no es válida.')];
    }
}
