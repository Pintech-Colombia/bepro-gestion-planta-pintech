<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ProductionOrderStatus;
use App\Enums\RemnantStatus;
use App\Models\FinishedInventory;
use App\Models\FormulaDetail;
use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\ProductionRemnant;
use App\Models\ProductVariant;
use App\Models\Warehouse;

/**
 * Reglas que impiden desactivar un dato maestro mientras algo en curso lo necesita (docs/POLITICA_ELIMINACION.md §3.1):
 * no se desactiva lo que tiene valor en libros (stock, saldos de producción) ni lo que una orden en curso va a usar,
 * porque después ningún selector lo ofrecería y ese valor quedaría atrapado.
 *
 * Las fórmulas no tienen regla: se desactivan al activar otra versión, y una orden en curso no depende de que su
 * fórmula siga activa (conserva sus propios detalles).
 *
 * Cada método devuelve el motivo del bloqueo, listo para mostrar, o `null` si se puede desactivar. Reactivar nunca se
 * bloquea.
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
