<?php

declare(strict_types=1);

namespace App\Services\Production;

use App\Enums\ProductionOrderStatus;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderConsumptionReason;
use App\Models\ProductionOrderDetail;
use App\Models\ProductionOrderLineAdjustment;
use App\Models\ProductionOrderProductLine;
use App\Models\RawMaterial;
use App\Services\DecimalCalculator;
use App\Support\NumberFormat;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * La tolerancia de consumo de una OP, en un solo lugar: enviar a revisión, completar, el detalle de la OP y la alerta de
 * sobreconsumo leen de aquí si una materia prima se pasó de lo planeado. La pantalla no repite la cuenta.
 *
 * Por materia prima, en su unidad y dentro de la misma OP: consumido = lo real de todas sus líneas (pasos) + sus ajustes
 * de línea, contra planeado = lo planeado de todas sus líneas. Se pasa si consumido > planeado × (1 + % / 100); justo en
 * el límite no se pasa. Se compara por materia prima y no por línea: 30 kg en un paso y 30 en otro, gastar 60 en el
 * primero y 0 en el segundo no es pasarse. Una materia prima sin nada planeado (solo por ajuste) no se evalúa: el ajuste
 * ya trae su motivo. Un rendimiento menor al planeado no es un error y no se mira aquí.
 *
 * El motivo se pide solo si lo real **sin ajustes** pasa el límite: el exceso que viene de ajustes de línea ya tiene el
 * suyo. La alerta cuenta todo (`exceeds`), porque el costo es real.
 *
 * El % de cada materia prima es el de su familia (`raw_material_families.consumption_tolerance_percentage`) o, si la
 * familia no tiene, el general (`config/production.php`). Al completar, cada línea guarda el suyo: la completada sigue
 * mostrando lo que se evaluó aunque cambie el de la familia (las completadas antes usan el que guardó la orden).
 *
 * Lo mismo para el producto terminado que la OP lleva como ingrediente (PR E2a de PT consumible), aparte y en kilos: lo
 * gastado de todas sus líneas contra lo planeado de todas sus líneas, siempre con el % general (no tiene familia). Un producto sin nada planeado (solo
 * líneas agregadas en la orden) no se evalúa. No tiene ajustes de línea: si se pasa, pide motivo. Su motivo va en
 * `product_overconsumption_reasons.<id del producto>`, una llave aparte para que un id de MP y uno de producto no choquen.
 *
 * Lote escalado (`batchScale`): si la planta hizo un lote más grande que el planeado (5 bidones en vez de 4), no se pasó,
 * gastó más porque salió más. Lo esperado es lo planeado × el factor del lote, y contra eso se mide la tolerancia. El
 * factor es lo menor entre cuánto creció el rendimiento real (envasado + sobrante contra lo proyectado) y cuánto creció
 * cada materia prima y cada producto de la fórmula; nunca menos de 1. Así el lote cuenta como escalado solo hasta donde
 * crecieron todos juntos: si solo subió el solvente, el factor queda en 1 y se mide como siempre. Nunca pide un motivo que
 * sin el factor no se pediría. Lo que salió se cuenta sin lo que entró por fuera de la fórmula (productos o saldos
 * agregados en la orden y ajustes de línea, pasados a la unidad del producto con su peso): si no, un saldo agregado haría
 * pasar un desperdicio por un lote más grande. Si algo de fuera no se puede pasar a esa unidad, el factor es 1.
 *
 * El derrame registrado, como los ajustes de línea, ya explica su parte: al pedir motivo, lo que salió incluye el derrame
 * (sus kilos en galones), y el exceso que cubre no pide motivo. La alerta y el costo del exceso lo miden sin el derrame,
 * porque lo derramado se gastó y costó (`explained_by` dice qué cubrió lo que se pasa sin pedir motivo).
 *
 * @phpstan-type ConsumptionRow array{
 *   raw_material_id: int,
 *   code: string|null,
 *   unit: string|null,
 *   planned: string,
 *   expected: string,
 *   batch_scale_percentage: string|null,
 *   consumed: string,
 *   consumed_without_adjustments: string,
 *   limit: string,
 *   tolerance_percentage: string,
 *   excess_percentage: string,
 *   exceeds: bool,
 *   needs_reason: bool,
 *   reason_consumed: string,
 *   reason_expected: string,
 *   reason_batch_scale_percentage: string|null,
 *   reason_excess_percentage: string,
 *   spillage_in_scale: bool,
 *   explained_by: string|null
 * }
 * @phpstan-type ProductConsumptionRow array{
 *   product_id: int,
 *   name: string|null,
 *   unit: string,
 *   planned: string,
 *   expected: string,
 *   batch_scale_percentage: string|null,
 *   consumed: string,
 *   limit: string,
 *   tolerance_percentage: string,
 *   excess_percentage: string,
 *   exceeds: bool,
 *   needs_reason: bool,
 *   reason_consumed: string,
 *   reason_expected: string,
 *   reason_batch_scale_percentage: string|null,
 *   reason_excess_percentage: string,
 *   spillage_in_scale: bool,
 *   explained_by: string|null
 * }
 */
