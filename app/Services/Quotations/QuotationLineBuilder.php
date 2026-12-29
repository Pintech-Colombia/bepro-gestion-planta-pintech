<?php

declare(strict_types=1);

namespace App\Services\Quotations;

use App\Enums\NumberType;
use App\Models\ProductVariant;
use Illuminate\Validation\ValidationException;

/**
 * Líneas de la cotización con sus precios y totales. Guardar (`price`) y la vista previa (`previewPricing`) usan el mismo
 * cálculo: lo que se ve en el formulario es lo que se guarda.
 */
class QuotationLineBuilder
{
    public function __construct(
        private readonly QuotationPricingService $pricingService,
    ) {}

    /**
     * Vista previa del formulario: los mismos precios y totales que se guardarían, sin guardar nada. El front no calcula
     * dinero; muestra lo que devuelve este método (PR 4b de la auditoría 3.6).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, int>  $keptVariantIds
     * @return array{items: array<int, array{list_unit_price: string, price_adjustment_pct: string, unit_price: string, subtotal: string}>, totals: array{subtotal: string, iva_amount: string, total: string}}
     */
    public function previewPricing(array $items, string $ivaPercentage, array $keptVariantIds = []): array
    {
        ['items' => $prepared, 'totals' => $totals] = $this->price($items, $ivaPercentage, $keptVariantIds);

        return [
            'items' => array_map(fn (array $item): array => [
                'list_unit_price' => $item['list_unit_price'],
                'price_adjustment_pct' => $item['price_adjustment_pct'],
                'unit_price' => $item['unit_price'],
                'subtotal' => $item['subtotal'],
            ], $prepared),
            'totals' => $totals,
        ];
    }

    /**
     * Precios de las líneas y totales del documento, comprobando que quepan en sus columnas (COT-02): una cantidad o un
     * precio enormes dan un error de validación y no un 500 al guardar en PostgreSQL.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, int>  $keptVariantIds
     * @return array{items: array<int, array<string, mixed>>, totals: array{subtotal: string, iva_amount: string, total: string}}
     */
    public function price(array $items, string $ivaPercentage, array $keptVariantIds = []): array
    {
        $prepared = $this->prepareItems($items, $keptVariantIds);
        $totals = $this->pricingService->calculateQuotationTotals($prepared, $ivaPercentage);

        foreach ($prepared as $index => $item) {
            NumberType::Money->ensureFits(
                $item['subtotal'],
                "items.{$index}.quantity",
                __('El subtotal de esta línea es demasiado grande. Revisa la cantidad y el precio.'),
            );
        }

        NumberType::Money->ensureFits(
            $totals['total'],
            'items',
            __('El total de la cotización es demasiado grande. Revisa las cantidades y los precios.'),
        );

        return ['items' => $prepared, 'totals' => $totals];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, int>  $keptVariantIds  Presentaciones que la cotización ya tenía: válidas aunque estén inactivas.
     * @return array<int, array<string, mixed>>
     */
    private function prepareItems(array $items, array $keptVariantIds = []): array
    {
        $variantIds = array_unique(array_map(
            fn (array $item): int => (int) $item['product_variant_id'],
            $items
        ));

        $variants = ProductVariant::query()
            ->with('product:id,description,name,sales_margin')
            ->whereIn('id', $variantIds)
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $keptVariantIds))
            ->get()
            ->keyBy('id');

        $prepared = [];

        foreach ($items as $item) {
            $variant = $variants->get((int) $item['product_variant_id']);

            if ($variant === null || $variant->product_id !== (int) $item['product_id']) {
                throw ValidationException::withMessages([
                    'items' => __('Una o más presentaciones no son válidas para el producto seleccionado.'),
                ]);
            }

            $listUnitPrice = $this->pricingService->resolveListUnitPrice($variant);

            if ($listUnitPrice === null) {
                $message = $variant->current_price === null
                    ? __('El producto :name no tiene precio de venta configurado.', ['name' => $variant->display_name])
                    : __('El producto :name no tiene margen de venta. Pide a un administrador que lo ponga en la lista de precios.', ['name' => $variant->display_name]);

                throw ValidationException::withMessages(['items' => $message]);
            }

            $pricing = $this->pricingService->resolveItemPricing(
                $listUnitPrice,
                isset($item['price_adjustment_pct']) ? (string) $item['price_adjustment_pct'] : null,
                isset($item['unit_price']) ? (string) $item['unit_price'] : null,
            );

            $quantity = (string) $item['quantity'];
            $subtotal = $this->pricingService->calculateLineSubtotal($quantity, $pricing['unit_price']);

            $prepared[] = [
                'product_id' => (int) $item['product_id'],
                'product_variant_id' => (int) $item['product_variant_id'],
                'type' => $item['type'] ?? null,
                'description' => $item['description'] ?? $variant->product?->description ?? $variant->product?->name,
                'color' => $item['color'] ?? null,
                'quantity' => $quantity,
                'list_unit_price' => $pricing['list_unit_price'],
                'price_adjustment_pct' => $pricing['price_adjustment_pct'],
                'unit_price' => $pricing['unit_price'],
                'subtotal' => $subtotal,
            ];
        }

        return $prepared;
    }

    /**
     * @param  array<string, mixed>  $item  una línea de `QuotationLineBuilder::price`
     * @return array<string, mixed>
     */
    public function itemAttributes(array $item, int $index): array
    {
        return [
            'product_id' => $item['product_id'],
            'product_variant_id' => $item['product_variant_id'],
            'type' => $item['type'] ?? null,
            'description' => $item['description'],
            'color' => $item['color'],
            'quantity' => $item['quantity'],
            'list_unit_price' => $item['list_unit_price'],
            'price_adjustment_pct' => $item['price_adjustment_pct'],
            'unit_price' => $item['unit_price'],
            'subtotal' => $item['subtotal'],
            'sort_order' => $index + 1,
        ];
    }
}
