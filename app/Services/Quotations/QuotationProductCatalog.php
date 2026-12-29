<?php

declare(strict_types=1);

namespace App\Services\Quotations;

use App\Models\Product;
use App\Models\ProductVariant;

class QuotationProductCatalog
{
    public function __construct(
        private readonly QuotationPricingService $pricingService,
    ) {}

    /**
     * Catálogo del formulario: productos y presentaciones activos, más los que la cotización ya usa al editarla.
     *
     * @param  array{client_id: int|null, product_ids: array<int, int>, variant_ids: array<int, int>}|null  $kept
     * @return array<int, array<string, mixed>>
     */
    public function catalogProducts(?array $kept = null): array
    {
        $keptProductIds = $kept['product_ids'] ?? [];
        $keptVariantIds = $kept['variant_ids'] ?? [];

        return Product::query()
            ->with([
                'variants' => fn ($query) => $query
                    ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $keptVariantIds))
                    ->orderedByPresentation(),
            ])
            ->where(fn ($query) => $query->sellable()->orWhereIn('id', $keptProductIds))
            ->orderBy('name')
            ->get(['id', 'name', 'description', 'sales_margin'])
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'description' => $product->description,
                'variants' => $product->variants->map(function (ProductVariant $variant) {
                    $listPrice = $this->pricingService->resolveListUnitPrice($variant);

                    return [
                        'id' => $variant->id,
                        'presentation_label' => $variant->presentation_label,
                        'presentation_value' => $variant->presentation_value,
                        'sales_price' => $listPrice !== null ? (float) $listPrice : null,
                    ];
                }),
            ])
            ->all();
    }
}
