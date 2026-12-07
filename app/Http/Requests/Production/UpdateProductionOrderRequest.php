<?php

declare(strict_types=1);

namespace App\Http\Requests\Production;

use App\Models\ProductionOrder;
use App\Rules\PlantDate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Editar una orden pendiente: las reglas de crear, sin el producto (es el de la orden). La fórmula actual se acepta
 * aunque ya no esté activa, para poder corregir la fecha, el color o las notas sin cambiarla; si la cantidad o la bodega
 * cambian, la acción exige que siga activa. La fecha planificada guardada se acepta aunque ya pasó.
 */
class UpdateProductionOrderRequest extends StoreProductionOrderRequest
{
    /**
     * Solo el permiso: el estado lo revisa la acción con la orden bloqueada (`ProductionOrderLock`), y así una página vieja
     * (la orden ya se inició) recibe el aviso y no un 403, como al cancelar.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', ProductionOrder::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['product_id']);
        // La orden como la vio el formulario (`updated_at`): si cambió después, no se guarda encima.
        $rules['seen_updated_at'] = ['required', 'string'];

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'seen_updated_at' => 'versión de la orden',
        ];
    }

    protected function productId(): mixed
    {
        return $this->order()->product_id;
    }

    protected function formulaExists(): Exists
    {
        $currentFormulaId = (int) $this->order()->formula_id;

        return Rule::exists('formulas', 'id')
            ->where('product_id', $this->productId())
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $currentFormulaId));
    }

    protected function plannedDateRule(): PlantDate
    {
        return PlantDate::make()->notPast()->allowing($this->order()->planned_date?->format('Y-m-d'));
    }

    private function order(): ProductionOrder
    {
        /** @var ProductionOrder $order */
        $order = $this->route('production_order');

        return $order;
    }
}
