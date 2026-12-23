<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Services\DecimalCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Inventario valorizado de MP: cuánto había de cada una al final de un día y cuánto valía, al costo real de cada lote.
 * Sale de los movimientos y no de lo que queda hoy en los lotes, para poder mirar un día pasado: es el saldo final del
 * Kardex (`RawMaterialKardexService`) de cada MP, y como él, solo cuenta los movimientos con lote.
 *
 * Todo son costos: quien llama ya exigió `costs.view`.
 */
class RawMaterialValuationService
{
    private const PER_PAGE = 15;

    public function __construct(
        private readonly DecimalCalculator $calculator,
    ) {}

    /**
     * Una página, de la MP que más vale a la que menos, con el total de todas las filtradas.
     *
     * @param  Builder<RawMaterial>  $rawMaterials  Las MP ya filtradas.
     * @return array{date: string, total: string, count: int, rows: LengthAwarePaginator<int, array<string, mixed>>}
     */
    public function page(Builder $rawMaterials, string $date): array
    {
        $query = $this->stockAt($rawMaterials, $date);
        $totals = $this->totals($query);

        /** @var LengthAwarePaginator<int, RawMaterial> $page */
        $page = $this->rows($query)
            ->paginate(self::PER_PAGE, total: $totals['count'])
            ->withQueryString();

        return [
            'date' => $date,
            ...$totals,
            'rows' => $page->through(fn (RawMaterial $rawMaterial): array => $this->row($rawMaterial, $totals['total'])),
        ];
    }

    /**
     * Todas las MP, sin páginas: la descarga a Excel. Mismo cálculo y mismo orden que `page()`.
     *
     * @param  Builder<RawMaterial>  $rawMaterials  Las MP ya filtradas.
     * @return array{date: string, total: string, count: int, rows: list<array<string, mixed>>}
     */
    public function complete(Builder $rawMaterials, string $date): array
    {
        $query = $this->stockAt($rawMaterials, $date);
        $totals = $this->totals($query);

        return [
            'date' => $date,
            ...$totals,
            'rows' => array_values($this->rows($query)
                ->get()
                ->toBase()
                ->map(fn (RawMaterial $rawMaterial): array => $this->row($rawMaterial, $totals['total']))
                ->all()),
        ];
    }

    /**
     * Las MP que tenían existencia al final de `$date` (`Y-m-d`), también las que hoy están inactivas.
     *
     * @param  Builder<RawMaterial>  $rawMaterials
     * @return Builder<RawMaterial>
     */
    private function stockAt(Builder $rawMaterials, string $date): Builder
    {
        $entry = InventoryMovementType::Entry->value;
        $balances = InventoryMovement::query()
            ->select('raw_material_id')
            ->selectRaw('SUM(CASE WHEN type = ? THEN quantity ELSE -quantity END) as stock_quantity', [$entry])
            ->selectRaw('SUM(CASE WHEN type = ? THEN quantity * cost_price ELSE -quantity * cost_price END) as stock_value', [$entry])
            ->whereNotNull('batch_id')
            ->whereDate('movement_date', '<=', $date)
            ->groupBy('raw_material_id');

        return $rawMaterials
            ->joinSub($balances, 'balances', 'balances.raw_material_id', '=', 'raw_materials.id')
            // `ROUND`: SQLite suma con float y un saldo agotado puede quedar en 0,00000001.
            ->whereRaw('ROUND(balances.stock_quantity, 4) <> 0');
    }

    /**
     * @param  Builder<RawMaterial>  $query
     * @return Builder<RawMaterial>
     */
    private function rows(Builder $query): Builder
    {
        return $query->clone()
            ->select(['raw_materials.*', 'balances.stock_quantity', 'balances.stock_value'])
            ->with(['category:id,name,family_id', 'category.family:id,name', 'unitOfMeasure:id,symbol'])
            ->orderByDesc('balances.stock_value')
            ->orderByDesc('raw_materials.id');
    }

    /**
     * @param  Builder<RawMaterial>  $query
     * @return array{total: string, count: int}
     */
    private function totals(Builder $query): array
    {
        $totals = $query->clone()->toBase()
            ->selectRaw('SUM(balances.stock_value) as total, COUNT(*) as raw_materials_count')
            ->first();

        return [
            'total' => $this->decimal($totals->total ?? null),
            'count' => (int) ($totals->raw_materials_count ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(RawMaterial $rawMaterial, string $total): array
    {
        $quantity = $this->decimal($rawMaterial->getAttribute('stock_quantity'));
        $value = $this->decimal($rawMaterial->getAttribute('stock_value'));

        return [
            'id' => $rawMaterial->id,
            'code' => $rawMaterial->code,
            'family' => $rawMaterial->category?->family?->name,
            'category' => $rawMaterial->category?->name,
            'unit_symbol' => $rawMaterial->unitOfMeasure?->symbol,
            'quantity' => $quantity,
            // Lo que cuesta en promedio cada unidad de los lotes que quedaban.
            'unit_cost' => $this->calculator->div($value, $quantity),
            'value' => $value,
            // En %, sobre el total de las MP filtradas. Sin valor total no hay parte que calcular.
            'share' => $this->calculator->isZero($total)
                ? null
                : $this->calculator->div($this->calculator->mul($value, 100), $total),
        ];
    }

    /** `normalize`: SQLite devuelve las sumas como float, a veces en notación científica. */
    private function decimal(string|int|float|null $value): string
    {
        return $this->calculator->round($this->calculator->normalize($value ?? '0'));
    }
}
