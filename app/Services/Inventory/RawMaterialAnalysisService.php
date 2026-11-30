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
        $movements = InventoryMovement::query()
            ->where('raw_material_id', $rawMaterial->id)
            ->whereDate('movement_date', '>=', PeriodSeries::start($today, PeriodSeries::MONTH, self::MONTHS)->toDateString())
            ->whereDate('movement_date', '<=', $today->toDateString())
            ->where(fn ($query) => $query
                ->where('type', InventoryMovementType::Entry)
                ->orWhereNotNull('production_order_id')
                ->orWhereNotNull('shrink_wrap_id'))
            ->get(['id', 'type', 'quantity', 'movement_date', 'production_order_id', 'shrink_wrap_id']);

        $rows = $movements->map(fn (InventoryMovement $movement): array => [
            'date' => $movement->movement_date->toDateString(),
            'key' => $movement->type === InventoryMovementType::Entry ? 'received' : 'consumed',
            'value' => (string) $movement->quantity,
        ])->all();

        $consumedBetween = fn (CarbonImmutable $from, CarbonImmutable $to): string => $this->calculator->sum(
            $movements
                ->filter(fn (InventoryMovement $movement): bool => $movement->type === InventoryMovementType::Exit
                    && $movement->movement_date->betweenIncluded($from, $to))
                ->map(fn (InventoryMovement $movement): string => (string) $movement->quantity)
                ->all(),
        );

        // Los 3 meses completos anteriores al actual (el mes en curso todavía no termina).
        $averageFrom = $today->startOfMonth()->subMonths(self::AVERAGE_MONTHS);
        $monthlyAverage = $this->calculator->div(
            $consumedBetween($averageFrom, $today->startOfMonth()->subDay()),
            (string) self::AVERAGE_MONTHS,
        );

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
            'monthly_average' => $this->calculator->round($monthlyAverage, 2),
            'coverage_days' => $this->coverageDays(
                $rawMaterial,
                $availableQuantity,
                $consumedBetween($today->subDays(self::COVERAGE_DAYS - 1), $today),
            ),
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
     * Para cuántos días alcanza la existencia al ritmo de los últimos 90 días. Sin control de inventario no hay
     * existencia que medir, y sin consumo no hay ritmo: en los dos casos, null.
     */
    private function coverageDays(RawMaterial $rawMaterial, string $available, string $consumedInWindow): ?int
    {
        if (! $rawMaterial->tracks_inventory || $this->calculator->isZero($consumedInWindow)) {
            return null;
        }

        $daily = $this->calculator->div($consumedInWindow, (string) self::COVERAGE_DAYS, 6);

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
