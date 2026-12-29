<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ProductionOrderStatus;
use App\Enums\RemnantStatus;
use App\Models\FinishedInventory;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\ProductionRemnant;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reglas que impiden desactivar un dato maestro mientras algo en curso lo necesita (docs/POLITICA_ELIMINACION.md §3.1):
 * no se desactiva lo que tiene valor en libros (stock, saldos de producción) ni lo que una orden en curso va a usar,
 * porque después ningún selector lo ofrecería y ese valor quedaría atrapado.
 *
 * Las fórmulas no tienen regla: se desactivan al activar otra versión, y una orden en curso no depende de que su
 * fórmula siga activa (conserva sus propios detalles).
 *
 * Cada método devuelve el motivo del bloqueo, listo para mostrar, o `null` si se puede. Reactivar solo se bloquea en un
 * producto o una fórmula a los que les falta una pieza (`productActivationBlocker`, `formulaActivationBlocker`).
 */
class DeactivationGuardService
{
    public function productBlocker(Product $product): ?string
    {
        if ($this->hasOpenOrders(['product_id' => $product->id])) {
            return __('No se puede desactivar el producto: tiene órdenes de producción en curso.');
        }

        // Desactivar el producto oculta todas sus presentaciones en los pedidos: su stock ya no se podría vender.
        if ($this->hasFinishedStock(['product_id' => $product->id])) {
            return __('No se puede desactivar el producto: tiene stock de producto terminado.');
        }

        // Inactivo, ya no se podría editar la fórmula que lo lleva ni crear otra versión con él.
        $line = $this->formulaLineInUse('product_id', $product->id);

        if ($line !== null) {
            return __('No se puede desactivar el producto: la fórmula v:version de :product lo lleva como ingrediente. Cámbiala o desactívala primero.', [
                'version' => $line->formula->version,
                'product' => $line->formula->product?->name,
            ]);
        }

        return null;
    }

    /**
     * Mientras el producto estuvo inactivo, sus fórmulas no protegían sus ingredientes (`formulaLineInUse`): al volver, si
     * alguno quedó inactivo, su costo no se podría recalcular o su fórmula no se podría editar, y su precio quedaría viejo.
     */
    public function productActivationBlocker(Product $product): ?string
    {
        return $this->inactiveIngredientMessage(FormulaDetail::query()
            ->whereHas('formula', fn ($query) => $query->where('product_id', $product->id)->where('is_active', true)));
    }

    public function formulaActivationBlocker(Formula $formula): ?string
    {
        return $this->inactiveIngredientMessage(FormulaDetail::query()->where('formula_id', $formula->id));
    }

    public function variantBlocker(ProductVariant $variant): ?string
    {
        if ($this->hasFinishedStock(['product_variant_id' => $variant->id])) {
            return __('No se puede desactivar la presentación: tiene stock de producto terminado.');
        }

        // Al terminar, la orden ingresaría su producto terminado en una presentación inactiva.
        $plannedInOpenOrder = ProductionOrderPackagingPlan::query()
            ->where('product_variant_id', $variant->id)
            ->whereHas('productionOrder', fn ($query) => $query->whereIn('status', ProductionOrderStatus::open()))
            ->exists();

        if ($plannedInOpenOrder) {
            return __('No se puede desactivar la presentación: una orden de producción en curso la va a envasar.');
        }

        // Una fórmula activa la usa para costear su línea de producto (P14): sin ella, esa fórmula quedaría sin costo.
        $line = $this->formulaLineInUse('costing_variant_id', $variant->id);

        if ($line !== null) {
            return __('No se puede desactivar la presentación: la fórmula v:version de :product la usa para costear un ingrediente. Cámbiala allí primero.', [
                'version' => $line->formula->version,
                'product' => $line->formula->product?->name,
            ]);
        }

        return null;
    }

    /**
     * También impide eliminarla: con un lote ya tiene historial (`RemoveRawMaterialAction`).
     */
    public function rawMaterialBlocker(RawMaterial $rawMaterial): ?string
    {
        $hasAvailableBatches = $rawMaterial->inventoryBatches()
            ->available()
            ->exists();

        if ($hasAvailableBatches) {
            return __('No se puede desactivar ni eliminar la materia prima porque tiene lotes activos con stock disponible.');
        }

        return null;
    }

    public function warehouseBlocker(Warehouse $warehouse): ?string
    {
        $hasRawMaterialStock = InventoryBatch::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('remaining_quantity', '>', 0)
            ->exists();

        if ($hasRawMaterialStock || $this->hasFinishedStock(['warehouse_id' => $warehouse->id])) {
            return __('No se puede desactivar la bodega: tiene stock de materia prima o de producto terminado.');
        }

        // Los saldos solo se consumen en órdenes de su misma bodega, y una bodega inactiva no recibe órdenes nuevas.
        $hasAvailableRemnants = ProductionRemnant::query()
            ->where('warehouse_id', $warehouse->id)
            ->whereIn('status', RemnantStatus::withStock())
            ->where('available_quantity', '>', 0)
            ->exists();

        if ($hasAvailableRemnants) {
            return __('No se puede desactivar la bodega: tiene saldos de producción disponibles.');
        }

        if ($this->hasOpenOrders(['warehouse_id' => $warehouse->id])) {
            return __('No se puede desactivar la bodega: tiene órdenes de producción en curso.');
        }

        return null;
    }

    /**
     * Una línea de fórmula en uso que apunta a ese registro, con su fórmula y su producto; `null` si no hay. En uso =
     * fórmula activa de un producto activo: la de referencia de un producto inactivo no se puede desactivar, así que
     * contarla dejaría sus ingredientes activos para siempre.
     */
    private function formulaLineInUse(string $column, int $id): ?FormulaDetail
    {
        return FormulaDetail::query()
            ->where($column, $id)
            ->whereHas('formula', fn ($query) => $query
                ->where('is_active', true)
                ->whereHas('product', fn ($product) => $product->where('is_active', true)))
            ->with('formula.product:id,name')
            ->first();
    }

    /**
     * Qué activar primero si una de esas líneas lleva un producto inactivo o se costea con una presentación inactiva.
     *
     * @param  Builder<FormulaDetail>  $lines
     */
    private function inactiveIngredientMessage(Builder $lines): ?string
    {
        $line = $lines
            ->where(fn ($query) => $query
                ->whereHas('product', fn ($product) => $product->where('is_active', false))
                ->orWhereHas('costingVariant', fn ($variant) => $variant->where('is_active', false)))
            ->with(['formula:id,version', 'product:id,name,is_active', 'costingVariant:id,presentation_label'])
            ->orderBy('id')
            ->first();

        if ($line === null) {
            return null;
        }

        $names = [
            'version' => $line->formula->version,
            'product' => $line->product?->name,
            'presentation' => $line->costingVariant?->presentation_label,
        ];

        return $line->product?->is_active === false
            ? __('No se puede activar: la fórmula v:version lleva :product, que está inactivo. Actívalo primero.', $names)
            : __('No se puede activar: la fórmula v:version usa la presentación «:presentation» de :product, que está inactiva. Actívala primero.', $names);
    }

    /**
     * @param  array<string, int>  $conditions
     */
    private function hasFinishedStock(array $conditions): bool
    {
        return FinishedInventory::query()
            ->where($conditions)
            ->where('quantity', '>', 0)
            ->exists();
    }

    /**
     * @param  array<string, int>  $conditions
     */
    private function hasOpenOrders(array $conditions): bool
    {
        return ProductionOrder::query()
            ->where($conditions)
            ->whereIn('status', ProductionOrderStatus::open())
            ->exists();
    }
}
