<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Services\DecimalCalculator;
use App\Services\Import\BaseDataImporter;
use App\Services\TimezoneService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * El movimiento de MP de un mes, para que contabilidad registre las salidas sin deducirlas de los saldos: una fila por MP
 * que se movió (inicial + compras + ajustes − salidas = final) y, aparte, cada compra. Las que no se movieron no salen.
 *
 * Como el Kardex (`RawMaterialKardexService`), solo cuenta los movimientos con lote: una MP que no controla inventario no
 * tiene saldo que cuadrar. Las salidas van sin valor: contabilidad las valora a costo promedio y aquí cada lote al suyo.
 *
 * La carga inicial (`BaseDataImporter`) no es una compra: es lo que ya había. Aunque el lote tenga fecha de este mes, cuenta
 * en el saldo inicial.
 */
class RawMaterialMonthlyMovementService
{
    /** Cuántos meses se ofrecen para descargar, contando el actual. */
    private const MONTHS = 12;

    public function __construct(
        private readonly DecimalCalculator $calculator,
        private readonly TimezoneService $timezone,
    ) {}

    /**
     * Los meses que ofrece la pantalla, del actual hacia atrás.
     *
     * @return list<array{value: string, label: string}>
     */
    public function recentMonths(): array
    {
        $current = CarbonImmutable::parse($this->timezone->todayInPlant())->startOfMonth();

        return array_map(fn (int $back): array => [
            'value' => $current->subMonths($back)->format('Y-m'),
            'label' => $this->label($current->subMonths($back)),
        ], range(0, self::MONTHS - 1));
    }

    /**
     * @param  string  $month  `Y-m`. El mes en curso llega hasta hoy.
     * @param  bool  $withCosts  Sin `costs.view`, las compras no llevan las claves de precio y valor.
     * @return array{label: string, from: string, to: string, is_open: bool, rows: list<array<string, string|null>>, purchases: list<array<string, string|null>>}
     */
    public function forMonth(string $month, bool $withCosts): array
    {
        $start = CarbonImmutable::parse("{$month}-01");
        $today = $this->timezone->todayInPlant();
        $from = $start->toDateString();
        $to = min($start->endOfMonth()->toDateString(), $today);
        $purchases = $this->purchases($from, $to);

        return [
            'label' => $this->label($start),
            'from' => $from,
            'to' => $to,
            // El último día también cuenta como abierto: todavía se puede registrar algo hoy.
            'is_open' => $start->endOfMonth()->toDateString() >= $today,
            'rows' => $this->rows($from, $to, $purchases),
            'purchases' => array_values($purchases
                ->map(fn (InventoryMovement $movement): array => $this->purchaseRow($movement, $withCosts))
                ->all()),
        ];
    }

    /**
     * Las entradas del mes que crearon su lote, sin la carga inicial. Una entrada a un lote que ya existía es un ajuste.
     *
     * @return Collection<int, InventoryMovement>
     */
    private function purchases(string $from, string $to): Collection
    {
        return InventoryMovement::query()
            ->withBatchFirstMovement()
            ->with(['rawMaterial:id,code,unit_of_measure_id', 'rawMaterial.unitOfMeasure:id,symbol', 'batch:id,lot_number,supplier_id', 'batch.supplier:id,name'])
            ->where('type', InventoryMovementType::Entry)
            ->whereNotNull('batch_id')
            ->whereRaw("COALESCE(notes, '') <> ?", [BaseDataImporter::BATCH_NOTE])
            ->whereDate('movement_date', '>=', $from)
            ->whereDate('movement_date', '<=', $to)
            ->orderBy('movement_date')
            ->orderBy('id')
            ->get()
            ->toBase()
            ->filter(fn (InventoryMovement $movement): bool => $movement->createdItsBatch());
    }

    /**
     * Una fila por MP que se movió en el mes, en orden natural de código (S-2 antes de S-10).
     *
     * @param  Collection<int, InventoryMovement>  $purchases
     * @return list<array<string, string|null>>
     */
    private function rows(string $from, string $to, Collection $purchases): array
    {
        $entry = InventoryMovementType::Entry->value;
        $load = BaseDataImporter::BATCH_NOTE;
        $isLoad = "(type = ? AND COALESCE(notes, '') = ?)";
        $totals = InventoryMovement::query()
            ->toBase()
            ->select('raw_material_id')
            ->selectRaw(
                "SUM(CASE WHEN movement_date >= ? AND NOT {$isLoad} THEN 0 WHEN type = ? THEN quantity ELSE -quantity END) as opening",
                [$from, $entry, $load, $entry],
            )
            ->selectRaw(
                "SUM(CASE WHEN movement_date >= ? AND type = ? AND NOT {$isLoad} THEN quantity ELSE 0 END) as entries",
                [$from, $entry, $entry, $load],
            )
            ->selectRaw('SUM(CASE WHEN movement_date >= ? AND type <> ? THEN quantity ELSE 0 END) as exits', [$from, $entry])
            ->whereNotNull('batch_id')
            ->whereDate('movement_date', '<=', $to)
            ->groupBy('raw_material_id')
            ->havingRaw("SUM(CASE WHEN movement_date >= ? AND NOT {$isLoad} THEN 1 ELSE 0 END) > 0", [$from, $entry, $load])
            ->get()
            ->keyBy('raw_material_id');
        $purchased = $purchases->groupBy('raw_material_id');

        return array_values(RawMaterial::query()
            ->with(['category:id,family_id', 'category.family:id,name', 'unitOfMeasure:id,symbol'])
            ->whereKey($totals->keys())
            ->get()
            ->sortBy('code', SORT_NATURAL | SORT_FLAG_CASE)
            ->toBase()
            ->map(function (RawMaterial $rawMaterial) use ($totals, $purchased): array {
                $total = $totals[$rawMaterial->id];
                $opening = $this->decimal($total->opening);
                $entries = $this->decimal($total->entries);
                $exits = $this->decimal($total->exits);
                $bought = $this->calculator->sum($purchased->get($rawMaterial->id, collect())->pluck('quantity')->all());

                return [
                    'code' => $rawMaterial->code,
                    'family' => $rawMaterial->category?->family?->name,
                    'unit_symbol' => $rawMaterial->unitOfMeasure?->symbol,
                    'opening' => $opening,
                    'purchases' => $bought,
                    'adjustments' => $this->calculator->sub($entries, $bought),
                    'exits' => $exits,
                    'closing' => $this->calculator->sub($this->calculator->add($opening, $entries), $exits),
                ];
            })
            ->all());
    }

    /**
     * @return array<string, string|null>
     */
    private function purchaseRow(InventoryMovement $movement, bool $withCosts): array
    {
        return [
            'date' => $movement->movement_date->toDateString(),
            'code' => $movement->rawMaterial->code,
            'supplier' => $movement->batch?->supplier?->name,
            'lot_number' => $movement->batch?->lot_number,
            'unit_symbol' => $movement->rawMaterial->unitOfMeasure?->symbol,
            'quantity' => $movement->quantity,
            ...($withCosts ? [
                'unit_cost' => $movement->cost_price,
                'value' => $this->calculator->mul($movement->quantity, $movement->cost_price),
            ] : []),
        ];
    }

    /** «Noviembre 2026». */
    private function label(CarbonImmutable $month): string
    {
        return Str::ucfirst($month->translatedFormat('F Y'));
    }

    /** `normalize`: SQLite devuelve las sumas como float, a veces en notación científica. */
    private function decimal(string|int|float|null $value): string
    {
        return $this->calculator->round($this->calculator->normalize($value ?? '0'));
    }
}
