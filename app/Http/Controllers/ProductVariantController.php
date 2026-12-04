<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Products\UpdateProductVariantAction;
use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Http\Requests\Products\StoreProductVariantRequest;
use App\Http\Requests\Products\UpdateProductVariantRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ProductionCostRecalculationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ProductVariantController extends Controller
{
    public function __construct(
        private readonly ProductionCostRecalculationService $productionCostRecalculationService,
        private readonly UpdateProductVariantAction $updateProductVariant,
        private readonly DeleteUnusedRecordAction $deleteUnused,
    ) {}

    public function store(StoreProductVariantRequest $request, Product $product): RedirectResponse
    {
        $this->authorize('manageVariants', $product);

        $validated = $request->validated();
        $validated['product_id'] = $product->id;
        $validated['unit_of_measure_id'] = $product->unit_of_measure_id;

        DB::transaction(function () use ($validated, $product): void {
            ProductVariant::create($validated);
            // Solo cambian las presentaciones, no el granel: recalcular el producto completo no costearía nada sin
            // fórmula activa y, con ella, dejaría un registro sin variación en el historial de costos.
            $this->productionCostRecalculationService->repriceVariantsOfProduct($product);
        });

        Inertia::flash('success', __('Variante creada exitosamente.'));

        return redirect()
            ->route('products.show', $product);
    }

    public function update(UpdateProductVariantRequest $request, Product $product, ProductVariant $variant): RedirectResponse
    {
        $this->authorize('manageVariants', $product);

        $blocker = $this->updateProductVariant->execute($product, $variant, $request->validated());

        if ($blocker !== null) {
            Inertia::flash('error', $blocker);

            return back();
        }

        Inertia::flash('success', __('Variante actualizada exitosamente.'));

        return redirect()
            ->route('products.show', $product);
    }

    public function destroy(Product $product, ProductVariant $variant): RedirectResponse
    {
        $this->authorize('manageVariants', $product);

        // Solo si nunca se usó (cotizaciones, pedidos, inventario, lotes, precios): si no, se desactiva
        // (docs/POLITICA_ELIMINACION.md §3.1).
        if (! $this->deleteUnused->execute($variant)) {
            Inertia::flash('error', __('La presentación tiene historial (cotizaciones, pedidos, inventario o precios). Desactívala en su lugar.'));

            return back();
        }

        Inertia::flash('success', __('Variante eliminada exitosamente.'));

        return redirect()
            ->route('products.show', $product);
    }
}
