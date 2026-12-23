<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Services\DecimalCalculator;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * El Kardex de una MP: sus movimientos del más viejo al más nuevo con el saldo después de cada uno, en la unidad de la
 * MP. El costo y el valor solo salen si quien llama tiene `costs.view` (`$withCosts`): sin él, las claves no existen.
 *
 * Solo cuentan los movimientos con lote. Una MP que no controla inventario registra consumos sin lote, que nunca
 * entraron a un saldo: si después se le activa el control, contarlos la haría arrancar en negativo.
 */
class RawMaterialKardexService
{
    public const PER_PAGE = 50;

    /**
     * Cantidad (4 decimales) por costo (4 decimales) da 8. El valor se acumula sin redondear y se redondea al mostrarlo;
     * con la escala por defecto, el saldo de la página 2 no seguiría exactamente al de la 1.
     */
    private const VALUE_SCALE = 8;

    public function __construct(
        private readonly DecimalCalculator $calculator,
    ) {}

    /**
     * Una página del Kardex con el resumen de todo el rango (`Y-m-d`, los dos días incluidos).
     *
     * @return array{from: string, to: string, summary: array<string, array<string, string>>, movements: LengthAwarePaginator<int, array<string, mixed>>}
     */
    public function page(RawMaterial $rawMaterial, string $from, string $to, bool $withCosts): array
    {
        $opening = $this->openingBalance($rawMaterial, $from);

        /** @var LengthAwarePaginator<int, InventoryMovement> $page */
        $page = $this->rows($rawMaterial, $from, $to)
            ->paginate(self::PER_PAGE, ['*'], 'kardex_page')
            ->withQueryString();

        // Cada página arranca con el saldo de todo lo anterior a su primera fila.
        $first = $page->getCollection()->first();
        $balance = $first === null || $page->currentPage() === 1
            ? $opening
            : $this->balance($this->movements($rawMaterial)->where(fn (Builder $query) => $query
                ->whereDate('movement_date', '<', $first->movement_date->toDateString())
                ->orWhere(fn (Builder $query) => $query
                    ->whereDate('movement_date', $first->movement_date->toDateString())
                    ->where('id', '<', $first->id))));

        return [
            'from' => $from,
            'to' => $to,
            'summary' => $this->summary($rawMaterial, $from, $to, $opening, $withCosts),
            'movements' => $page->through($this->runningRow($balance, $withCosts)),
        ];
    }

    /**
     * El Kardex de todo el rango, sin páginas: la descarga a Excel. Mismo cálculo y mismas filas que `page()`.
     *
     * @return array{from: string, to: string, summary: array<string, array<string, string>>, movements: list<array<string, mixed>>}
     */
    public function complete(RawMaterial $rawMaterial, string $from, string $to, bool $withCosts): array
    {
        $opening = $this->openingBalance($rawMaterial, $from);

        return [
            'from' => $from,
            'to' => $to,
            'summary' => $this->summary($rawMaterial, $from, $to, $opening, $withCosts),
            'movements' => array_values($this->rows($rawMaterial, $from, $to)
                ->get()
                ->toBase()
                ->map($this->runningRow($opening, $withCosts))
                ->all()),
        ];
    }

    /**
     * @return array{quantity: string, value: string}
     */
    private function openingBalance(RawMaterial $rawMaterial, string $from): array
    {
        return $this->balance($this->movements($rawMaterial)->whereDate('movement_date', '<', $from));
    }

    /**
     * Convierte cada movimiento en su fila acumulando el saldo desde `$balance`: hay que recorrerlos en orden de Kardex.
     *
     * @param  array{quantity: string, value: string}  $balance
     * @return Closure(InventoryMovement): array<string, mixed>
     */
    private function runningRow(array $balance, bool $withCosts): Closure
    {
        return function (InventoryMovement $movement) use (&$balance, $withCosts): array {
            $balance = $this->applyMovement($balance, $movement);

            return $this->row($movement, $balance, $withCosts);
        };
    }

    /**
     * @return Builder<InventoryMovement>
     */
    private function movements(RawMaterial $rawMaterial): Builder
    {
        return InventoryMovement::query()
            ->where('raw_material_id', $rawMaterial->id)
            ->whereNotNull('batch_id');
    }

    /**
     * Los movimientos del rango en orden de Kardex, con lo que muestra cada fila.
     *
     * @return Builder<InventoryMovement>
     */
    private function rows(RawMaterial $rawMaterial, string $from, string $to): Builder
    {
        return $this->inRange($this->movements($rawMaterial), $from, $to)
            ->select('inventory_movements.*')
            // El primer movimiento del lote es la entrada que lo creó (como en `InventoryService::rejectRepeatedEntry()`).
            ->addSelect(['batch_first_movement_id' => InventoryMovement::query()
                ->from('inventory_movements', 'batch_movements')
                ->selectRaw('MIN(batch_movements.id)')
                ->whereColumn('batch_movements.batch_id', 'inventory_movements.batch_id')])
            ->with([
                'warehouse:id,name',
                'batch:id,lot_number,supplier_id',
                'batch.supplier:id,name',
                'productionOrder:id,order_number',
            ])
            ->orderBy('movement_date')
            ->orderBy('id');
    }

    /**
     * @param  Builder<InventoryMovement>  $query
     * @return Builder<InventoryMovement>
     */
    private function inRange(Builder $query, string $from, string $to): Builder
    {
        return $query->whereDate('movement_date', '>=', $from)->whereDate('movement_date', '<=', $to);
    }

