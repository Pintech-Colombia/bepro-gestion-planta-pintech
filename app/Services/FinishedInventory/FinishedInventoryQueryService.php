<?php

declare(strict_types=1);

namespace App\Services\FinishedInventory;

use App\Enums\Permission;
use App\Models\FinishedInventory;
use App\Models\FinishedProductBatch;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class FinishedInventoryQueryService
{
    /**
     * Las existencias de todas las bodegas activas: cuánto hay y dónde no depende de las bodegas asignadas, que solo limitan
     * los movimientos (docs/MATRIZ_RBAC.md §4).
     *
     * @param  Builder<FinishedInventory>|null  $finishedInventory  Las existencias ya filtradas; sin ella, todas.
     * @return Builder<FinishedInventory>
     */
    private function stockQuery(?Builder $finishedInventory = null): Builder
    {
        return ($finishedInventory ?? FinishedInventory::query())->whereIn('warehouse_id', Warehouse::query()->active()->select('id'));
    }

    /**
     * @param  list<int>|null  $variantIds
     * @return Collection<int, string|float>
     */
    public function sumQuantityByVariant(?array $variantIds = null): Collection
    {
        $query = $this->stockQuery()
            ->selectRaw('product_variant_id, SUM(quantity) as total_quantity')
            ->whereNotNull('product_variant_id')
            ->groupBy('product_variant_id');

        if ($variantIds !== null) {
            if ($variantIds === []) {
                return collect();
            }

            $query->whereIn('product_variant_id', $variantIds);
        }

        return $query->pluck('total_quantity', 'product_variant_id');
    }

    /**
     * @param  Builder<FinishedInventory>  $finishedInventory  Las existencias ya filtradas.
     * @param  array<string, mixed>  $filters  Lo validado: solo para devolverlo a la pantalla, no filtra.
     * @return array<string, mixed>
     */
    public function buildIndexData(User $user, Builder $finishedInventory, array $filters): array
    {
        $query = $this->stockQuery($finishedInventory)
            ->where('quantity', '>', 0)
            ->with([
                'product:id,name,category_id,unit_of_measure_id',
                'product.category:id,name',
                'product.unitOfMeasure:id,symbol',
                'productVariant:id,code,presentation_label,presentation_value',
                'warehouse:id,name,city,type',
            ])
            ->latest('id');

        // El costo de traslado solo con costs.view (docs/MATRIZ_RBAC.md, principio 1); la OP enlaza solo con
        // production_orders.view.
        $canViewCosts = $user->can(Permission::CostsView->value);

        $inventory = $query
            ->paginate(20)
            ->onEachSide(1)
            ->withQueryString();

        $lotsByRow = $this->lotsForRows(collect($inventory->items()), $canViewCosts);

        $inventory->through(fn (FinishedInventory $row): array => [
            'id' => $row->id,
            'quantity' => $row->quantity,
            'lots' => $lotsByRow[$this->lotKey($row->product_variant_id, $row->warehouse_id)] ?? [],
            'product' => $row->product ? [
                'id' => $row->product->id,
                'name' => $row->product->name,
                // El contenido de la presentación va en esta unidad: «Cuñete (25 kg)».
                'unit_symbol' => $row->product->unitOfMeasure?->symbol,
                'category' => $row->product->category ? [
                    'name' => $row->product->category->name,
                ] : null,
            ] : null,
            'variant' => $row->productVariant ? [
                'id' => $row->productVariant->id,
                'code' => $row->productVariant->code,
                'presentation_label' => $row->productVariant->presentation_label,
                'presentation_value' => $row->productVariant->presentation_value,
            ] : null,
            'warehouse' => $row->warehouse ? [
                'id' => $row->warehouse->id,
                'name' => $row->warehouse->name,
                'city' => $row->warehouse->city,
                'type' => $row->warehouse->type->value,
            ] : null,
        ]);

        $warehouseOptions = Warehouse::query()
            ->active()
            ->select('id', 'name')
            ->orderBy('name')
            ->get()
            ->map(fn (Warehouse $warehouse): array => ['value' => (string) $warehouse->id, 'label' => $warehouse->name])
            ->all();

        $productId = $filters['product_id'] ?? null;

        return [
            'inventory' => $inventory,
            'warehouseOptions' => $warehouseOptions,
            'filters' => array_merge($filters, [
                'product_name' => $productId !== null ? Product::query()->whereKey($productId)->value('name') : null,
            ]),
            // El producto enlaza a su detalle, que pide otro permiso: sin él, el nombre queda como texto.
            'can' => [
                'viewProducts' => $user->can(Permission::ProductsView->value),
                'viewProductionOrders' => $user->can(Permission::ProductionOrdersView->value),
                'viewCosts' => $canViewCosts,
            ],
        ];
    }

    /**
     * Lotes con stock de las filas de la página (presentación y bodega), en una sola consulta (stock → lote → OP),
     * del más antiguo al más nuevo.
     *
     * @param  Collection<int, FinishedInventory>  $rows
     * @return array<string, list<array<string, mixed>>>
     */
    private function lotsForRows(Collection $rows, bool $canViewCosts): array
    {
        $rows = $rows->filter(fn (FinishedInventory $row): bool => $row->product_variant_id !== null);

        if ($rows->isEmpty()) {
            return [];
        }

        $rowKeys = $rows
            ->mapWithKeys(fn (FinishedInventory $row): array => [$this->lotKey((int) $row->product_variant_id, $row->warehouse_id) => true])
            ->all();

        // Desde el lote, en el orden en que se despacha (`fifoOrder`, la misma regla de las salidas). El producto entra en
        // el filtro para que use el índice del lote (`product_id`, `product_variant_id`, `entry_date`).
        $stocks = FinishedProductBatch::query()
            ->join('finished_product_batch_stocks', 'finished_product_batch_stocks.finished_product_batch_id', '=', 'finished_product_batches.id')
            ->join('production_orders', 'production_orders.id', '=', 'finished_product_batches.production_order_id')
            // Con stock en esa bodega: la condición de `FinishedProductBatchStock::available()`, sobre la tabla unida.
            ->where('finished_product_batch_stocks.quantity', '>', 0)
            ->whereIn('finished_product_batches.product_id', $rows->pluck('product_id')->unique()->values()->all())
            ->whereIn('finished_product_batches.product_variant_id', $rows->pluck('product_variant_id')->unique()->values()->all())
            ->whereIn('finished_product_batch_stocks.warehouse_id', $rows->pluck('warehouse_id')->unique()->values()->all())
            ->fifoOrder()
            ->select([
                'finished_product_batch_stocks.id as stock_id',
                'finished_product_batch_stocks.warehouse_id',
                'finished_product_batch_stocks.quantity',
                'finished_product_batches.product_variant_id',
                'finished_product_batches.production_order_id',
                'finished_product_batches.entry_date',
                'finished_product_batches.transfer_unit_cost',
                'finished_product_batches.transfer_cost_estimated',
                'production_orders.order_number',
                'production_orders.lot_number',
                // El color de la OP (productos genéricos a pedido): en una misma fila puede haber lotes de colores
                // distintos, y solo la lista de lotes lo muestra.
                'production_orders.color',
            ])
            ->withCasts([
                'stock_id' => 'integer',
                'warehouse_id' => 'integer',
                'quantity' => 'integer',
                'entry_date' => 'date',
                'production_order_id' => 'integer',
                'lot_number' => 'integer',
            ])
            ->get();

        $lots = [];

        foreach ($stocks as $stock) {
            $key = $this->lotKey((int) $stock->product_variant_id, (int) $stock->getAttribute('warehouse_id'));

            // Las dos listas de ids cruzan presentaciones y bodegas: solo cuentan las parejas de la página.
            if (! isset($rowKeys[$key])) {
                continue;
            }

            $lot = [
                'id' => $stock->getAttribute('stock_id'),
                'lot_number' => $stock->getAttribute('lot_number'),
                'color' => $stock->getAttribute('color'),
                'entry_date' => $stock->getAttribute('entry_date')?->format('Y-m-d'),
                'quantity' => $stock->getAttribute('quantity'),
                'production_order' => [
                    'id' => $stock->production_order_id,
                    'order_number' => $stock->getAttribute('order_number'),
                ],
            ];

            if ($canViewCosts) {
                $lot['transfer_unit_cost'] = $stock->transfer_unit_cost;
                $lot['transfer_cost_estimated'] = $stock->transfer_cost_estimated;
            }

            $lots[$key][] = $lot;
        }

        return $lots;
    }

    private function lotKey(int $variantId, int $warehouseId): string
    {
        return $variantId.':'.$warehouseId;
    }
}
