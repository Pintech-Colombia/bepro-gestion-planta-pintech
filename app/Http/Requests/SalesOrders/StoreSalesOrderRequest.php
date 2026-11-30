<?php

declare(strict_types=1);

namespace App\Http\Requests\SalesOrders;

use App\Enums\SalesOrderPriority;
use App\Http\Requests\Concerns\ClientContactRules;
use App\Http\Requests\Concerns\SalesOrderItemRules;
use App\Models\Client;
use App\Models\SalesOrder;
use App\Rules\PlantDate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSalesOrderRequest extends FormRequest
{
    use ClientContactRules;
    use SalesOrderItemRules;

    public function authorize(): bool
    {
        return $this->user()?->can('create', SalesOrder::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'client_id' => ['bail', 'required', 'integer', Rule::exists('clients', 'id')->where('is_active', true)],
            'priority' => ['required', Rule::enum(SalesOrderPriority::class)],
            'required_date' => ['bail', 'required', PlantDate::make()->notPast()],
            'notes' => ['nullable', 'string', 'max:2000'],
            // Obligatoria (D-CLI3): el formulario la llena con la del cliente y se puede cambiar para este pedido.
            'shipping_address' => ['required', 'string', 'max:'.Client::SHIPPING_ADDRESS_MAX_LENGTH],
            'client_business_name' => ['nullable', 'string', 'max:255'],
            'client_nit' => $this->nitRules(),
            'client_contact_name' => ['nullable', 'string', 'max:255'],
            'client_phone' => $this->phoneRules(),
            ...$this->itemRules(),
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
        return [
            'client_id' => 'cliente',
            'priority' => 'prioridad',
            'required_date' => 'fecha requerida',
            'notes' => 'observaciones',
            'shipping_address' => 'dirección de entrega',
            'client_business_name' => 'razón social',
            'client_nit' => 'NIT o identificación',
            'client_contact_name' => 'contacto del cliente',
            'client_phone' => 'teléfono del cliente',
            ...$this->itemAttributes(),
        ];
    }
}