class ProductionOrderConsumptionCheck
{
    public const REASON_MAX_LENGTH = 500;

    /** Lo que se pasa sin pedir motivo, por qué (`explained_by`). */
    public const EXPLAINED_BY_LINE_ADJUSTMENTS = 'line_adjustments';

    public const EXPLAINED_BY_SPILLAGE = 'spillage';

    public const EXPLAINED_BY_SPILLAGE_AND_LINE_ADJUSTMENTS = 'spillage_and_line_adjustments';

    public function __construct(
        private readonly DecimalCalculator $calculator,
        private readonly ProductLineCosts $productLineCosts,
        private readonly ProductionOrderCompletionLines $completionLines,
    ) {}

    /** El % general vigente (`config/production.php`): el de las familias sin el suyo y el del producto terminado. */
    public function currentTolerancePercentage(): string
    {
        return $this->calculator->round((string) config('production.consumption_tolerance_percentage'), 2);
    }

    /**
     * El % vigente de cada materia prima: el de la familia de su categoría o, si no tiene, el general. Una consulta para
     * todas. También vale el de una familia desactivada: desactivarla solo impide elegirla en categorías nuevas, y las
     * que ya la tienen siguen agrupadas en ella.
     *
     * @param  list<int>  $rawMaterialIds
     * @return array<int, string> id de la materia prima => %
     */
    public function tolerancesByMaterial(array $rawMaterialIds): array
    {
        if ($rawMaterialIds === []) {
            return [];
        }

        $general = $this->currentTolerancePercentage();
        $byFamily = RawMaterial::query()
            ->leftJoin('raw_material_categories', 'raw_material_categories.id', '=', 'raw_materials.category_id')
            ->leftJoin('raw_material_families', 'raw_material_families.id', '=', 'raw_material_categories.family_id')
            ->whereIn('raw_materials.id', $rawMaterialIds)
            ->pluck('raw_material_families.consumption_tolerance_percentage', 'raw_materials.id');

        $tolerances = [];
        foreach ($rawMaterialIds as $id) {
            $family = $byFamily->get($id);
            $tolerances[(int) $id] = $family !== null ? $this->calculator->round((string) $family, 2) : $general;
        }

        return $tolerances;
    }

    /**
     * Cada materia prima planeada de la orden, con lo consumido y si se pasa.
     *
     * @param  array<int, string>|null  $actualByLine  id de la línea => lo real, ya en la unidad de la materia prima. Sin
     *                                                 él, lo guardado en cada línea (vacío cuenta como 0).
     * @param  string|null  $orderTolerance  al mostrar una completada, el % que guardó la orden: cada línea usa el suyo y,
     *                                       si no tiene (completada antes de la tolerancia por familia), este. Sin él, el
     *                                       vigente de cada materia prima.
     * @param  array<int, string>|null  $tolerances  el vigente de cada materia prima, si quien llama ya lo tiene
     *                                               (`tolerancesByMaterial`): completar lo calcula una vez para evaluar y
     *                                               para guardarlo en las líneas, así los dos no pueden diferir.
     * @param  string  $scale  el factor del lote (`batchScale`): lo esperado es lo planeado × este; con 1, lo planeado.
     * @param  string|null  $reasonScale  el factor con el derrame, para pedir motivo (`scales`); sin él, `$scale`.
     * @return list<ConsumptionRow>
     */
    public function evaluate(ProductionOrder $order, ?array $actualByLine = null, ?string $orderTolerance = null, ?array $tolerances = null, string $scale = '1', ?string $reasonScale = null): array
    {
        $order->loadMissing('lineAdjustments');

        $adjustedByMaterial = [];
        foreach ($order->lineAdjustments as $adjustment) {
            /** @var ProductionOrderLineAdjustment $adjustment */
            $id = (int) $adjustment->raw_material_id;
            $adjustedByMaterial[$id] = $this->calculator->add($adjustedByMaterial[$id] ?? '0', (string) $adjustment->quantity, 4);
        }

        $materials = $this->materialTotals($order, $actualByLine);

        /** @var array<int, string|null> $stored el % que guardó la línea al completar */
        $stored = [];
        // Lo guardado solo cuenta al mostrar una completada (`forOrder` pasa el % de la orden); si no, se mide con el vigente.
        $showingCompleted = $orderTolerance !== null;
        foreach ($order->details as $detail) {
            /** @var ProductionOrderDetail $detail */
            $id = (int) $detail->raw_material_id;
            $stored[$id] ??= $showingCompleted && $detail->consumption_tolerance_percentage !== null
                ? (string) $detail->consumption_tolerance_percentage
                : null;
        }

        // El guardado en la línea; si no, el de la orden; si no, el vigente (una consulta para las que lo necesitan).
        $pending = array_keys(array_filter($stored, fn (?string $tolerance): bool => $tolerance === null));
        $current = $orderTolerance === null ? ($tolerances ?? $this->tolerancesByMaterial($pending)) : [];

        $rows = [];
        foreach ($materials as $id => $material) {
            if (! $this->calculator->isPositive($material['planned'])) {
                continue;
            }

            $tolerance = $stored[$id] ?? $orderTolerance ?? $current[$id];
            $consumed = $this->calculator->add($material['actual'], $adjustedByMaterial[$id] ?? '0', 4);

            $rows[] = [
                'raw_material_id' => $id,
                'code' => $material['code'],
                'unit' => $material['unit'],
                ...$this->measure($material['planned'], $consumed, $material['actual'], $tolerance, $scale, $reasonScale ?? $scale),
                'consumed_without_adjustments' => $material['actual'],
            ];
        }

        return $rows;
    }

