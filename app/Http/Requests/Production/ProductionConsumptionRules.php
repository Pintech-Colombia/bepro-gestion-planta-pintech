<?php

declare(strict_types=1);

namespace App\Http\Requests\Production;

use App\Enums\NumberType;
use App\Enums\QualityMeasurement;
use App\Enums\RawMaterialType;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\RawMaterial;
use App\Models\UnitOfMeasure;
use App\Rules\RawMaterialOfType;
use App\Services\DecimalCalculator;
use App\Services\Production\ProductionOrderCompletionLines;
use App\Services\Production\ProductionOrderConsumptionCheck;
use App\Support\OperationalTimes;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

trait ProductionConsumptionRules
{
    protected function resolveProductionOrderId(): ?int
    {
        $order = $this->route('production_order');

        if ($order instanceof ProductionOrder) {
            return $order->id;
        }

        if (is_numeric($order)) {
            return (int) $order;
        }

        return null;
    }

    /**
     * En un producto con unidad de peso los kilos por unidad son los de su unidad (1 en kg): reemplaza lo que mande la
     * pantalla antes de validar, así las reglas, la vista previa y lo que se guarda usan el mismo valor y nadie puede
     * dejar una densidad que convertiría kilos en otra cosa. En las demás unidades se digita como siempre.
     */
    protected function pinFixedKgPerUnit(): void
    {
        $order = $this->route('production_order');

        if (! $order instanceof ProductionOrder) {
            return;
        }

        $fixed = $order->loadMissing('product.unitOfMeasure')->product?->fixedKgPerUnit();

        if ($fixed !== null) {
            $this->merge(['kg_per_product_unit' => $fixed]);
        }
    }

    /** Cómo se nombra el peso por unidad en los errores: «peso por galón (kg/gal)», «peso por litro (kg/L)». */
    protected function kgPerUnitAttribute(): string
    {
        $order = $this->route('production_order');
        $unit = $order instanceof ProductionOrder ? $order->loadMissing('product.unitOfMeasure')->product?->unitOfMeasure : null;

        return UnitOfMeasure::kgPerUnitLabel($unit);
    }

    /**
     * @return array<string, mixed>
     */
    protected function consumptionRules(?int $orderId = null): array
    {
        $orderId ??= $this->resolveProductionOrderId();
        $scopedOrderId = $orderId ?? 0;

        return [
            'ingredients' => ['required', 'array'],
            'ingredients.*.id' => [
                'bail',
                'required',
                'integer',
                'distinct',
                Rule::exists('production_order_details', 'id')
                    ->where('production_order_id', $scopedOrderId),
            ],
            // Lo digitado, en la unidad que muestra la pantalla: lo convierte ProductionOrderLineUnits al entrar a la acción.
            // `decimal` no rechaza nada legítimo y sí `1.123456` y `1e3`.
            'ingredients.*.actual_quantity' => ['bail', 'required', ...NumberType::Quantity->rules(), 'min:0'],
            'packaging' => ['array'],
            'packaging.*.id' => [
                'bail',
                'required',
                'integer',
                'distinct',
                Rule::exists('production_order_packaging_plan', 'id')
                    ->where('production_order_id', $scopedOrderId),
            ],
            // Unidades enteras (D-OP1): se cuentan envases de la presentación; el ¼ ya está en su tamaño.
            'packaging.*.actual_units' => ['bail', 'required', ...NumberType::Units->rules(), 'min:0'],
            // Empaque (3.7). Vacío = tantos como unidades envasadas. Sin tope de negocio: la merma (un envase dañado al
            // llenar, una etiqueta mal pegada) es costo del lote (decisión del 2026-09-30).
            'packaging.*.new_containers_used' => ['bail', 'nullable', ...NumberType::Units->rules(), 'min:0', $this->requiresPackedUnits()],
            'packaging.*.labels_used' => ['bail', 'nullable', ...NumberType::Units->rules(), 'min:0', $this->requiresPackedUnits()],
            'packaging.*.label_raw_material_id' => [
                'nullable',
                'integer',
                Rule::exists('raw_materials', 'id'),
                new RawMaterialOfType(RawMaterialType::Label),
                $this->activeOrCurrentPlanLabel($scopedOrderId),
            ],
        ];
    }

    /**
     * Los ajustes de línea y los saldos consumidos que mostraba la pantalla al confirmar. No se guardan: se comparan con
     * los de la OP bloqueada, porque quien completa firma el costo que vio (P6-2, ProductionOrderCompletionLines).
     *
     * @return array<string, mixed>
     */
    protected function seenLinesRules(): array
    {
        $scopedOrderId = $this->resolveProductionOrderId() ?? 0;

        return [
            'line_adjustment_ids' => ['present', 'array'],
            'line_adjustment_ids.*' => [
                'bail',
                'integer',
                'distinct',
                Rule::exists('production_order_line_adjustments', 'id')->where('production_order_id', $scopedOrderId),
            ],
            'remnant_consumption_ids' => ['present', 'array'],
            'remnant_consumption_ids.*' => [
                'bail',
                'integer',
                'distinct',
                Rule::exists('remnant_consumptions', 'id')->where('target_order_id', $scopedOrderId),
            ],
        ];
    }

