<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Enums\InventoryMovementType;
use App\Enums\NumberType;
use App\Enums\WarehouseType;
use App\Http\Requests\Concerns\CatalogSelectionRules;
use App\Http\Requests\Concerns\ValidatesBatchEntryDate;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\Warehouse;
use App\Rules\PlantDate;
use App\Services\Inventory\ManualInventoryMovementService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\ExcludeIf;

class StoreInventoryMovementRequest extends FormRequest
{
    use CatalogSelectionRules;
    use ValidatesBatchEntryDate;

    public function authorize(): bool
    {
        return $this->user()?->can('create', InventoryMovement::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'raw_material_id' => [
                'bail',
                'required',
                'integer',
                Rule::exists('raw_materials', 'id')->where('is_active', true),
                // Sin control de inventario (agua, etiquetas) no hay saldo: un lote suyo nunca se descontaría.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (RawMaterial::query()->whereKey((int) $value)->where('tracks_inventory', false)->exists()) {
                        $fail(__(ManualInventoryMovementService::UNTRACKED_MATERIAL_MESSAGE));
                    }
                },
            ],
            // Solo la fábrica recibe materia prima (D6, INV-06): los almacenes reciben producto terminado por Movimientos de PT.
            'warehouse_id' => [
                'bail',
                'required',
                'integer',
                Rule::exists('warehouses', 'id')->where('is_active', true),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (Warehouse::query()->whereKey((int) $value)->where('type', '!=', WarehouseType::Factory->value)->exists()) {
                        $fail(__('La materia prima solo se registra en la fábrica. Los almacenes reciben producto terminado.'));
                    }
                },
            ],
            'batch_id' => ['nullable', 'integer', Rule::exists('inventory_batches', 'id')],
            'production_order_id' => ['prohibited'],
            'type' => ['bail', 'required', Rule::enum(InventoryMovementType::class)],
            'quantity' => ['bail', 'required', ...NumberType::Quantity->rules(), 'gt:0'],
            'cost_price' => [
                'bail',
                Rule::requiredIf(fn () => $this->input('type') === InventoryMovementType::Entry->value),
                'nullable',
                // Con 2 decimales (P5-4) y mayor que 0: un lote a precio 0 abarata las OP que lo consumen (D3).
                ...NumberType::Money->rules(),
                'gt:0',
            ],
            // Día de planta, sin futuras (D1). En una entrada, tampoco más de un mes atrás (D1b): también es el
            // `entry_date` del lote nuevo, que ordena el FIFO.
            'movement_date' => ['bail', 'required', $this->movementDateRule()],
            // El número de lote lo asigna el sistema (MP-AAAA-NNNN).
            'lot_number' => ['prohibited'],
            // Proveedor y vencimiento solo se usan al crear un lote nuevo (una entrada sin lote elegido). En una salida o
            // una entrada a un lote existente el servicio los ignora, así que tampoco se validan (INV-13). El proveedor lo
            // exige esta regla, no el servicio: la carga inicial de lotes puede no traerlo.
            'supplier_id' => [$this->excludeUnlessNewLot(), ...$this->activeOrCurrentRules('suppliers', 'supplier_id')],
            'expiry_date' => [$this->excludeUnlessNewLot(), 'bail', 'nullable', PlantDate::make(), 'after_or_equal:movement_date'],
            // Una corrección sin motivo no se puede explicar después: ni revisarla ni deshacerla con el movimiento contrario.
            'notes' => [Rule::requiredIf(fn (): bool => $this->needsReason()), 'nullable', 'string', 'max:2000'],
            'created_by' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'notes.required' => __(ManualInventoryMovementService::REASON_REQUIRED_MESSAGE),
        ];
    }

    /**
     * Toda salida a mano (la de producción la registra la orden) y toda entrada a un lote que ya existe corrigen el saldo.
     * Una compra crea un lote nuevo y se explica sola: lleva proveedor y precio.
     */
    private function needsReason(): bool
    {
        return $this->input('type') === InventoryMovementType::Exit->value
            || ($this->input('type') === InventoryMovementType::Entry->value && filled($this->input('batch_id')));
    }

    /** Una entrada sin lote elegido crea un lote nuevo, con número asignado por el sistema. */
    public function createsNewLot(): bool
    {
        return $this->input('type') === InventoryMovementType::Entry->value && blank($this->input('batch_id'));
    }

    private function excludeUnlessNewLot(): ExcludeIf
    {
        return Rule::excludeIf(fn (): bool => ! $this->createsNewLot());
    }

    private function movementDateRule(): PlantDate
    {
        $rule = PlantDate::make()->notFuture();

        return $this->input('type') === InventoryMovementType::Entry->value
            ? $rule->notBefore(InventoryMovement::oldestEntryDate(), __('la fecha de hace un mes'))
            : $rule;
    }

    public function after(): array
    {
        return [
            function ($validator): void {
                $batchId = $this->input('batch_id');
                if ($batchId === null || $batchId === '') {
                    return;
                }

                $batch = InventoryBatch::query()->find((int) $batchId);
                if ($batch === null) {
                    return;
                }

                if ((int) $batch->raw_material_id !== (int) $this->input('raw_material_id')) {
                    $validator->errors()->add('batch_id', __('El lote seleccionado no pertenece a la materia prima indicada.'));
                }

                if ((int) $batch->warehouse_id !== (int) $this->input('warehouse_id')) {
                    $validator->errors()->add('batch_id', __('El lote seleccionado no pertenece a la bodega indicada.'));
                }

                // Ni una salida ni una corrección de entrada pueden fecharse antes de que su lote entrara. Una entrada sin lote
                // elegido no llega aquí: crea uno nuevo con su fecha.
                $this->validateMovementNotBeforeBatchEntry($validator, $batch->entry_date);
            },
        ];
    }
}