    /**
     * Cada producto planeado de la orden, en kilos, con lo gastado y si se pasa.
     *
     * @param  array<int, string>|null  $actualByLine  id de la línea de producto => lo gastado en kilos. Sin él, lo guardado
     *                                                 (`actual_kg`; vacío cuenta como 0).
     * @param  string|null  $tolerancePercentage  sin él, el general vigente (el producto no tiene familia)
     * @param  string  $scale  el factor del lote (`batchScale`), el mismo de las materias primas
     * @param  string|null  $reasonScale  el factor con el derrame, para pedir motivo (`scales`); sin él, `$scale`.
     * @return list<ProductConsumptionRow>
     */
    public function evaluateProducts(ProductionOrder $order, ?array $actualByLine = null, ?string $tolerancePercentage = null, string $scale = '1', ?string $reasonScale = null): array
    {
        $tolerance = $tolerancePercentage ?? $this->currentTolerancePercentage();

        $rows = [];
        foreach ($this->productTotals($order, $actualByLine) as $id => $product) {
            if (! $this->calculator->isPositive($product['planned'])) {
                continue;
            }

            $rows[] = [
                'product_id' => $id,
                'name' => $product['name'],
                'unit' => 'kg',
                ...$this->measure($product['planned'], $product['actual'], $product['actual'], $tolerance, $scale, $reasonScale ?? $scale),
            ];
        }

        return $rows;
    }

    /**
     * El factor del lote escalado (ver la clase): lo menor entre el rendimiento real ÷ lo proyectado y lo real ÷ lo
     * planeado de cada materia prima (sin sus ajustes de línea, que traen su propio motivo) y de cada producto de la
     * fórmula; nunca menos de 1. Sin rendimiento real o sin cantidad proyectada, 1.
     *
     * @param  string|null  $realYield  envasado + sobrante, en la unidad del producto (`ProductionOrderCompletionLines`)
     * @param  array<int, string>|null  $actualByLine  como en `evaluate`
     * @param  array<int, string>|null  $actualByProductLine  como en `evaluateProducts`
     */
    public function batchScale(ProductionOrder $order, ?string $realYield, ?array $actualByLine = null, ?array $actualByProductLine = null): string
    {
        $projected = (string) ($order->quantity ?? '0');

        if ($realYield === null || $realYield === '' || ! $this->calculator->isPositive($projected)) {
            return '1';
        }

        $scale = $this->calculator->div($realYield, $projected, 8);
        $totals = [...array_values($this->materialTotals($order, $actualByLine)), ...array_values($this->productTotals($order, $actualByProductLine))];

        foreach ($totals as $total) {
            if ($this->calculator->cmp($scale, '1', 8) <= 0) {
                break;
            }

            if (! $this->calculator->isPositive($total['planned'])) {
                continue;
            }

            $grew = $this->calculator->div($total['actual'], $total['planned'], 8);

            if ($this->calculator->cmp($grew, $scale, 8) < 0) {
                $scale = $grew;
            }
        }

        return $this->calculator->cmp($scale, '1', 8) > 0 ? $scale : '1';
    }

    /**
     * Los dos factores del lote: el de la alerta y el costo (lo que salió de la fórmula) y el que pide motivo (eso más el
     * derrame, que ya explica su parte). Sin derrame, los dos son el mismo; sin lo que salió, 1.
     *
     * @param  array{yield: string, spilled: string|null, density: string|null}|null  $output  lo que salió
     *                                                                                         (`ProductionOrderCompletionLines::outputFromData`)
     * @param  array<int, string>|null  $actualByLine  como en `evaluate`
     * @param  array<int, string>|null  $actualByProductLine  como en `evaluateProducts`
     * @return array{0: string, 1: string} [alerta, motivo]
     */
    public function scales(ProductionOrder $order, ?array $output, ?array $actualByLine = null, ?array $actualByProductLine = null): array
    {
        $formulaYield = $output !== null ? $this->formulaYield($order, $output['yield'], $output['density'], $actualByProductLine) : null;

        if ($formulaYield === null) {
            return ['1', '1'];
        }

        $scale = $this->batchScale($order, $formulaYield, $actualByLine, $actualByProductLine);
        $spilled = $output['spilled'] ?? null;

        if ($spilled === null || ! $this->calculator->isPositive($spilled)) {
            return [$scale, $scale];
        }

        return [$scale, $this->batchScale($order, $this->calculator->add($formulaYield, $spilled, 8), $actualByLine, $actualByProductLine)];
    }