    /**
     * «Productos a usar» al entregar: lo real gastado de cada línea de producto, en kilos (como lo real de cada materia
     * prima), y, por cada lote, si quedó producto en un envase abierto y cuánto pesó (por defecto no quedó). Las unidades
     * que salen son siempre las de la fuente: `units` viaja solo para compararlo con la orden
     * (`ProductionOrderCompletionLines::ensureMatches`), nunca como lo que se descuenta. Que lo que quedó no pase de una unidad lo revisa la acción, con el
     * lote.
     *
     * @return array<string, mixed>
     */
    protected function batchConsumptionRules(): array
    {
        $scopedOrderId = $this->resolveProductionOrderId() ?? 0;

        return [
            'product_lines' => ['sometimes', 'array'],
            'product_lines.*.id' => [
                'bail',
                'required',
                'integer',
                'distinct',
                Rule::exists('production_order_product_lines', 'id')->where('production_order_id', $scopedOrderId),
            ],
            'product_lines.*.actual_kg' => ['bail', 'required', ...NumberType::Quantity->rules(), 'min:0'],
            'batch_consumptions' => ['sometimes', 'array'],
            'batch_consumptions.*.id' => [
                'bail',
                'required',
                'integer',
                'distinct',
                Rule::exists('production_order_batch_consumptions', 'id')->where('production_order_id', $scopedOrderId),
            ],
            // Las unidades que mostraba la pantalla: `ProductionOrderCompletionLines::ensureMatches` las compara.
            'batch_consumptions.*.units' => ['bail', 'required', ...NumberType::Units->rules(), 'min:1'],
            'batch_consumptions.*.has_leftover' => ['sometimes', 'boolean'],
            'batch_consumptions.*.leftover_kg' => [
                'bail',
                'nullable',
                'required_if_accepted:batch_consumptions.*.has_leftover',
                ...NumberType::Quantity->rules(),
                'min:0.0001',
            ],
        ];
    }

    /**
     * El motivo de cada materia prima que se pasó de lo planeado más allá de la tolerancia, por id de la materia prima, y
     * el de cada producto terminado, por id del producto (llave aparte: los ids no chocan). Cuáles lo necesitan lo decide
     * `ProductionOrderConsumptionCheck` en la acción, con lo real ya convertido: aquí solo la forma. Los de uno que no lo
     * necesita se ignoran.
     *
     * @return array<string, list<string>>
     */
    protected function overconsumptionReasonRules(): array
    {
        return [
            'overconsumption_reasons' => ['nullable', 'array'],
            'overconsumption_reasons.*' => ['nullable', 'string', 'max:'.ProductionOrderConsumptionCheck::REASON_MAX_LENGTH],
            'product_overconsumption_reasons' => ['nullable', 'array'],
            'product_overconsumption_reasons.*' => ['nullable', 'string', 'max:'.ProductionOrderConsumptionCheck::REASON_MAX_LENGTH],
        ];
    }

    /**
     * Un sobrante pesado necesita el peso por unidad del producto (por galón en pintura), y sus unidades tienen que dar
     * algo. Va antes de `somethingPackedCheck`: si todo quedó como sobrante y falta ese peso, el aviso es ese y no «no se
     * envasó nada». En una unidad de peso nunca falta (`pinFixedKgPerUnit`).
     *
     * @return callable(Validator): void
     */
    protected function remnantWeightCheck(): callable
    {
        return function (Validator $validator): void {
            if ($validator->errors()->hasAny(['remnant_quantity_kg', 'kg_per_product_unit'])) {
                return;
            }

            $lines = app(ProductionOrderCompletionLines::class);
            $kilos = $this->input('remnant_quantity_kg');

            if (! $lines->hasRemnant($kilos)) {
                return;
            }

            $quantity = $lines->remnantQuantity($kilos, $this->input('kg_per_product_unit'));

            if ($quantity === null) {
                $order = $this->route('production_order');
                $validator->errors()->add('kg_per_product_unit', __('Digita el peso por :unit para registrar el sobrante.', [
                    'unit' => $order instanceof ProductionOrder ? $order->loadMissing('product.unitOfMeasure')->product?->unitName() : __('unidad'),
                ]));
            } elseif (! $lines->hasRemnant($quantity)) {
                $validator->errors()->add('remnant_quantity_kg', __('El sobrante es demasiado pequeño para registrarlo.'));
            }
        };
    }

