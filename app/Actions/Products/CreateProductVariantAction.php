<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Pricing\ProductionCostRecalculationService;
use Illuminate\Support\Facades\DB;

/**
 * Crea una presentación con su costo y su precio: si no se pueden guardar, no queda la presentación. El producto y la
 * unidad son los del producto que recibe, no los que se envíen.
 */
class CreateProductVariantAction
{
    public function __construct(
        private readonly ProductionCostRecalculationService $productionCostRecalculationService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return ProductVariant sin el costo ni el precio calculados: quedan en la base, no en este objeto.
     */
    public function execute(Product $product, array $validated): ProductVariant
    {
        $validated['product_id'] = $product->id;
        $validated['unit_of_measure_id'] = $product->unit_of_measure_id;

        return DB::transaction(function () use ($validated, $product): ProductVariant {
            $variant = ProductVariant::create($validated);
            // Solo cambian las presentaciones, no el granel: recalcular el producto completo no costearía nada sin
            // fórmula activa y, con ella, dejaría un registro sin variación en el historial de costos.
            $this->productionCostRecalculationService->repriceVariantsOfProduct($product);

            return $variant;
        });
    }
}