    /**
     * Lo que salió de la fórmula: el rendimiento menos lo que entró por fuera de ella, en la unidad del producto. Por
     * fuera: los productos agregados en la orden (sin nada planeado, en kilos) y los ajustes de línea (en la unidad de su
     * materia prima, pasados a kilos). Los kilos se pasan con el peso por unidad. Null si algo de fuera no se puede pasar
     * (sin peso por unidad, o un ajuste en una unidad sin equivalencia en kilos): no se sabe cuánto creció el lote.
     *
     * @param  array<int, string>|null  $actualByProductLine  como en `evaluateProducts`
     */
    private function formulaYield(ProductionOrder $order, string $realYield, ?string $density, ?array $actualByProductLine): ?string
    {
        $order->loadMissing(['productLines', 'lineAdjustments.rawMaterial.unitOfMeasure']);

        $outsideKg = '0';
        foreach ($order->productLines as $line) {
            /** @var ProductionOrderProductLine $line */
            if ($line->planned_kg !== null && $this->calculator->isPositive((string) $line->planned_kg)) {
                continue;
            }

            $actual = $actualByProductLine !== null && array_key_exists((int) $line->id, $actualByProductLine)
                ? (string) $actualByProductLine[(int) $line->id]
                : (string) ($line->actual_kg ?? '0');
            $outsideKg = $this->calculator->add($outsideKg, $actual === '' ? '0' : $actual, 8);
        }

        foreach ($order->lineAdjustments as $adjustment) {
            /** @var ProductionOrderLineAdjustment $adjustment */
            $quantity = (string) $adjustment->quantity;

            if ($this->calculator->isZero($quantity, 8)) {
                continue;
            }

            $toKg = $adjustment->rawMaterial?->unitOfMeasure?->to_kg_conversion;

            if ($toKg === null || $this->calculator->isZero((string) $toKg, 6)) {
                return null;
            }

            $outsideKg = $this->calculator->add($outsideKg, $this->calculator->mul($quantity, (string) $toKg, 8), 8);
        }

        if ($this->calculator->isZero($outsideKg, 8)) {
            return $realYield;
        }

        if ($density === null || ! $this->calculator->isPositive($density)) {
            return null;
        }

        return $this->calculator->sub($realYield, $this->calculator->div($outsideKg, $density, 8), 8);
    }

    /**
     * Lo planeado y lo real (sin ajustes de línea) de cada materia prima de la orden, sumando sus líneas.
     *
     * @param  array<int, string>|null  $actualByLine  como en `evaluate`
     * @return array<int, array{code: string|null, unit: string|null, planned: string, actual: string}>
     */
    private function materialTotals(ProductionOrder $order, ?array $actualByLine): array
    {
        $order->loadMissing('details.rawMaterial.unitOfMeasure');

        $materials = [];
        foreach ($order->details as $detail) {
            /** @var ProductionOrderDetail $detail */
            $id = (int) $detail->raw_material_id;
            $actual = $actualByLine !== null && array_key_exists((int) $detail->id, $actualByLine)
                ? (string) $actualByLine[(int) $detail->id]
                : (string) ($detail->actual_quantity ?? '0');

            $materials[$id] ??= [
                'code' => $detail->rawMaterial?->code,
                'unit' => $detail->rawMaterial?->unitOfMeasure?->symbol,
                'planned' => '0',
                'actual' => '0',
            ];
            $materials[$id]['planned'] = $this->calculator->add($materials[$id]['planned'], (string) $detail->planned_quantity, 4);
            $materials[$id]['actual'] = $this->calculator->add($materials[$id]['actual'], $actual, 4);
        }

        return $materials;
    }

    /**
     * Lo planeado y lo gastado, en kilos, de cada producto de la fórmula, sumando sus líneas.
     *
     * @param  array<int, string>|null  $actualByLine  como en `evaluateProducts`
     * @return array<int, array{name: string|null, planned: string, actual: string}>
     */
    private function productTotals(ProductionOrder $order, ?array $actualByLine): array
    {
        $order->loadMissing('productLines.product:id,name');

        $products = [];
        foreach ($order->productLines as $line) {
            /** @var ProductionOrderProductLine $line */
            $id = (int) $line->product_id;
            $actual = $actualByLine !== null && array_key_exists((int) $line->id, $actualByLine)
                ? (string) $actualByLine[(int) $line->id]
                : (string) ($line->actual_kg ?? '0');

            $products[$id] ??= ['name' => $line->product?->name, 'planned' => '0', 'actual' => '0'];
            $products[$id]['planned'] = $this->calculator->add($products[$id]['planned'], (string) ($line->planned_kg ?? '0'), 4);
            $products[$id]['actual'] = $this->calculator->add($products[$id]['actual'], $actual === '' ? '0' : $actual, 4);
        }

        return $products;
    }

