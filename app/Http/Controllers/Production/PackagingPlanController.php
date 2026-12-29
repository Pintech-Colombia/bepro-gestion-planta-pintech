<?php

declare(strict_types=1);

namespace App\Http\Controllers\Production;

use App\Actions\Production\AddPackagingPlanAction;
use App\Actions\Production\RemovePackagingPlanAction;
use App\Concerns\RejectsStaleOrderWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Production\StorePackagingPlanRequest;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderPackagingPlan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PackagingPlanController extends Controller
{
    use RejectsStaleOrderWrites;

    public function __construct(
        private readonly AddPackagingPlanAction $addPackagingPlan,
        private readonly RemovePackagingPlanAction $removePackagingPlan,
    ) {}

    /**
     * Agregar un plan de envasado a una orden de producción.
     */
    public function store(StorePackagingPlanRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        try {
            $this->addPackagingPlan->execute($productionOrder, $request->validated(), $request->user());
        } catch (\DomainException $exception) {
            return $this->staleOrderResponse($exception);
        }

        Inertia::flash('success', 'Plan de envasado agregado.');

        return redirect()->route('production-orders.show', $productionOrder);
    }

    /**
     * Eliminar un plan de envasado (solo si la orden no está cerrada).
     */
    public function destroy(Request $request, ProductionOrder $productionOrder, ProductionOrderPackagingPlan $plan): RedirectResponse
    {
        $this->authorize('updateOperationalData', $productionOrder);

        if ((int) $plan->production_order_id !== $productionOrder->id) {
            abort(404);
        }

        try {
            $this->removePackagingPlan->execute($productionOrder, $plan, $request->user());
        } catch (\DomainException $exception) {
            return $this->staleOrderResponse($exception);
        }

        Inertia::flash('success', 'Plan de envasado eliminado.');

        return redirect()->route('production-orders.show', $productionOrder);
    }
}
