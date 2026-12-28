<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\InventoryBatch;
use App\Models\RawMaterial;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lo que queda hoy de cada MP, lote por lote. La usan la hoja para contar la bodega (`RawMaterialStockExport`) y la
 * plantilla para cargar otra base (`BaseDataExporter`): lo que se cuenta es lo que se carga.
 */
class RawMaterialStockService
{
    /**
     * Las MP activas (y las inactivas a las que aún les quede algo), por código, con sus lotes con saldo en orden FIFO.
     *
     * @param  Builder<RawMaterial>  $rawMaterials
     * @return Collection<int, RawMaterial>
     */
    public function materialsWithLots(Builder $rawMaterials): Collection
    {
        return $rawMaterials
            ->where(fn (Builder $query) => $query
                ->where('is_active', true)
                ->orWhereHas('inventoryBatches', fn (Builder $lots) => $lots->available()))
            ->with([
                'category.family',
                'unitOfMeasure',
                'inventoryBatches' => fn ($lots) => $lots->available()->fifoOrder()->with('supplier'),
            ])
            ->get()
            // Orden natural (S-2 antes de S-10), que la base no da.
            ->sortBy('code', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * Una fila por lote, sin costos. Una MP sin existencia también sale, en 0: en la bodega puede haber lo que el sistema
     * no tiene. Las que no controlan inventario no se cuentan.
     *
     * @param  Builder<RawMaterial>  $rawMaterials  Las MP ya filtradas.
     * @return list<array{code: string, family: string|null, lot: string|null, entry_date: string|null, expiry_date: string|null, supplier: string|null, unit_symbol: string|null, quantity: string}>
     */
    public function countRows(Builder $rawMaterials): array
    {
        $rows = [];

        foreach ($this->materialsWithLots($rawMaterials->where('tracks_inventory', true)) as $material) {
            /** @var list<InventoryBatch|null> $lots */
            $lots = $material->inventoryBatches->isEmpty() ? [null] : $material->inventoryBatches->all();

            foreach ($lots as $lot) {
                $rows[] = [
                    'code' => $material->code,
                    'family' => $material->category?->family?->name,
                    'lot' => $lot?->lot_number,
                    'entry_date' => $lot?->entry_date->toDateString(),
                    'expiry_date' => $lot?->expiry_date?->toDateString(),
                    'supplier' => $lot?->supplier?->name,
                    'unit_symbol' => $material->unitOfMeasure?->symbol,
                    'quantity' => $lot === null ? '0' : $lot->remaining_quantity,
                ];
            }
        }

        return $rows;
    }
}