    /**
     * Lo esperado, el límite, el exceso y si se pasa: una sola cuenta para materias primas y productos.
     * `$consumedForReason` es lo que pide motivo (en una MP, sin sus ajustes de línea). Lo esperado es lo planeado × el
     * factor del lote; con 1, lo planeado, y `batch_scale_percentage` va null. Se pasa (`exceeds`, la alerta) contra el
     * factor sin el derrame y con todo lo gastado; pide motivo (`needs_reason`) contra el factor con él y sin los ajustes de
     * línea (`reason_*`: las cifras que dicen el 422 y el campo del motivo).
     *
     * @return array{planned: string, expected: string, batch_scale_percentage: string|null, consumed: string, limit: string, tolerance_percentage: string, excess_percentage: string, exceeds: bool, needs_reason: bool, reason_consumed: string, reason_expected: string, reason_batch_scale_percentage: string|null, reason_excess_percentage: string, spillage_in_scale: bool, explained_by: string|null}
     */
    private function measure(string $planned, string $consumed, string $consumedForReason, string $tolerance, string $scale, string $reasonScale): array
    {
        $factor = $this->calculator->add('1', $this->calculator->div($tolerance, '100', 8), 8);
        [$expected, $limit] = $this->expectedAndLimit($planned, $scale, $factor);
        [$reasonExpected, $reasonLimit] = $this->expectedAndLimit($planned, $reasonScale, $factor);
        $exceeds = $this->calculator->cmp($consumed, $limit, 8) > 0;
        $needsReason = $this->calculator->cmp($consumedForReason, $reasonLimit, 8) > 0;

        // Lo que se pasa sin pedir motivo: si lo real sin ajustes ya pasaba el límite de la alerta, lo cubrió el derrame
        // (y los ajustes, si sumaron); si no, solo los ajustes.
        $explainedBy = null;
        if ($exceeds && ! $needsReason) {
            $spillage = $this->calculator->cmp($consumedForReason, $limit, 8) > 0;
            $adjustments = $this->calculator->cmp($consumed, $consumedForReason, 8) > 0;
            $explainedBy = match (true) {
                $spillage && $adjustments => self::EXPLAINED_BY_SPILLAGE_AND_LINE_ADJUSTMENTS,
                $spillage => self::EXPLAINED_BY_SPILLAGE,
                default => self::EXPLAINED_BY_LINE_ADJUSTMENTS,
            };
        }

        return [
            'planned' => $planned,
            'expected' => $this->calculator->round($expected, 4),
            'batch_scale_percentage' => $this->scalePercentage($scale),
            'consumed' => $consumed,
            'limit' => $this->calculator->round($limit, 4),
            'tolerance_percentage' => $tolerance,
            'excess_percentage' => $this->excessPercentage($consumed, $expected),
            'exceeds' => $exceeds,
            'needs_reason' => $needsReason,
            'reason_consumed' => $consumedForReason,
            'reason_expected' => $this->calculator->round($reasonExpected, 4),
            'reason_batch_scale_percentage' => $this->scalePercentage($reasonScale),
            'reason_excess_percentage' => $this->excessPercentage($consumedForReason, $reasonExpected),
            'spillage_in_scale' => $this->calculator->cmp($reasonScale, $scale, 8) > 0,
            'explained_by' => $explainedBy,
        ];
    }

    /**
     * Lo esperado (lo planeado × el factor) y su límite con la tolerancia. Lo esperado va a 4 decimales, los de las
     * cantidades: el factor es un cociente cortado a 8 (7 ÷ 3), y sin redondear lo esperado de la materia prima que puso
     * el factor quedaría en 6,99999999 contra 7 gastados, un exceso falso que con tolerancia 0 % pediría motivo.
     *
     * @return array{0: string, 1: string}
     */
    private function expectedAndLimit(string $planned, string $scale, string $toleranceFactor): array
    {
        $expected = $this->calculator->cmp($scale, '1', 8) > 0
            ? $this->calculator->round($this->calculator->mul($planned, $scale, 8), 4)
            : $planned;

        return [$expected, $this->calculator->mul($expected, $toleranceFactor, 8)];
    }

    /** «125.00» si el lote se escaló; null con 1. */
    private function scalePercentage(string $scale): ?string
    {
        return $this->calculator->cmp($scale, '1', 8) > 0 ? $this->calculator->round($this->calculator->mul($scale, '100', 8), 2) : null;
    }

    private function excessPercentage(string $consumed, string $expected): string
    {
        return $this->calculator->round(
            $this->calculator->mul($this->calculator->div($this->calculator->sub($consumed, $expected, 8), $expected, 8), '100', 8),
            2,
        );
    }

    /**
     * Lo que la orden muestra con lo guardado: las materias primas que se pasan, con su motivo. Completada, con el % con
     * que se evaluó al completar (una anterior a la tolerancia no lo tiene y no marca nada) y el costo del exceso; en
     * revisión, con el vigente. Pendiente, en curso o cancelada: nada (lo digitado aún no es lo entregado).
     *
     * @return list<ConsumptionRow&array{reason: string|null, extra_cost: string|null}>
     */
    public function forOrder(ProductionOrder $order): array
    {
        $tolerance = $this->shownTolerance($order);

        if ($tolerance === null) {
            return [];
        }

        // En revisión, el vigente de cada materia prima; completada, el que guardó cada línea (o la orden).
        $orderTolerance = $order->status === ProductionOrderStatus::Completed ? $tolerance : null;

        $order->loadMissing('consumptionReasons');
        $reasons = $order->consumptionReasons->whereNotNull('raw_material_id')->pluck('reason', 'raw_material_id');
        $isCompleted = $order->status === ProductionOrderStatus::Completed;

        return array_values(array_map(
            fn (array $row): array => [
                ...$row,
                'reason' => $reasons->get($row['raw_material_id']),
                'extra_cost' => $isCompleted ? $this->extraCost($order, $row) : null,
            ],
            array_filter($this->evaluate($order, null, $orderTolerance, null, ...$this->storedScales($order)), fn (array $row): bool => $row['exceeds']),
        ));
    }

