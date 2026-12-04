<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NumberType;
use App\Jobs\RecalculateProductDependentCosts;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\Product;
use App\Models\ProductionCost;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Services\Pricing\ProductionCostCalculatorService;
use App\Services\Pricing\ProductLineTheoreticalCost;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProductionCostRecalculationService
{
    public function __construct(
        private readonly VariantPricingService $variantPricingService,
        private readonly ProductionCostCalculatorService $productionCostCalculator,
        private readonly DecimalCalculator $calculator,
        private readonly FormulaService $formulaService,
        private readonly ProductLineTheoreticalCost $productLineCost,
    ) {}

    /**
     * Costo de granel del producto con su fórmula de referencia de precio (D-FOR1): las demás activas sirven para
     * producir, pero no definen el precio de lista. Sin fórmula de referencia devuelve null y no toca nada.
     */
    public function recalculateForProduct(int $productId, bool $forcePriceRefresh = false, int $chainDepth = 0): ?ProductionCost
    {
        return DB::transaction(function () use ($productId, $forcePriceRefresh, $chainDepth): ?ProductionCost {
            // Filas completas, aquí y en las presentaciones: el producto y sus variantes se guardan después, y la auditoría
            // compara contra lo leído. Con columnas parciales registraría como cambio cada atributo que no se leyó.
            $product = Product::query()
                ->whereKey($productId)
                ->lockForUpdate()
                ->first();

            if ($product === null) {
                return null;
            }

            $referenceFormula = Formula::query()
                ->where('product_id', $productId)
                ->priceReference()
                ->with(['details.unitOfMeasure', 'details.rawMaterial:id,code,unit_of_measure_id,current_price', 'details.rawMaterial.unitOfMeasure', 'details.product', 'details.costingVariant'])
                ->first();

            if ($referenceFormula === null) {
                return null;
            }

            $unpricedCodes = $this->formulaService->unpricedMaterialCodes($referenceFormula->details);

            // Igual que un producto sin costo: no se costea, y el producto conserva lo que tenía hasta la primera compra.
            if ($unpricedCodes !== []) {
                throw new DomainException(__('Sin precio: :codes.', ['codes' => implode(', ', $unpricedCodes)]));
            }

            // Un producto como ingrediente (PT consumible) vale su costo teórico por kilo (P13): de su propia fórmula, con su
            // CIF y sin su margen. Si no se puede calcular, el producto conserva su costo (lo deja en el log `OrLog`).
            $productLineCosts = $this->productLineCost->forLines($referenceFormula->details);

            $calculatedCost = '0';
            foreach ($referenceFormula->details as $detail) {
                if ($detail->isProductLine()) {
                    $calculatedCost = $this->calculator->add($calculatedCost, $this->productLineItemCost($detail, $productLineCosts[(int) $detail->id] ?? null), 4);

                    continue;
                }

                // La línea va en su propia unidad (g, kg, gal…) y el precio es por la unidad de la materia prima: se
                // convierte igual que al crear la OP (FOR-06).
                $quantityInMaterialUnit = $this->formulaService->convertQuantity((string) $detail->quantity, $detail->unitOfMeasure, $detail->rawMaterial->unitOfMeasure);
                $price = (string) $detail->rawMaterial->current_price;
                $itemCost = $this->calculator->round($this->calculator->mul($quantityInMaterialUnit, $price, 10), 4);
                $calculatedCost = $this->calculator->add($calculatedCost, $itemCost, 4);
            }

            $previousCost = ProductionCost::query()
                ->where('product_id', $productId)
                ->whereNull('production_order_id')
                ->latest('calculated_at')
                ->latest('id')
                ->first();

            $variationPercentage = null;
            if ($previousCost !== null && ! $this->calculator->isZero($previousCost->cost)) {
                $difference = $this->calculator->sub($calculatedCost, (string) $previousCost->cost, 10);
                $ratio = $this->calculator->div($difference, (string) $previousCost->cost, 10);
                $variationPercentage = $this->calculator->round($this->calculator->mul($ratio, '100', 10), 4);

                // Con un costo anterior casi en cero (precios de relleno en la carga inicial) la variación no cabe ni en
                // su columna. Se guarda el tope: el dato sigue diciendo «subió muchísimo» y el recálculo no se cae (ESQ-01).
                $maxVariation = NumberType::ComputedPercentage->max();
                if ($this->calculator->cmp($variationPercentage, $maxVariation, 4) > 0) {
                    // Deja rastro: casi siempre es un precio de relleno que alguien debe corregir.
                    Log::warning('Variación de costo fuera de rango: se guarda el tope.', [
                        'product_id' => $productId,
                        'previous_cost' => (string) $previousCost->cost,
                        'new_cost' => $calculatedCost,
                        'variation_percentage' => $variationPercentage,
                    ]);
                    $variationPercentage = $maxVariation;
                }
            }

            $productCifPercentage = $product->cif_percentage !== null ? (string) $product->cif_percentage : null;
            $priceThreshold = (string) ($product->price_threshold ?? '0');

            $productUpdates = ['current_cost' => $calculatedCost];

            $refreshedPrice = $productCifPercentage !== null
                ? $this->productionCostCalculator->refreshedPrice(
                    currentPrice: $product->current_price !== null ? (string) $product->current_price : null,
                    newCost: $calculatedCost,
                    cifPercentage: $productCifPercentage,
                    threshold: $priceThreshold,
                    force: $forcePriceRefresh,
                )
                : null;

            if ($refreshedPrice !== null) {
                $productUpdates['current_price'] = $refreshedPrice;
            }

            $product->update($productUpdates);

            $this->repriceVariants(
                variants: $this->variantsOf($product),
                bulkCost: $calculatedCost,
                cifPercentage: $productCifPercentage,
                priceThreshold: $priceThreshold,
                forcePriceRefresh: $forcePriceRefresh,
            );

            // Los productos que llevan este en su fórmula de referencia se recalculan después, en segundo plano (D-7).
            $this->dispatchDependentsOf($productId, $chainDepth + 1);

            return ProductionCost::create([
                'product_id' => $productId,
                'formula_id' => (int) $referenceFormula->id,
                'production_order_id' => null,
                'cost' => $calculatedCost,
                'unit_cost' => $calculatedCost,
                'variation_percentage' => $variationPercentage,
                'calculated_at' => now(),
            ]);
        });
    }

    /**
     * Como recalculateForProduct(), pero un producto que no se puede costear no tumba a quien llama: queda en el log
     * (`Log::warning`) y devuelve null. Pasa con una materia prima sin precio, con un producto ingrediente sin costo y con una
     * línea cuya unidad no se convierte, que la aplicación ya no deja guardar: datos cargados sin validar (P-5, CL-07). Para los recorridos, donde un dato malo
     * no debe frenar a los demás productos, y para después de guardar, cuando el cambio ya quedó hecho.
     *
     * @param  array<string, int>  $context  Lo que disparó el recálculo (materia prima, unidad, fórmula), para el log.
     */
    public function recalculateForProductOrLog(int $productId, array $context = [], int $chainDepth = 0, bool $forcePriceRefresh = false): ?ProductionCost
    {
        try {
            return $this->recalculateForProduct($productId, $forcePriceRefresh, $chainDepth);
        } catch (DomainException $exception) {
            Log::warning('No se pudo recalcular el costo del producto: se deja como estaba.', [
                'product_id' => $productId,
                ...$context,
                'reason' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Recalcula los productos cuya fórmula **de referencia** lleva `$productId` como ingrediente. Lo llama el trabajo de la
     * cadena (`RecalculateProductDependentCosts`); cada recálculo despacha el siguiente nivel.
     */
    public function recalculateDependentsOf(int $productId, int $depth): int
    {
        $productIds = Formula::query()
            ->priceReference()
            ->where('product_id', '!=', $productId)
            ->whereHas('details', fn ($query) => $query->where('product_id', $productId))
            ->pluck('product_id')
            ->unique()
            ->values()
            ->all();

        $recalculated = 0;
        foreach ($productIds as $dependentId) {
            if ($this->recalculateForProductOrLog((int) $dependentId, ['source_product_id' => $productId], $depth) !== null) {
                $recalculated++;
            }
        }

        return $recalculated;
    }

    /**
     * Encola el recálculo de los productos que llevan `$productId`: para los cambios que no pasan por
     * `recalculateForProduct` (presentaciones, peso de referencia, último lote, CIF sin fórmula).
     */
    public function dispatchDependentsOf(int $productId, int $depth = 1): void
    {
        // Solo si alguna fórmula de referencia lo lleva: la mayoría de los productos no es ingrediente de nadie, y un
        // recorrido por materia prima no debe dejar un trabajo vacío por cada producto.
        $hasDependents = FormulaDetail::query()
            ->where('product_id', $productId)
            ->whereHas('formula', fn ($query) => $query->priceReference()->where('product_id', '!=', $productId))
            ->exists();

        if ($hasDependents) {
            RecalculateProductDependentCosts::dispatch($productId, $depth)->afterCommit();
        }
    }

    /**
     * El costo de una línea de producto en la fórmula: kilos por unidad del producto que se fabrica × costo teórico por
     * kilo.
     *
     * @param  array{cost_per_kg: string|null, reason: string|null}|null  $cost
     *
     * @throws DomainException si no se puede costear (sin forma de costeo, sin peso o sin costo del producto fuente).
     */
    private function productLineItemCost(FormulaDetail $detail, ?array $cost): string
    {
        $productName = $detail->product?->name ?? '#'.$detail->product_id;

        if ($cost === null || $cost['cost_per_kg'] === null) {
            throw new DomainException($this->productLineCost->reasonLabel(
                $cost['reason'] ?? ProductLineTheoreticalCost::REASON_MISSING_SOURCE_COST,
                $productName,
                $detail->product?->unitName() ?? __('unidad'),
            ));
        }

        $toKg = $detail->unitOfMeasure?->to_kg_conversion;

        if ($toKg === null) {
            throw new DomainException(__('La línea de :product no está en una unidad de peso.', ['product' => $productName]));
        }

        $kilos = $this->calculator->mul((string) $detail->quantity, (string) $toKg, 10);

        return $this->calculator->round($this->calculator->mul($kilos, $cost['cost_per_kg'], 10), 4);
    }

    public function recalculateForRawMaterial(int $rawMaterialId): int
    {
        $productIds = Formula::query()
            ->priceReference()
            ->whereHas('details', fn ($query) => $query->where('raw_material_id', $rawMaterialId))
            ->pluck('product_id')
            ->unique()
            ->values()
            ->all();

        $recalculated = 0;
        foreach ($productIds as $productId) {
            if ($this->recalculateForProductOrLog((int) $productId, ['raw_material_id' => $rawMaterialId]) !== null) {
                $recalculated++;
            }
        }

        // Si es el envase o la etiqueta de alguna presentación, esas también cambian (las de los productos recién
        // recalculados ya tomaron el precio nuevo).
        $this->repriceVariantsUsingPackagingMaterial($rawMaterialId, exceptProductIds: $productIds);

        return $recalculated;
    }

    /**
     * Recalcula los productos cuya fórmula de referencia convierte con esta unidad: una línea escrita en ella o una materia
     * prima que se mide en ella. Se llama al corregir su equivalencia (RecalculateUnitDependentCosts). Si es la unidad de
     * peso de algún producto, su equivalencia son los kilos por unidad de ese producto (`Product::fixedKgPerUnit`): se
     * encolan también los productos que lo llevan como ingrediente.
     */
    public function recalculateForUnit(int $unitOfMeasureId): int
    {
        $productIds = Formula::query()
            ->priceReference()
            ->whereHas('details', fn ($query) => $query
                ->where('unit_of_measure_id', $unitOfMeasureId)
                ->orWhereHas('rawMaterial', fn ($material) => $material->where('unit_of_measure_id', $unitOfMeasureId)))
            ->pluck('product_id')
            ->unique()
            ->values()
            ->all();

        $recalculated = 0;
        foreach ($productIds as $productId) {
            if ($this->recalculateForProductOrLog((int) $productId, ['unit_of_measure_id' => $unitOfMeasureId]) !== null) {
                $recalculated++;
            }
        }

        Product::query()
            ->where('unit_of_measure_id', $unitOfMeasureId)
            ->pluck('id')
            ->each(fn (int $productId) => $this->dispatchDependentsOf($productId));

        return $recalculated;
    }

    /**
     * Recalcula solo las presentaciones que usan la materia prima como envase o etiqueta, con el costo de granel que ya
     * tiene su producto. No pasa por `recalculateForProduct`: el granel no cambió, y recalcularlo dejaría en el historial
     * de costos un registro sin variación por cada producto que usa ese envase. Cubre también los productos sin fórmula
     * de referencia, que `recalculateForProduct` salta.
     *
     * @param  list<int>  $exceptProductIds
     */
    public function repriceVariantsUsingPackagingMaterial(int $rawMaterialId, array $exceptProductIds = []): int
    {
        $variants = ProductVariant::query()
            ->where(fn ($query) => $query
                ->where('package_raw_material_id', $rawMaterialId)
                ->orWhere('label_raw_material_id', $rawMaterialId))
            ->whereNotIn('product_id', $exceptProductIds)
            ->get();

        $products = Product::query()
            ->whereIn('id', $variants->pluck('product_id')->unique()->all())
            ->get()
            ->keyBy('id');

        // Una sola consulta de precios para todas: un envase puede estar en cientos de productos.
        $unitPrices = $this->packagingUnitPrices($variants);

        foreach ($variants->groupBy('product_id') as $productId => $productVariants) {
            $product = $products->get($productId);

            // Sin costo de granel no hay con qué costear: las presentaciones quedarían en envase + etiqueta y su precio
            // casi en cero. Se dejan como estaban hasta que el producto tenga fórmula o costo.
            if ($product === null || $product->current_cost === null) {
                continue;
            }

            DB::transaction(fn () => $this->repriceVariants(
                variants: $productVariants->each(fn (ProductVariant $variant) => $variant->setRelation('product', $product)),
                bulkCost: (string) $product->current_cost,
                cifPercentage: $product->cif_percentage !== null ? (string) $product->cif_percentage : null,
                priceThreshold: (string) ($product->price_threshold ?? '0'),
                unitPrices: $unitPrices,
            ));

            $this->dispatchDependentsOf((int) $productId);
        }

        return $variants->count();
    }

    /**
     * Precio de un producto sin fórmula de referencia y de sus presentaciones, con el costo de granel que ya tiene (al cambiar su
     * CIF o su umbral). Misma regla que con fórmula: sin costo de granel no se toca nada (el precio quedaría en 0), y sin
     * CIF no se calcula precio, ni en el producto ni en sus presentaciones (VariantPricingService).
     */
    public function repriceProductWithoutFormula(Product $product): void
    {
        if ($product->current_cost === null) {
            return;
        }

        DB::transaction(function () use ($product): void {
            if ($product->cif_percentage !== null) {
                $product->update(['current_price' => $this->productionCostCalculator->applyCifToCost((string) $product->current_cost, (string) $product->cif_percentage)]);
            }

            // Ya despacha la cadena: el CIF también cambia el costo teórico de este producto como ingrediente.
            $this->repriceVariantsOfProduct($product, forcePriceRefresh: true);
        });
    }

    /**
     * Recalcula todas las presentaciones de un producto con su costo de granel actual, sin tocar el granel. Un producto
     * sin costo de granel (sin fórmula nunca costeada) no se toca.
     */
    public function repriceVariantsOfProduct(Product $product, bool $forcePriceRefresh = false): void
    {
        // Igual que en repriceVariantsUsingPackagingMaterial: sin costo de granel, nada que recalcular.
        if ($product->current_cost === null) {
            return;
        }

        $this->repriceVariants(
            variants: $this->variantsOf($product),
            bulkCost: (string) $product->current_cost,
            cifPercentage: $product->cif_percentage !== null ? (string) $product->cif_percentage : null,
            priceThreshold: (string) ($product->price_threshold ?? '0'),
            forcePriceRefresh: $forcePriceRefresh,
        );

        // Una línea que lo costea «con presentación» usa el costo de la presentación.
        $this->dispatchDependentsOf((int) $product->id);
    }

    /**
     * Después de editar una presentación. Si cambió algo de lo que sale su costo y su envase o etiqueta no tiene precio,
     * el costo que tenía es de otra presentación: queda sin costo ni precio, como una nueva, hasta que se pueda calcular.
     */
    public function repriceEditedVariant(Product $product, ProductVariant $variant): void
    {
        if (($variant->contentChanged() || $variant->wasChanged(['package_raw_material_id', 'label_raw_material_id']))
            && $variant->load(['packageRawMaterial', 'labelRawMaterial'])->unpricedMaterialCodes() !== []) {
            $variant->update(['current_cost' => null, 'current_price' => null]);
        }

        $this->repriceVariantsOfProduct($product);
    }

    /**
     * Las presentaciones del producto con su producto ya puesto, para que la auditoría no lo consulte por cada una.
     *
     * @return Collection<int, ProductVariant>
     */
    private function variantsOf(Product $product): Collection
    {
        return ProductVariant::query()
            ->where('product_id', $product->id)
            ->get()
            ->each(fn (ProductVariant $variant) => $variant->setRelation('product', $product));
    }

    /**
     * Costo y precio de cada presentación: granel × presentación + envase + etiqueta, a su precio de referencia actual.
     * Si el envase o la etiqueta no tiene precio, conserva su costo: no se suma en 0.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @param  Collection<int, string|null>|null  $unitPrices  Precios ya cargados (`packagingUnitPrices`); si faltan, se consultan.
     */
    private function repriceVariants(
        Collection $variants,
        string $bulkCost,
        ?string $cifPercentage,
        string $priceThreshold,
        bool $forcePriceRefresh = false,
        ?Collection $unitPrices = null,
    ): void {
        $unitPrices ??= $this->packagingUnitPrices($variants);

        // `null`: tiene envase o etiqueta, pero sin precio. Sin envase o sin etiqueta no hay nada que sumar.
        $unitPrice = fn (?int $materialId): ?string => $materialId !== null ? $unitPrices->get($materialId) : '0';

        $autoUpdatePrice = (bool) config('production.auto_update_variant_price', true);

        foreach ($variants as $variant) {
            $packageUnitCost = $unitPrice($variant->package_raw_material_id !== null ? (int) $variant->package_raw_material_id : null);
            $labelUnitCost = $unitPrice($variant->label_raw_material_id !== null ? (int) $variant->label_raw_material_id : null);

            if ($packageUnitCost === null || $labelUnitCost === null) {
                // El costo se conserva, pero un CIF o un umbral nuevo sí mueve el precio, como en el producto.
                if ($forcePriceRefresh && $autoUpdatePrice) {
                    $this->variantPricingService->refreshPriceFromStoredCost($variant, $cifPercentage);
                }

                continue;
            }

            $this->variantPricingService->updateVariantCostAndPrice(
                variant: $variant,
                bulkCost: $bulkCost,
                cifPercentage: $cifPercentage,
                priceThreshold: $priceThreshold,
                packageUnitCost: $packageUnitCost,
                labelUnitCost: $labelUnitCost,
                autoUpdatePrice: $autoUpdatePrice,
                forceRefresh: $forcePriceRefresh,
            );
        }
    }

    /**
     * Precio de referencia actual del envase y la etiqueta de cada presentación, por id de materia prima.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @return Collection<int, string|null>
     */
    private function packagingUnitPrices(Collection $variants): Collection
    {
        $materialIds = $variants
            ->flatMap(fn (ProductVariant $variant): array => [$variant->package_raw_material_id, $variant->label_raw_material_id])
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return RawMaterial::query()
            ->whereIn('id', $materialIds)
            ->pluck('current_price', 'id')
            ->map(fn ($price): ?string => $price !== null ? (string) $price : null);
    }
}
