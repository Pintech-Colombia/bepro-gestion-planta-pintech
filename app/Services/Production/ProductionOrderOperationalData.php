<?php

declare(strict_types=1);

namespace App\Services\Production;

use App\Enums\NumberType;
use App\Models\ProductionOrder;
use App\Support\OperationalTimes;
use Illuminate\Validation\ValidationException;

class ProductionOrderOperationalData
{
    public function __construct(
        private readonly ProductionOrderCompletionLines $completionLines,
    ) {}

    /**
     * Guarda los datos de planta de una orden ya bloqueada, al enviarla a revisión y al completarla. Ni abre la transacción
     * ni la exige: es una parte de algo mayor, y la transacción y el bloqueo son de quien llama.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(ProductionOrder $order, array $data): ProductionOrder
    {
        $density = $data['kg_per_product_unit'] ?? $order->kg_per_product_unit;
        $remnantQuantity = $this->completionLines->remnantFromData($order, $data);

        // Los kilos y el peso por unidad caben cada uno en su columna, las unidades que salen de ellos pueden no caber.
        if ($remnantQuantity !== null) {
            NumberType::Quantity->ensureFits(
                $remnantQuantity,
                'remnant_quantity_kg',
                __('El sobrante no cabe en el registro. Revisa los kilos y el peso por :unit.', [
                    'unit' => $order->loadMissing('product.unitOfMeasure')->product?->unitName() ?? __('unidad'),
                ]),
            );
        }

        // El rendimiento real no se digita: es lo envasado más el sobrante. Lo que mande el cliente se ignora.
        $realYield = $this->completionLines->realYield($order, $data['packaging'] ?? [], $remnantQuantity);

        NumberType::Quantity->ensureFits(
            $realYield,
            'packaging',
            __('Lo envasado más el sobrante no cabe en el registro. Revisa las unidades envasadas.'),
        );

        $order->update([
            'actual_quantity' => $realYield,
            'viscosity_ku' => $data['viscosity_ku'] ?? null,
            'grinding_hg' => $data['grinding_hg'] ?? null,
            'quality_solids' => $data['quality_solids'] ?? null,
            'agitation_start_time' => OperationalTimes::parse($data['agitation_start_time'] ?? null),
            'agitation_end_time' => OperationalTimes::parse($data['agitation_end_time'] ?? null),
            'packaging_start_time' => OperationalTimes::parse($data['packaging_start_time'] ?? null),
            'packaging_end_time' => OperationalTimes::parse($data['packaging_end_time'] ?? null),
            'responsible_name' => $data['responsible_name'] ?? null,
            'spillage_quantity' => $data['spillage_quantity'] ?? 0,
            // Se guarda al enviar a revisión: sin esto, quien aprueba abría el saldo vacío y no podía cerrar la orden.
            'remnant_quantity_kg' => $data['remnant_quantity_kg'] ?? null,
            'remnant_quantity' => $remnantQuantity,
            'remnant_notes' => $data['remnant_notes'] ?? null,
            'kg_per_product_unit' => $density,
            // Vacía también se guarda: si el formulario la manda, es lo que quedó escrito (borrarla es válido).
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $order->notes,
        ]);

        $order->loadMissing(['details', 'packagingPlans']);
        // La auditoría de cada línea nombra la OP: sin esto la consultaría una vez por línea.
        $order->details->each->setRelation('productionOrder', $order);
        $order->packagingPlans->each->setRelation('productionOrder', $order);
        $detailsById = $order->details->keyBy('id');
        $packagingPlansById = $order->packagingPlans->keyBy('id');

        // No convierte: `actual_quantity` ya llega en la unidad de la materia prima (lo hacen Completar y Enviar a revisión).
        foreach ($data['ingredients'] as $ingredientData) {
            $detail = $detailsById->get((int) $ingredientData['id']);
            if ($detail === null) {
                throw ValidationException::withMessages([
                    'ingredients' => __('Uno de los ingredientes no pertenece a la orden de producción seleccionada.'),
                ]);
            }

            $detail->update([
                'actual_quantity' => (string) $ingredientData['actual_quantity'],
            ]);
        }

        foreach (($data['packaging'] ?? []) as $packData) {
            $plan = $packagingPlansById->get((int) $packData['id']);
            if ($plan === null) {
                throw ValidationException::withMessages([
                    'packaging' => __('Uno de los planes de envasado no pertenece a la orden de producción seleccionada.'),
                ]);
            }

            $planUpdates = ['actual_units' => (string) $packData['actual_units']];

            // Empaque (3.7): solo lo que llega; vacío en envases o etiquetas usadas = tantos como unidades envasadas.
            foreach (['new_containers_used', 'labels_used', 'label_raw_material_id'] as $field) {
                if (array_key_exists($field, $packData)) {
                    $planUpdates[$field] = $packData[$field];
                }
            }

            // Sin etiqueta no hay etiquetas usadas: no se guarda una cantidad suelta que nada consumirá.
            if ((array_key_exists('label_raw_material_id', $planUpdates) ? $planUpdates['label_raw_material_id'] : $plan->label_raw_material_id) === null) {
                $planUpdates['labels_used'] = null;
            }

            $plan->update($planUpdates);
        }

        return $order->refresh();
    }
}