    /**
     * Lo mismo que `forOrder` para los productos: los que se pasan, con su motivo y, completada, el costo del exceso.
     *
     * @return list<ProductConsumptionRow&array{reason: string|null, extra_cost: string|null}>
     */
    public function productsForOrder(ProductionOrder $order): array
    {
        $tolerance = $this->shownTolerance($order);

        if ($tolerance === null) {
            return [];
        }

        $order->loadMissing('consumptionReasons');
        $reasons = $order->consumptionReasons->whereNotNull('product_id')->pluck('reason', 'product_id');
        $exceeding = array_filter($this->evaluateProducts($order, null, $tolerance, ...$this->storedScales($order)), fn (array $row): bool => $row['exceeds']);
        // El costo de las líneas, una sola vez para todos los productos que se pasan (solo completada y si hay alguno).
        $lineCosts = $order->status === ProductionOrderStatus::Completed && $exceeding !== []
            ? $this->productLineCosts->forOrder($order, true)
            : null;

        return array_values(array_map(
            fn (array $row): array => [
                ...$row,
                'reason' => $reasons->get($row['product_id']),
                'extra_cost' => $lineCosts !== null ? $this->productExtraCost($order, $row, $lineCosts) : null,
            ],
            $exceeding,
        ));
    }

    /**
     * Enviar a revisión y completar: con lo real ya convertido, 422 si a una materia prima o a un producto que se pasa
     * le falta el motivo (`overconsumption_reasons.<id de la materia prima>`, `product_overconsumption_reasons.<id del
     * producto>`); si no, guarda los motivos. El de uno que ya no lo necesita se borra. Corre dentro de la transacción de
     * la acción, con la orden bloqueada.
     *
     * @param  array<int|string, array<string, mixed>>  $ingredients  las líneas enviadas, con `actual_quantity` ya en la
     *                                                                unidad de la materia prima (`ProductionOrderLineUnits`)
     * @param  array<int|string, mixed>  $reasons  id de la materia prima => motivo
     * @param  array<int|string, array<string, mixed>>  $productLines  las líneas de producto enviadas: id, actual_kg
     * @param  array<int|string, mixed>  $productReasons  id del producto => motivo
     * @param  array<int, string>|null  $tolerances  el % vigente de cada materia prima, si quien llama ya lo calculó
     * @param  array{yield: string, spilled: string|null, density: string|null}|null  $output  lo que salió, enviado
     *                                                                                         (`ProductionOrderCompletionLines::outputFromData`):
     *                                                                                         con él se mide el lote escalado
     *
     * @throws ValidationException si falta un motivo
     */
    public function recordReasons(ProductionOrder $order, array $ingredients, array $reasons, int $userId, array $productLines = [], array $productReasons = [], ?array $tolerances = null, ?array $output = null): void
    {
        $actualByLine = collect($ingredients)
            ->mapWithKeys(fn (array $row): array => [(int) $row['id'] => (string) $row['actual_quantity']])
            ->all();
        $actualByProductLine = collect($productLines)
            ->mapWithKeys(fn (array $row): array => [(int) $row['id'] => (string) ($row['actual_kg'] ?? '0')])
            ->all();
        $scales = $this->scales($order, $output, $actualByLine, $actualByProductLine);
        $errors = [];

        $writtenMaterials = $this->typedReasons(
            array_filter($this->evaluate($order, $actualByLine, null, $tolerances, ...$scales), fn (array $row): bool => $row['needs_reason']),
            'raw_material_id',
            'overconsumption_reasons',
            $reasons,
            $errors,
        );
        $writtenProducts = $this->typedReasons(
            array_filter($this->evaluateProducts($order, $actualByProductLine, null, ...$scales), fn (array $row): bool => $row['needs_reason']),
            'product_id',
            'product_overconsumption_reasons',
            $productReasons,
            $errors,
        );

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $stored = $order->consumptionReasons()->get();
        $this->saveReasons($order, $stored->whereNotNull('raw_material_id')->keyBy('raw_material_id'), 'raw_material_id', $writtenMaterials, $userId);
        $this->saveReasons($order, $stored->whereNotNull('product_id')->keyBy('product_id'), 'product_id', $writtenProducts, $userId);

        $order->unsetRelation('consumptionReasons');
    }

