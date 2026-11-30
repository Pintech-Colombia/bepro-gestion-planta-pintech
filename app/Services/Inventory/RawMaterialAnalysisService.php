<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Services\DecimalCalculator;
use App\Services\TimezoneService;
use App\Support\PeriodSeries;
use Carbon\CarbonImmutable;

/**
 * La sección «Análisis» de la ficha de una MP: el precio de sus lotes (solo con `costs.view`, lo decide quien llama) y
 * su consumo contra las entradas. Todo en la unidad de la MP y con bcmath.
 *
 * Consumo: salidas de una OP o de un termoencogido. Las salidas sin ninguno de los dos son ajustes manuales (una
 * corrección no es lo que gasta la planta) y no cuentan.
 */
class RawMaterialAnalysisService
{
    /** Meses que miran el gráfico de precios y el de consumo. */
    private const MONTHS = 12;

    /** Meses completos del consumo promedio mensual: el ritmo de ahora, no el del año. */
    private const AVERAGE_MONTHS = 3;

    /** Días del consumo diario con que se calcula la cobertura. */
    private const COVERAGE_DAYS = 90;

    /** Con menos historial que esto, la cobertura no dice nada confiable. */
    private const MIN_HISTORY_DAYS = 14;

    public function __construct(
        private readonly DecimalCalculator $calculator,
        private readonly TimezoneService $timezone,
        private readonly PeriodSeries $periodSeries,
    ) {}

    /**
     * El precio unitario de cada lote que entró en los últimos 12 meses, en orden de entrada, con el último precio
     * contra el lote anterior, el promedio ponderado por cantidad y el más barato y el más caro (con su proveedor).
     *
     * @return array<string, mixed>
     */
    public function prices(RawMaterial $rawMaterial): array
    {
        $today = $this->today();
        $lots = $rawMaterial->inventoryBatches()
            ->whereDate('entry_date', '>=', PeriodSeries::start($today, PeriodSeries::MONTH, self::MONTHS)->toDateString())
            ->whereDate('entry_date', '<=', $today->toDateString())
            ->with('supplier:id,name')
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get(['id', 'raw_material_id', 'lot_number', 'supplier_id', 'initial_quantity', 'unit_price', 'entry_date']);

        $points = $lots->map(fn (InventoryBatch $lot): array => [
            'id' => $lot->id,
            'lot_number' => $lot->lot_number,
            'supplier' => $lot->supplier?->name,
            'entry_date' => $lot->entry_date->toDateString(),
            'quantity' => (string) $lot->initial_quantity,
            'unit_price' => (string) $lot->unit_price,
        ])->values();

        $last = $points->last();
        $previous = $points->count() > 1 ? $points[$points->count() - 2] : null;
        // Comparados con bcmath, no como float (CLAUDE.md, invariante 1).
        $byPrice = $points->sort(fn (array $a, array $b): int => $this->calculator->cmp($a['unit_price'], $b['unit_price']))->values();
        $totalQuantity = $this->calculator->sum($points->pluck('quantity')->all());

        return [
            'lots' => $points->all(),
            'last' => $last === null ? null : [
                'unit_price' => $last['unit_price'],
                // Cambio contra el lote anterior, en % de su precio.
                'change' => $previous === null || $this->calculator->isZero($previous['unit_price'])
                    ? null
                    : $this->calculator->round($this->calculator->mul($this->calculator->div(
                        $this->calculator->sub($last['unit_price'], $previous['unit_price']),
                        $previous['unit_price'],
                        6,
                    ), '100'), 1),
            ],
            // Lo que costó en promedio cada unidad que entró, pesando cada lote por su cantidad.
            'weighted_average' => $this->calculator->isZero($totalQuantity)
                ? null
                : $this->calculator->div($this->calculator->sum(
                    $points->map(fn (array $point): string => $this->calculator->mul($point['quantity'], $point['unit_price']))->all(),
                ), $totalQuantity),
            'cheapest' => $byPrice->first() === null ? null : $this->priceExtreme($byPrice->first()),
            'priciest' => $byPrice->last() === null ? null : $this->priceExtreme($byPrice->last()),
        ];
    }

