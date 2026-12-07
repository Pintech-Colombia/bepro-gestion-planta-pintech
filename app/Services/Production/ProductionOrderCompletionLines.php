<?php

declare(strict_types=1);

namespace App\Services\Production;

use App\Models\ProductionOrder;
use App\Services\DecimalCalculator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Lo que entrega la planta al completar o al enviar a revisión: todas las líneas de la OP y algo envasado. La petición
 * trae la lista que cargó la pantalla, y otro usuario pudo agregar o quitar una presentación, un ajuste o un saldo
 * después (OPL-02); una petición armada a mano pudo omitir un ingrediente (OPL-01). D-OPL1, D-OPL3, P6-1 y P6-2.
 */
class ProductionOrderCompletionLines
{
    public const ORDER_CHANGED_MESSAGE = 'La orden cambió mientras la tenías abierta: se agregó o quitó una presentación, un ajuste de línea, un saldo o un lote, o cambiaron las unidades de un lote. La pantalla ya muestra la lista actual: revisa los datos y vuelve a confirmar.';

    public const MISSING_INGREDIENTS_MESSAGE = 'Registra el consumo real de todos los ingredientes de la orden (0 si alguno no se usó).';

    public const NOTHING_PACKED_MESSAGE = 'Para cerrar la orden algo se tiene que envasar: registra las unidades de al menos una presentación o un saldo sobrante.';

    public function __construct(
        private readonly DecimalCalculator $calculator,
    ) {}

