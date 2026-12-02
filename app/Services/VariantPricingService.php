<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductVariant;
use App\Services\Pricing\ProductionCostCalculatorService;

class VariantPricingService
{
    public function __construct(
        private readonly DecimalCalculator $calculator,
        private readonly ProductionCostCalculatorService $productionCostCalculator,
    ) {}

    /**
     * Calcula y actualiza el costo y precio de una variante: (granel × presentación + envase + etiqueta) × (1 + CIF).
     *
     * @param  ProductVariant  $variant  La variante a actualizar
     * @param  string|float  $bulkCost  Costo del producto a granel (base)
     * @param  string|float|null  $cifPercentage  CIF del producto (porcentaje)
     * @param  string|float  $priceThreshold  Variación mínima (%) frente al precio vigente para actualizarlo
     * @param  string|float  $packageUnitCost  Costo unitario del material de envase
     * @param  string|float  $labelUnitCost  Costo unitario de la etiqueta habitual
     * @param  bool  $autoUpdatePrice  Si debe actualizar el precio automáticamente si supera el umbral
     * @param  bool  $forceRefresh  Si se debe forzar la actualización del precio ignorando el umbral
     */
    public function updateVariantCostAndPrice(
        ProductVariant $variant,
        string|float $bulkCost,
        string|float|null $cifPercentage,
        string|float $priceThreshold,
        string|float $packageUnitCost = '0',
        string|float $labelUnitCost = '0',
        bool $autoUpdatePrice = true,
        bool $forceRefresh = false
    ): void {
        $bulkCostStr = (string) $bulkCost;
        $presentationValue = (string) ($variant->presentation_value ?? 1);
        $packageUnitCostStr = (string) $packageUnitCost;

        $variantCostProduct = $this->calculator->mul($bulkCostStr, $presentationValue, 4);
        $newVariantCost = $this->calculator->add(
            $this->calculator->add($variantCostProduct, $packageUnitCostStr, 4),
            (string) $labelUnitCost,
            4
        );

        $variantUpdates = ['current_cost' => $newVariantCost];

        if ($autoUpdatePrice && $cifPercentage !== null) {
            $refreshedPrice = $this->productionCostCalculator->refreshedPrice(
                currentPrice: $variant->current_price !== null ? (string) $variant->current_price : null,
                newCost: $newVariantCost,
                cifPercentage: (string) $cifPercentage,
                threshold: (string) $priceThreshold,
                force: $forceRefresh,
            );

            if ($refreshedPrice !== null) {
                $variantUpdates['current_price'] = $refreshedPrice;
            }
        }

        $variant->update($variantUpdates);
    }

    /**
     * Solo el precio, con el costo que la presentación ya tiene: cuando cambia el CIF y su costo no se puede recalcular.
     */
    public function refreshPriceFromStoredCost(ProductVariant $variant, ?string $cifPercentage): void
    {
        if ($variant->current_cost === null || $cifPercentage === null) {
            return;
        }

        $variant->update(['current_price' => $this->productionCostCalculator->applyCifToCost((string) $variant->current_cost, $cifPercentage)]);
    }
}