    /**
     * Entradas menos salidas de una consulta.
     *
     * @param  Builder<InventoryMovement>  $query
     * @return array{quantity: string, value: string}
     */
    private function balance(Builder $query): array
    {
        $totals = $this->totals($query);

        return [
            'quantity' => $this->calculator->sub($totals['entries']['quantity'], $totals['exits']['quantity']),
            'value' => $this->calculator->sub($totals['entries']['value'], $totals['exits']['value'], self::VALUE_SCALE),
        ];
    }

    /**
     * Lo que entró y lo que salió, sumado en la base.
     *
     * @param  Builder<InventoryMovement>  $query
     * @return array{entries: array{quantity: string, value: string}, exits: array{quantity: string, value: string}}
     */
    private function totals(Builder $query): array
    {
        $byType = $query->toBase()
            ->select('type')
            ->selectRaw('SUM(quantity) as total_quantity, SUM(quantity * cost_price) as total_value')
            ->groupBy('type')
            ->get()
            ->keyBy('type');

        // `normalize` y `round`: SQLite devuelve las sumas como float, a veces en notación científica.
        $total = fn (InventoryMovementType $type): array => [
            'quantity' => $this->calculator->round($this->calculator->normalize($byType->get($type->value)->total_quantity ?? '0')),
            'value' => $this->calculator->round(
                $this->calculator->normalize($byType->get($type->value)->total_value ?? '0'),
                self::VALUE_SCALE,
            ),
        ];

        return [
            'entries' => $total(InventoryMovementType::Entry),
            'exits' => $total(InventoryMovementType::Exit),
        ];
    }

    /**
     * El resumen de todo el rango, nunca de la página: saldo final = inicial + entradas − salidas.
     *
     * @param  array{quantity: string, value: string}  $opening
     * @return array<string, array<string, string>>
     */
    private function summary(RawMaterial $rawMaterial, string $from, string $to, array $opening, bool $withCosts): array
    {
        ['entries' => $entries, 'exits' => $exits] = $this->totals($this->inRange($this->movements($rawMaterial), $from, $to));

        $closing = [
            'quantity' => $this->calculator->sub(
                $this->calculator->add($opening['quantity'], $entries['quantity']),
                $exits['quantity'],
            ),
            'value' => $this->calculator->sub(
                $this->calculator->add($opening['value'], $entries['value'], self::VALUE_SCALE),
                $exits['value'],
                self::VALUE_SCALE,
            ),
        ];

        return array_map(fn (array $amount): array => [
            'quantity' => $amount['quantity'],
            ...($withCosts ? ['value' => $this->calculator->round($amount['value'])] : []),
        ], ['opening' => $opening, 'entries' => $entries, 'exits' => $exits, 'closing' => $closing]);
    }

    /**
     * El saldo después de un movimiento.
     *
     * @param  array{quantity: string, value: string}  $balance
     * @return array{quantity: string, value: string}
     */
    private function applyMovement(array $balance, InventoryMovement $movement): array
    {
        $value = $this->value($movement);

        return $movement->type === InventoryMovementType::Entry
            ? [
                'quantity' => $this->calculator->add($balance['quantity'], $movement->quantity),
                'value' => $this->calculator->add($balance['value'], $value, self::VALUE_SCALE),
            ]
            : [
                'quantity' => $this->calculator->sub($balance['quantity'], $movement->quantity),
                'value' => $this->calculator->sub($balance['value'], $value, self::VALUE_SCALE),
            ];
    }

    private function value(InventoryMovement $movement): string
    {
        return $this->calculator->mul($movement->quantity, $movement->cost_price, self::VALUE_SCALE);
    }

    /**
     * @param  array{quantity: string, value: string}  $balance  El saldo después del movimiento.
     * @return array<string, mixed>
     */
    private function row(InventoryMovement $movement, array $balance, bool $withCosts): array
    {
        return [
            'id' => $movement->id,
            'date' => $movement->movement_date->toDateString(),
            'type' => $movement->type->value,
            ...$this->origin($movement),
            'production_order_id' => $movement->production_order_id,
            'shrink_wrap_id' => $movement->shrink_wrap_id,
            'warehouse' => $movement->warehouse->name,
            'lot_number' => $movement->batch?->lot_number,
            'quantity' => $movement->quantity,
            'balance' => $balance['quantity'],
            ...($withCosts ? [
                'unit_cost' => $movement->cost_price,
                'value' => $this->calculator->round($this->value($movement)),
                'balance_value' => $this->calculator->round($balance['value']),
            ] : []),
        ];
    }

    /**
     * Qué fue el movimiento, el documento que lo respalda y su proveedor o motivo. La nota de un consumo la escribe el
     * sistema y repite el documento: no se muestra. Las entradas no se llaman «Compra»: casi todas son la carga inicial.
     *
     * @return array{kind_label: string, document: string, detail: string|null}
     */
    private function origin(InventoryMovement $movement): array
    {
        if ($movement->production_order_id !== null) {
            return [
                'kind_label' => __('Consumo'),
                'document' => (string) $movement->productionOrder?->order_number,
                'detail' => null,
            ];
        }

        if ($movement->shrink_wrap_id !== null) {
            return [
                'kind_label' => __('Consumo'),
                'document' => __('Termoencogido #:id', ['id' => $movement->shrink_wrap_id]),
                'detail' => null,
            ];
        }

        $createdBatch = $movement->type === InventoryMovementType::Entry
            && (int) $movement->getAttribute('batch_first_movement_id') === $movement->id;

        return [
            'kind_label' => $createdBatch ? __('Entrada de lote') : __('Ajuste'),
            'document' => __('Movimiento #:id', ['id' => $movement->id]),
            'detail' => ($createdBatch
                ? implode(' · ', array_filter([$movement->batch?->supplier?->name, $movement->notes], filled(...)))
                : $movement->notes) ?: null,
        ];
    }
}