    /**
     * Con la OP ya bloqueada (nadie puede agregar ni quitar líneas mientras tanto), 422 si lo enviado no es exactamente
     * lo de la orden: ingredientes, presentaciones, productos usados y sus lotes con sus unidades, y los IDs de los
     * ajustes y los saldos consumidos que mostraba la pantalla (quien aprueba firma el costo que vio). Los productos y los
     * lotes pueden no venir: entonces la orden no puede tener ninguno.
     *
     * @param  array<string, mixed>  $data  datos validados
     */
    public function ensureMatches(ProductionOrder $lockedOrder, array $data): void
    {
        $lists = [
            'ingredients' => [$lockedOrder->details()->pluck('id'), collect($data['ingredients'])->pluck('id'), self::MISSING_INGREDIENTS_MESSAGE],
            'packaging' => [$lockedOrder->packagingPlans()->pluck('id'), collect($data['packaging'] ?? [])->pluck('id'), self::ORDER_CHANGED_MESSAGE],
            'line_adjustment_ids' => [$lockedOrder->lineAdjustments()->pluck('id'), collect($data['line_adjustment_ids']), self::ORDER_CHANGED_MESSAGE],
            'remnant_consumption_ids' => [$lockedOrder->remnantConsumptions()->pluck('id'), collect($data['remnant_consumption_ids']), self::ORDER_CHANGED_MESSAGE],
            'product_lines' => [$lockedOrder->productLines()->pluck('id'), collect($data['product_lines'] ?? [])->pluck('id'), self::ORDER_CHANGED_MESSAGE],
        ];

        $errors = [];

        foreach ($lists as $key => [$expected, $sent, $message]) {
            if (! $this->sameIds($expected, $sent)) {
                $errors[$key] = __($message);
            }
        }

        // Los lotes con sus unidades: se cambian en la OP abierta, y quien completa firma el costo de las que vio.
        $expectedUnits = $lockedOrder->batchConsumptions()->pluck('units', 'id')->map(fn (mixed $units): int => (int) $units)->sortKeys()->all();
        $sentUnits = collect($data['batch_consumptions'] ?? [])
            ->mapWithKeys(fn (array $row): array => [(int) $row['id'] => (int) $row['units']])
            ->sortKeys()
            ->all();

        if ($expectedUnits !== $sentUnits) {
            $errors['batch_consumptions'] = __(self::ORDER_CHANGED_MESSAGE);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * D-OPL1: una presentación con unidades reales, un saldo, o las dos. Sin eso, la MP se consumiría y la producción no
     * entraría a ningún inventario. Recibe datos ya validados (números sin notación científica).
     *
     * @param  list<array<string, mixed>>  $packaging
     */
    public function packedSomething(array $packaging, mixed $remnantQuantity): bool
    {
        return $this->hasRemnant($remnantQuantity)
            || collect($packaging)->contains(fn (array $row) => $this->calculator->isPositive((string) ($row['actual_units'] ?? '0')));
    }

    /**
     * Si una cantidad del sobrante es mayor a 0. Una sola lectura para la regla de envasado, el rendimiento real, el
     * registro del saldo y la vista previa de costos. `ProductionCostCalculatorService` repite la comparación como defensa: no sabe quién lo
     * llama.
     */
    public function hasRemnant(mixed $remnantQuantity): bool
    {
        return $this->isPositiveAmount($remnantQuantity);
    }

    /**
     * Lo que salió de lo enviado al entregar la orden, antes de guardarlo: el rendimiento real (envasado + sobrante, lo
     * mismo que guarda `SaveProductionOrderOperationalDataAction`), los galones del derrame y el peso por unidad (el
     * enviado o, si no viene, el de la orden). Con esto se mide el lote escalado (`ProductionOrderConsumptionCheck`); el
     * derrame no entra al rendimiento ni al costo.
     *
     * @param  array<string, mixed>  $data
     * @return array{yield: string, spilled: string|null, density: string|null}
     */
    public function outputFromData(ProductionOrder $order, array $data): array
    {
        $density = $data['kg_per_product_unit'] ?? $order->kg_per_product_unit;

        return [
            'yield' => $this->realYield($order, $data['packaging'] ?? [], $this->remnantFromData($order, $data)),
            'spilled' => $this->remnantQuantity($data['spillage_quantity'] ?? null, $density),
            'density' => $density !== null && $density !== '' ? (string) $density : null,
        ];
    }

    /**
     * Lo mismo con lo guardado en una orden entregada: `actual_quantity` (envasado + sobrante), el derrame y el peso por
     * unidad. Sin rendimiento guardado, null.
     *
     * @return array{yield: string, spilled: string|null, density: string|null}|null
     */
    public function storedOutput(ProductionOrder $order): ?array
    {
        if ($order->actual_quantity === null) {
            return null;
        }

        return [
            'yield' => (string) $order->actual_quantity,
            'spilled' => $this->remnantQuantity($order->spillage_quantity, $order->kg_per_product_unit),
            'density' => $order->kg_per_product_unit !== null ? (string) $order->kg_per_product_unit : null,
        ];
    }

    /**
     * Los galones del sobrante enviado: sus kilos ÷ el peso por unidad enviado o, si no viene, el de la orden.
     *
     * @param  array<string, mixed>  $data
     */
    public function remnantFromData(ProductionOrder $order, array $data): ?string
    {
        return $this->remnantQuantity($data['remnant_quantity_kg'] ?? null, $data['kg_per_product_unit'] ?? $order->kg_per_product_unit);
    }

    /**
     * El rendimiento real: lo envasado más los galones del sobrante. No se digita: es la única cuenta para lo que se
     * guarda, el tope de 9,99 veces lo proyectado y el reparto del costo. Una OP de la que salen menos galones que los
     * proyectados no es un error: es lo que salió.
     *
     * @param  array<int|string, array<string, mixed>>  $packaging  las presentaciones con sus unidades reales
     */
    public function realYield(ProductionOrder $order, array $packaging, ?string $remnantQuantity): string
    {
        $packaged = $this->packagedEquivalent($order, $packaging);

        return $this->hasRemnant($remnantQuantity)
            ? $this->calculator->add($packaged, (string) $remnantQuantity, 4)
            : $packaged;
    }

    /**
     * Lo envasado, en la unidad del producto: unidades reales × contenido de cada presentación del plan. Una fila que no
     * es del plan de la orden no suma.
     *
     * @param  array<int|string, array<string, mixed>>  $packaging
     */
    public function packagedEquivalent(ProductionOrder $order, array $packaging): string
    {
        $order->loadMissing('packagingPlans.productVariant');
        $plans = $order->packagingPlans->keyBy('id');
        $total = '0';

        foreach ($packaging as $row) {
            $plan = $plans->get((int) ($row['id'] ?? 0));
            $units = $this->calculator->normalize($row['actual_units'] ?? '0');

            if ($plan === null || $plan->productVariant === null || ! $this->calculator->isPositive($units)) {
                continue;
            }

            $presentationValue = (string) $plan->productVariant->presentation_value;
            $total = $this->calculator->add($total, $this->calculator->mul($units, $presentationValue, 4), 4);
        }

        return $total;
    }

    /**
     * Los galones de un sobrante pesado: la planta digita kilos y los galones definen el reparto de costos. Solo el
     * servidor los calcula, y solo aquí (también los del derrame). `null` si no hay kilos mayores a 0 o no hay peso por
     * galón.
     */
    public function remnantQuantity(mixed $kilos, mixed $density): ?string
    {
        if (! $this->isPositiveAmount($kilos) || ! $this->isPositiveAmount($density)) {
            return null;
        }

        return $this->calculator->div((string) $kilos, (string) $density, 4);
    }

    private function isPositiveAmount(mixed $amount): bool
    {
        return $amount !== null && $amount !== ''
            && $this->calculator->isPositive((string) $amount);
    }

    /**
     * @param  Collection<int, mixed>  $expected
     * @param  Collection<int, mixed>  $sent
     */
    private function sameIds(Collection $expected, Collection $sent): bool
    {
        $normalize = fn (Collection $ids): array => $ids->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();

        return $normalize($expected) === $normalize($sent);
    }
}