    /**
     * Los motivos escritos de lo que lo necesita, por id; un 422 por cada uno que falta.
     *
     * @param  array<int, array<string, mixed>>  $needing
     * @param  array<int|string, mixed>  $typed
     * @param  array<string, string>  $errors
     * @return array<int, string>
     */
    private function typedReasons(array $needing, string $idKey, string $field, array $typed, array &$errors): array
    {
        $written = [];

        foreach ($needing as $row) {
            $id = (int) $row[$idKey];
            $reason = trim((string) ($typed[$id] ?? ''));

            if ($reason === '') {
                $errors["{$field}.{$id}"] = $this->reasonRequiredMessage($row);

                continue;
            }

            $written[$id] = $reason;
        }

        return $written;
    }

    /**
     * Guarda los motivos escritos y borra los que ya no se necesitan, uno por uno para que la auditoría registre cada
     * cambio.
     *
     * @param  Collection<int|string, ProductionOrderConsumptionReason>  $existing
     * @param  array<int, string>  $written
     */
    private function saveReasons(ProductionOrder $order, Collection $existing, string $idKey, array $written, int $userId): void
    {
        foreach ($existing as $id => $stored) {
            if (! array_key_exists((int) $id, $written)) {
                $stored->delete();
            }
        }

        foreach ($written as $id => $reason) {
            $stored = $existing->get($id);

            if ($stored !== null) {
                $stored->update(['reason' => $reason]);

                continue;
            }

            $order->consumptionReasons()->create([
                $idKey => $id,
                'reason' => $reason,
                'created_by' => $userId,
            ]);
        }
    }

    /**
     * El % general con que la orden muestra lo que se pasó (el del producto terminado, y el de las líneas de materia prima
     * de una completada antes de la tolerancia por familia): completada, el que se guardó al completar (una anterior a la
     * tolerancia no lo tiene y no marca nada); en revisión, el vigente; si no, ninguno.
     */
    private function shownTolerance(ProductionOrder $order): ?string
    {
        return match ($order->status) {
            ProductionOrderStatus::Completed => $order->consumption_tolerance_percentage !== null
                ? (string) $order->consumption_tolerance_percentage
                : null,
            ProductionOrderStatus::PendingReview => $this->currentTolerancePercentage(),
            default => null,
        };
    }

    /**
     * Los dos factores del lote de una orden entregada (`scales`), con lo guardado: lo que salió
     * (`ProductionOrderCompletionLines::storedOutput`) y lo real de cada línea.
     *
     * @return array{0: string, 1: string} [alerta, motivo]
     */
    public function storedScales(ProductionOrder $order): array
    {
        return $this->scales($order, $this->completionLines->storedOutput($order));
    }

    /**
     * El «Lote escalado» que muestra la OP entregada (en revisión o completada): el factor sin el derrame y, si el derrame
     * lo cambia, con él. Null los dos si no se escaló o si aún no se entrega (lo digitado todavía no es lo entregado).
     *
     * @return array{batch_scale_percentage: string|null, batch_scale_with_spillage_percentage: string|null}
     */
    public function shownBatchScales(ProductionOrder $order): array
    {
        if (! in_array($order->status, [ProductionOrderStatus::PendingReview, ProductionOrderStatus::Completed], true)) {
            return ['batch_scale_percentage' => null, 'batch_scale_with_spillage_percentage' => null];
        }

        [$scale, $reasonScale] = $this->storedScales($order);

        return [
            'batch_scale_percentage' => $this->scalePercentage($scale),
            'batch_scale_with_spillage_percentage' => $this->calculator->cmp($reasonScale, $scale, 8) > 0 ? $this->scalePercentage($reasonScale) : null,
        ];
    }

    /**
     * Lo que costó el exceso sobre lo esperado: (consumido − esperado) × el costo real por unidad de esa materia prima
     * en la orden (promedio ponderado de sus líneas). Solo con la orden completada, que es cuando las líneas tienen su
     * costo real; null si sus líneas no consumieron nada (todo vino por ajustes).
     *
     * @param  ConsumptionRow  $row
     */
    public function extraCost(ProductionOrder $order, array $row): ?string
    {
        $lines = $order->details->filter(fn (ProductionOrderDetail $detail): bool => (int) $detail->raw_material_id === $row['raw_material_id']);
        $quantity = $this->calculator->sum($lines->map(fn (ProductionOrderDetail $detail): string => (string) ($detail->actual_quantity ?? '0'))->all());

        if (! $this->calculator->isPositive($quantity)) {
            return null;
        }

        $cost = $this->calculator->sum($lines->map(fn (ProductionOrderDetail $detail): string => (string) ($detail->total_cost ?? '0'))->all());
        $unitCost = $this->calculator->div($cost, $quantity, 8);

        return $this->calculator->round(
            $this->calculator->mul($this->calculator->sub($row['consumed'], $row['expected'], 4), $unitCost, 8),
            4,
        );
    }

