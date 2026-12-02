<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Http\Requests\Products\StoreProductVariantRequest;
use App\Http\Requests\Products\UpdateProductVariantRequest;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\DeactivationGuardService;
use App\Services\ProductionCostRecalculationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ProductVariantController extends Controller
{
    public function __construct(
        private readonly ProductionCostRecalculationService $productionCostRecalculationService,
        private readonly DeactivationGuardService $deactivationGuard,
        private readonly DeleteUnusedRecordAction $deleteUnused,
    ) {}

    public function store(StoreProductVariantRequest $request, Product $product): RedirectResponse
    {
        $this->authorize('manageVariants', $product);

        $validated = $request->validated();
        $validated['product_id'] = $product->id;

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

        $validated = $request->validated();

        $blocker = DB::transaction(function () use ($variant, $validated, $product): ?string {
            $locked = ProductVariant::query()->lockForUpdate()->findOrFail($variant->id);

            // El request ya lo revisó, pero sin bloqueo: un lote, una OP o una cotización que se crean a la vez apuntan a esta
            // fila (clave foránea) y esperan este bloqueo, así que lo que llegó antes se ve aquí.
            if (array_key_exists('presentation_value', $validated) && $locked->contentChangeBlocked($validated['presentation_value'])) {
                throw ValidationException::withMessages([
                    'presentation_value' => __(ProductVariant::HISTORY_LOCKS_CONTENT_MESSAGE),
                ]);
            }

            if (array_key_exists('is_active', $validated) && ! $validated['is_active'] && $locked->is_active) {
                $blocker = $this->deactivationGuard->variantBlocker($locked);

                if ($blocker !== null) {
                    return $blocker;
                }
            }

            $locked->update($validated);
            $this->productionCostRecalculationService->repriceEditedVariant($product, $locked);

            return null;
        });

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