    /**
     * Un derrame registrado necesita el peso por unidad del producto, como el sobrante: con él se pasa a galones para
     * medir el lote escalado (`ProductionOrderConsumptionCheck`). Sin él, el derrame no contaría y se pedirían motivos
     * que el derrame ya explica. Al completar el peso ya es obligatorio.
     *
     * @return callable(Validator): void
     */
    protected function spillageWeightCheck(): callable
    {
        return function (Validator $validator): void {
            if ($validator->errors()->hasAny(['spillage_quantity', 'kg_per_product_unit'])) {
                return;
            }

            $lines = app(ProductionOrderCompletionLines::class);

            if (! $lines->hasRemnant($this->input('spillage_quantity'))) {
                return;
            }

            if ($lines->remnantQuantity($this->input('spillage_quantity'), $this->input('kg_per_product_unit')) === null) {
                $order = $this->route('production_order');
                $validator->errors()->add('kg_per_product_unit', __('Digita el peso por :unit para registrar el derrame.', [
                    'unit' => $order instanceof ProductionOrder ? $order->loadMissing('product.unitOfMeasure')->product?->unitName() : __('unidad'),
                ]));
            }
        };
    }

    /**
     * D-OPL1: no se entrega una OP sin envasar nada ni dejar saldo. Va antes de la regla de rendimiento, que con todo en
     * 0 daría un «esperado: 0» que no explica el problema. Corre solo con los datos ya válidos.
     *
     * @return callable(Validator): void
     */
    protected function somethingPackedCheck(): callable
    {
        return function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $packaging = $this->input('packaging');
            $lines = app(ProductionOrderCompletionLines::class);
            $remnantQuantity = $lines->remnantQuantity($this->input('remnant_quantity_kg'), $this->input('kg_per_product_unit'));

            if (! $lines->packedSomething(is_array($packaging) ? $packaging : [], $remnantQuantity)) {
                $validator->errors()->add('packaging', __(ProductionOrderCompletionLines::NOTHING_PACKED_MESSAGE));
            }
        };
    }

    /**
     * Las cuatro horas de agitación y envasado, iguales al enviar a revisión y al completar. Texto libre de hasta 40
     * caracteres: el formato, el orden, que no sean futuras y la duración los revisa `operationalTimesCheck()`.
     *
     * @return array<string, list<string>>
     */
    protected function operationalTimesRules(): array
    {
        return [
            'agitation_start_time' => ['nullable', 'string', 'max:40'],
            'agitation_end_time' => ['nullable', 'string', 'max:40'],
            'packaging_start_time' => ['nullable', 'string', 'max:40'],
            'packaging_end_time' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * OPL-07: formato completo, fin no anterior al inicio, ninguna hora futura y una fase de 48 horas como máximo
     * (`OperationalTimes`). No exige que la hora sea posterior a la creación de la OP: en planta se registra la orden
     * después de empezar a mezclar. Los campos que ya fallaron por otra regla (un arreglo, un texto largo) no se vuelven
     * a revisar.
     *
     * @return callable(Validator): void
     */
    protected function operationalTimesCheck(): callable
    {
        return function (Validator $validator): void {
            $fields = ['agitation_start_time', 'agitation_end_time', 'packaging_start_time', 'packaging_end_time'];
            $failed = array_values(array_filter($fields, fn (string $field): bool => $validator->errors()->has($field)));

            foreach (OperationalTimes::problems($this->only($fields), $failed) as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        };
    }

    /**
     * Mediciones de calidad y responsable, iguales al enviar a revisión y al completar. La calidad usa el mismo tipo y
     * tope que el rango del producto (QualityMeasurement); el responsable cabe en su columna de 150 (OPL-04).
     *
     * @return array<string, list<string>>
     */
    protected function qualityAndResponsibleRules(): array
    {
        return [
            'viscosity_ku' => ['bail', 'nullable', ...QualityMeasurement::Viscosity->rules()],
            'grinding_hg' => ['bail', 'nullable', ...QualityMeasurement::Fineness->rules()],
            'quality_solids' => ['bail', 'nullable', ...QualityMeasurement::Solids->rules()],
            'responsible_name' => ['nullable', 'string', 'max:150'],
        ];
    }

    /**
     * Sin unidades envasadas la OP no crea lote, y no hay a qué cargarle envases ni etiquetas: quedarían anotados sin
     * descontarse. Un envase dañado suelto que controla inventario va como salida manual con una nota, como cualquier
     * merma; una etiqueta sin control de inventario no tiene saldo que ajustar (no admite movimientos manuales).
     */
    private function requiresPackedUnits(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $index = explode('.', $attribute)[1] ?? null;
            $actualUnits = $this->input("packaging.{$index}.actual_units");

            // Las unidades se validan en su propio campo, y `bail` solo corta las reglas de ese campo: esta regla puede
            // leerlas aunque ya tengan su error. Por eso solo compara números escritos sin notación científica (un float
            // como 1e65 se escribe «1.0E+65»), que nunca hacen fallar a la calculadora. No repite los límites de la
            // columna: de eso se ocupan `decimal` y `max`.
            $plainDecimal = function (mixed $number): bool {
                $text = is_string($number) ? trim($number) : (is_int($number) || is_float($number) ? (string) $number : null);

                return $text !== null && is_numeric($text) && stripos($text, 'e') === false;
            };

            if (! $plainDecimal($value) || ! $plainDecimal($actualUnits)) {
                return;
            }

            $calculator = app(DecimalCalculator::class);

            if ($calculator->isPositive($calculator->normalize($value))
                && ! $calculator->isPositive($calculator->normalize($actualUnits))) {
                $fail(__('Sin unidades envasadas no hay lote al que cargarlos: deja el campo vacío. Un envase dañado que controla inventario se registra como salida manual con una nota.'));
            }
        };
    }

    /**
     * La etiqueta de un plan debe estar activa, salvo que sea la que el plan ya tiene: una etiqueta desactivada después de
     * agregar el plan no debe impedir guardar ni completar la OP.
     */
    private function activeOrCurrentPlanLabel(int $orderId): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($orderId): void {
            $index = explode('.', $attribute)[1] ?? null;
            $planId = (int) $this->input("packaging.{$index}.id");

            $current = ProductionOrderPackagingPlan::query()
                ->where('production_order_id', $orderId)
                ->whereKey($planId)
                ->value('label_raw_material_id');

            if ((int) $current === (int) $value) {
                return;
            }

            if (! RawMaterial::query()->whereKey((int) $value)->where('is_active', true)->exists()) {
                $fail(__('La etiqueta elegida está inactiva.'));
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ingredients.required' => 'Debes registrar el consumo de ingredientes de la orden.',
            'ingredients.*.id.distinct' => 'No puedes repetir el mismo ingrediente en la lista.',
            'packaging.*.id.distinct' => 'No puedes repetir la misma presentación de empaque en la lista.',
            // Una línea que ya no está en la orden: otro usuario la quitó después de que se abrió la pantalla (C4).
            'packaging.*.id.exists' => __(ProductionOrderCompletionLines::ORDER_CHANGED_MESSAGE),
            'line_adjustment_ids.*.exists' => __(ProductionOrderCompletionLines::ORDER_CHANGED_MESSAGE),
            'remnant_consumption_ids.*.exists' => __(ProductionOrderCompletionLines::ORDER_CHANGED_MESSAGE),
            'product_lines.*.id.exists' => __(ProductionOrderCompletionLines::ORDER_CHANGED_MESSAGE),
            'batch_consumptions.*.id.exists' => __(ProductionOrderCompletionLines::ORDER_CHANGED_MESSAGE),
            'batch_consumptions.*.id.distinct' => 'No puedes repetir el mismo lote en la lista.',
            'batch_consumptions.*.leftover_kg.required_if_accepted' => 'Pesa lo que quedó en el envase abierto y escribe los kilos.',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function consumptionAttributes(): array
    {
        return [
            'ingredients' => 'ingredientes consumidos',
            'ingredients.*.id' => 'ingrediente',
            'ingredients.*.actual_quantity' => 'cantidad real utilizada',
            'packaging' => 'empaques utilizados',
            'packaging.*.id' => 'plan de empaque',
            'packaging.*.actual_units' => 'unidades reales envasadas',
            'packaging.*.new_containers_used' => 'envases nuevos usados',
            'packaging.*.labels_used' => 'etiquetas usadas',
            'packaging.*.label_raw_material_id' => 'etiqueta',
            'line_adjustment_ids' => 'ajustes de línea',
            'line_adjustment_ids.*' => 'ajuste de línea',
            'remnant_consumption_ids' => 'saldos consumidos',
            'remnant_consumption_ids.*' => 'saldo consumido',
            'product_lines' => 'productos usados',
            'product_lines.*.id' => 'producto usado',
            'product_lines.*.actual_kg' => 'kilos gastados del producto',
            'batch_consumptions' => 'lotes usados',
            'batch_consumptions.*.id' => 'lote usado',
            'batch_consumptions.*.units' => 'unidades del lote',
            'batch_consumptions.*.has_leftover' => 'quedó producto en un envase abierto',
            'batch_consumptions.*.leftover_kg' => 'kilos que quedaron',
            'overconsumption_reasons' => 'motivos del sobreconsumo',
            'overconsumption_reasons.*' => 'motivo del sobreconsumo',
            'product_overconsumption_reasons' => 'motivos del sobreconsumo de producto',
            'product_overconsumption_reasons.*' => 'motivo del sobreconsumo',
        ];
    }
}
