<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Products\CreateProductVariantAction;
use App\Actions\Products\UpdateProductVariantAction;
use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Http\Requests\Products\StoreProductVariantRequest;
use App\Http\Requests\Products\UpdateProductVariantRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class ProductVariantController extends Controller
{
    public function __construct(
        private readonly CreateProductVariantAction $createProductVariant,
        private readonly UpdateProductVariantAction $updateProductVariant,
        private readonly DeleteUnusedRecordAction $deleteUnused,
    ) {}

    public function store(StoreProductVariantRequest $request, Product $product): RedirectResponse
    {
        $this->authorize('manageVariants', $product);

        $this->createProductVariant->execute($product, $request->validated());

        Inertia::flash('success', __('Variante creada exitosamente.'));

        return redirect()
            ->route('products.show', $product);
    }

    public function update(UpdateProductVariantRequest $request, Product $product, ProductVariant $variant): RedirectResponse
    {
        $this->authorize('manageVariants', $product);

        try {
            $this->updateProductVariant->execute($product, $variant, $request->validated());
        } catch (DomainException $exception) {
            Inertia::flash('error', $exception->getMessage());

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
