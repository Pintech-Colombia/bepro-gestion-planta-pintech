<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Enums\NumberType;
use App\Models\ProductVariant;
use Illuminate\Validation\Rule;

/**
 * Las líneas de un pedido (producto, presentación, cantidad y color): las mismas reglas al crearlo y al editar sus
 * líneas. Al editar, los productos y presentaciones que el pedido ya tiene se aceptan aunque estén inactivos o
 * ya no se vendan, para que un pedido abierto siga su curso (docs/POLITICA_ELIMINACION.md §3.1); al crear no hay ninguno.
 */
trait SalesOrderItemRules
{
    use ReadsIdInput;

    /**
     * @param  list<int>  $keptProductIds
     * @param  list<int>  $keptVariantIds
     * @return array<string, mixed>
     */
    protected function itemRules(array $keptProductIds = [], array $keptVariantIds = []): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [
                'bail',
                'required',
                'integer',
                Rule::exists('products', 'id')->where(fn ($query) => $query
                    // Lo mismo que ofrece el formulario (`Product::scopeSellable`).
                    ->where('is_active', true)
                    ->where('is_for_sale', true)
                    ->orWhereIn('id', $keptProductIds)),
            ],
            'items.*.product_variant_id' => [
                'bail',
                'nullable',
                'integer',
                function (string $attribute, mixed $value, \Closure $fail) use ($keptVariantIds): void {
                    if ($value === null) {
                        return;
                    }

                    $index = explode('.', $attribute)[1] ?? null;

                    if ($index === null) {
                        $fail('Error interno al validar la variante.');

                        return;
                    }

                    $productId = $this->idInput("items.{$index}.product_id");

                    $exists = ProductVariant::query()
                        ->whereKey((int) $value)
                        ->where('product_id', $productId)
                        ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $keptVariantIds))
                        ->exists();

                    if (! $exists) {
                        $fail('La presentación no pertenece al producto seleccionado.');
                    }
                },
            ],
            'items.*.quantity' => ['required', ...NumberType::Units->rules(), 'min:1'],
            'items.*.color' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function itemMessages(): array
    {
        return [
            'items.required' => 'Debes agregar al menos un producto a la orden de venta.',
            'items.min' => 'Debes agregar al menos un producto a la orden de venta.',
            'items.*.product_id.required' => 'Debes seleccionar un producto.',
            'items.*.quantity.required' => 'La cantidad es obligatoria.',
            'items.*.quantity.min' => 'La cantidad debe ser mayor a cero.',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function itemAttributes(): array
    {
        return [
            'items' => 'productos',
            'items.*.product_id' => 'producto',
            'items.*.product_variant_id' => 'presentación',
            'items.*.quantity' => 'cantidad',
            'items.*.color' => 'color',
        ];
    }
}