    /**
     * El consumo contra las entradas por semana y por mes, el consumo promedio mensual, los días de cobertura y el
     * último consumo.
     *
     * @param  string  $availableQuantity  La existencia de hoy (suma de los lotes con saldo), en la unidad de la MP.
     * @return array<string, mixed>
     */
    public function consumption(RawMaterial $rawMaterial, string $availableQuantity): array
    {
        $today = $this->today();
        $from = PeriodSeries::start($today, PeriodSeries::MONTH, self::MONTHS)->toDateString();

        $consumption = InventoryMovement::query()
            ->where('raw_material_id', $rawMaterial->id)
            ->where('type', InventoryMovementType::Exit)
            ->where(fn ($query) => $query->whereNotNull('production_order_id')->orWhereNotNull('shrink_wrap_id'))
            ->whereDate('movement_date', '>=', $from)
            ->whereDate('movement_date', '<=', $today->toDateString())
            ->get(['id', 'quantity', 'movement_date']);

        // Entradas: los lotes recibidos (su cantidad inicial en su fecha de entrada). Una entrada sobre un lote que ya
        // existe es una corrección, no una compra, y no cuenta; son los mismos lotes de la pestaña de precios.
        $receivedLots = $rawMaterial->inventoryBatches()
            ->whereDate('entry_date', '>=', $from)
            ->whereDate('entry_date', '<=', $today->toDateString())
            ->get(['id', 'initial_quantity', 'entry_date']);

        $rows = [
            ...$consumption->map(fn (InventoryMovement $movement): array => [
                'date' => $movement->movement_date->toDateString(),
                'key' => 'consumed',
                'value' => (string) $movement->quantity,
            ])->all(),
            ...$receivedLots->map(fn (InventoryBatch $lot): array => [
                'date' => $lot->entry_date->toDateString(),
                'key' => 'received',
                'value' => (string) $lot->initial_quantity,
            ])->all(),
        ];

        $consumedBetween = fn (CarbonImmutable $start, CarbonImmutable $end): string => $this->calculator->sum(
            $consumption
                ->filter(fn (InventoryMovement $movement): bool => $movement->movement_date->betweenIncluded($start, $end))
                ->map(fn (InventoryMovement $movement): string => (string) $movement->quantity)
                ->all(),
        );

        // Desde cuándo hay datos de esta MP: con una MP nueva, dividir entre 90 días o 3 meses inflaría la cobertura y
        // bajaría el promedio.
        $historyStart = $this->historyStart($rawMaterial);

        $lastConsumption = InventoryMovement::query()
            ->where('raw_material_id', $rawMaterial->id)
            ->where('type', InventoryMovementType::Exit)
            ->where(fn ($query) => $query->whereNotNull('production_order_id')->orWhereNotNull('shrink_wrap_id'))
            ->with('productionOrder:id,order_number')
            ->orderByDesc('movement_date')
            ->orderByDesc('id')
            ->first(['id', 'movement_date', 'quantity', 'production_order_id', 'shrink_wrap_id']);

        return [
            'weeks' => $this->periodSeries->build($today, PeriodSeries::WEEK, 12, ['consumed', 'received'], $rows, 2),
            'months' => $this->periodSeries->build($today, PeriodSeries::MONTH, self::MONTHS, ['consumed', 'received'], $rows, 2),
            'monthly_average' => $this->monthlyAverage($today, $historyStart, $consumedBetween),
            'coverage_days' => $this->coverageDays($rawMaterial, $today, $historyStart, $availableQuantity, $consumedBetween),
            'last' => $lastConsumption === null ? null : [
                'date' => $lastConsumption->movement_date->toDateString(),
                'quantity' => (string) $lastConsumption->quantity,
                'production_order' => $lastConsumption->productionOrder ? [
                    'id' => $lastConsumption->productionOrder->id,
                    'order_number' => $lastConsumption->productionOrder->order_number,
                ] : null,
                'is_shrink_wrap' => $lastConsumption->shrink_wrap_id !== null,
            ],
        ];
    }

    /**
     * El día del primer lote o movimiento de la MP; null si no tiene ninguno.
     */
    private function historyStart(RawMaterial $rawMaterial): ?CarbonImmutable
    {
        $dates = array_filter([
            $rawMaterial->inventoryBatches()->min('entry_date'),
            InventoryMovement::query()->where('raw_material_id', $rawMaterial->id)->min('movement_date'),
        ]);

        return $dates === [] ? null : CarbonImmutable::parse(min($dates))->startOfDay();
    }

    /**
     * Consumo promedio de los meses completos anteriores al actual (hasta 3), contando solo los que hay desde el inicio
     * del historial. Sin ningún mes completo, null.
     *
     * @param  \Closure(CarbonImmutable, CarbonImmutable): string  $consumedBetween
     */
    private function monthlyAverage(CarbonImmutable $today, ?CarbonImmutable $historyStart, \Closure $consumedBetween): ?string
    {
        if ($historyStart === null) {
            return null;
        }

        $months = 0;

        for ($i = 1; $i <= self::AVERAGE_MONTHS; $i++) {
            if ($historyStart->lessThanOrEqualTo($today->startOfMonth()->subMonths($i))) {
                $months = $i;
            }
        }

        if ($months === 0) {
            return null;
        }

        $total = $consumedBetween($today->startOfMonth()->subMonths($months), $today->startOfMonth()->subDay());

        return $this->calculator->round($this->calculator->div($total, (string) $months), 2);
    }

    /**
     * Para cuántos días alcanza la existencia al ritmo de los últimos 90 días (o de los que haya, si el historial es más
     * corto). Null sin control de inventario (no hay existencia que medir), con menos de 14 días de historial o sin
     * consumo en la ventana.
     *
     * @param  \Closure(CarbonImmutable, CarbonImmutable): string  $consumedBetween
     */
    private function coverageDays(
        RawMaterial $rawMaterial,
        CarbonImmutable $today,
        ?CarbonImmutable $historyStart,
        string $available,
        \Closure $consumedBetween,
    ): ?int {
        if (! $rawMaterial->tracks_inventory || $historyStart === null) {
            return null;
        }

        $days = min(self::COVERAGE_DAYS, (int) $historyStart->diffInDays($today) + 1);

        if ($days < self::MIN_HISTORY_DAYS) {
            return null;
        }

        $consumed = $consumedBetween($today->subDays($days - 1), $today);

        if ($this->calculator->isZero($consumed)) {
            return null;
        }

        $daily = $this->calculator->div($consumed, (string) $days, 6);

        return (int) $this->calculator->round($this->calculator->div($available, $daily, 6), 0);
    }

    /**
     * @param  array<string, mixed>  $point
     * @return array{unit_price: string, supplier: string|null, entry_date: string}
     */
    private function priceExtreme(array $point): array
    {
        return [
            'unit_price' => $point['unit_price'],
            'supplier' => $point['supplier'],
            'entry_date' => $point['entry_date'],
        ];
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->timezone->todayInPlant());
    }
}