    /**
     * Lo que costó el exceso de un producto: (gastado − esperado) × su costo por kilo en la orden, el de sus líneas
     * (`ProductLineCosts`: costo ÷ lo que salió de sus fuentes, con lo que volvió al saldo ya descontado). Null si alguna
     * línea del producto no tiene costo por kilo (por ejemplo, un lote sin peso por galón): el exceso es del producto
     * entero, y calcularlo con solo una parte de sus líneas mostraría una cifra que parece completa y no lo es.
     * `$lineCosts` es el resultado de `ProductLineCosts::forOrder`, si ya se calculó; sin él, se calcula aquí.
     *
     * @param  ProductConsumptionRow  $row
     * @param  array<int, array{covered_kg: string, used_kg: string, has_unknown_kg: bool, cost: string|null, unit_cost: string|null}>|null  $lineCosts
     */
    public function productExtraCost(ProductionOrder $order, array $row, ?array $lineCosts = null): ?string
    {
        $lineIds = $order->productLines
            ->filter(fn (ProductionOrderProductLine $line): bool => (int) $line->product_id === $row['product_id'])
            ->map(fn (ProductionOrderProductLine $line): int => (int) $line->id)
            ->all();
        $costs = array_intersect_key($lineCosts ?? $this->productLineCosts->forOrder($order, true), array_flip($lineIds));

        // Sin el costo por kilo de todas sus líneas no hay cifra: ni parcial ni estimada.
        if ($costs === [] || in_array(null, array_column($costs, 'unit_cost'), true)) {
            return null;
        }

        // Con varias líneas, el costo por kilo ponderado: el costo total sobre los kilos que salieron de sus fuentes.
        $cost = $this->calculator->sum(array_map(fn (array $costs): string => (string) $costs['cost'], $costs), 8);
        $kilos = $this->calculator->sum(array_column($costs, 'used_kg'), 8);

        if (! $this->calculator->isPositive($kilos)) {
            return null;
        }

        return $this->calculator->round(
            $this->calculator->mul($this->calculator->sub($row['consumed'], $row['expected'], 4), $this->calculator->div($cost, $kilos, 8), 8),
            4,
        );
    }

    /**
     * «S-7: 55,6 kg de 38,65 planeados (+43,9%)» o «ESMALTE BLANCO: 510 kg de 462,3 planeados (+10,3%)». Con el lote
     * escalado, contra lo esperado: «S-3: 72 kg de 66 esperados con el lote al 125%, 52,8 planeados (+9,1%)».
     *
     * @param  ConsumptionRow|ProductConsumptionRow  $row
     */
    public function summary(array $row, bool $withSpillage = false): string
    {
        return sprintf(
            '%s: %s%s de %s (+%s)',
            $this->label($row),
            NumberFormat::quantity($row['consumed']),
            $row['unit'] !== null ? " {$row['unit']}" : '',
            $this->baseLabel($row, $withSpillage),
            $this->excessLabel($row),
        );
    }

    /**
     * Contra qué se midió: «38,65 planeados» o, con el lote escalado, «66 esperados con el lote al 125%, 52,8 planeados».
     * `$withSpillage`: el factor incluye el derrame («… con el lote al 125% (derrame incluido), …»).
     *
     * @param  ConsumptionRow|ProductConsumptionRow  $row
     */
    public function baseLabel(array $row, bool $withSpillage = false): string
    {
        if ($row['batch_scale_percentage'] === null) {
            return __(':planned planeados', ['planned' => NumberFormat::quantity($row['planned'])]);
        }

        $label = $withSpillage
            ? ':expected esperados con el lote al :scale (derrame incluido), :planned planeados'
            : ':expected esperados con el lote al :scale, :planned planeados';

        return __($label, [
            'expected' => NumberFormat::quantity($row['expected']),
            'scale' => NumberFormat::percent($this->calculator->round($row['batch_scale_percentage'], 1)),
            'planned' => NumberFormat::quantity($row['planned']),
        ]);
    }

    /**
     * El exceso con un decimal: con dos se lee mal, y sin decimales un 10,3 % parecería estar en el límite.
     *
     * @param  ConsumptionRow|ProductConsumptionRow  $row
     */
    public function excessLabel(array $row): string
    {
        return NumberFormat::percent($this->calculator->round($row['excess_percentage'], 1));
    }

    /**
     * El código de la MP o el nombre del producto.
     *
     * @param  ConsumptionRow|ProductConsumptionRow  $row
     */
    public function label(array $row): string
    {
        return isset($row['product_id'])
            ? ($row['name'] ?? "PT #{$row['product_id']}")
            : ($row['code'] ?? "MP #{$row['raw_material_id']}");
    }

    /** @param  ConsumptionRow|ProductConsumptionRow  $row */
    private function reasonRequiredMessage(array $row): string
    {
        // Pide motivo contra el factor con el derrame y sin los ajustes de línea: el mensaje dice esas cifras.
        $row = [
            ...$row,
            'consumed' => $row['reason_consumed'],
            'expected' => $row['reason_expected'],
            'batch_scale_percentage' => $row['reason_batch_scale_percentage'],
            'excess_percentage' => $row['reason_excess_percentage'],
        ];
        $message = $row['batch_scale_percentage'] === null
            ? ':summary. Se pasó más del :tolerance de lo planeado: escribe el motivo.'
            : ':summary. Se pasó más del :tolerance de lo esperado para el lote: escribe el motivo.';

        return __($message, [
            'summary' => $this->summary($row, $row['spillage_in_scale']),
            'tolerance' => NumberFormat::percent($row['tolerance_percentage']),
        ]);
    }
}
