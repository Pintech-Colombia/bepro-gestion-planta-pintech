<?php

declare(strict_types=1);

namespace App\Http\Controllers\Production;

use App\Actions\Production\AddLineAdjustmentAction;
use App\Actions\Production\RemoveLineAdjustmentAction;
use App\Concerns\RejectsStaleOrderWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Production\StoreLineAdjustmentRequest;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderLineAdjustment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class LineAdjustmentController extends Controller
{
    use RejectsStaleOrderWrites;

    public function __construct(
        private readonly AddLineAdjustmentAction $addLineAdjustment,
        private readonly RemoveLineAdjustmentAction $removeLineAdjustment,
    ) {}

    /**
     * Registrar un ajuste de línea en una orden de producción.
     */
    public function store(StoreLineAdjustmentRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        try {
            $this->addLineAdjustment->execute($productionOrder, $request->validated(), $request->user());
        } catch (\DomainException $exception) {
            return $this->staleOrderResponse($exception);
        }

        Inertia::flash('success', 'Ajuste de línea registrado.');

        return redirect()->route('production-orders.show', $productionOrder);
    }

    /**
     * Eliminar un ajuste de línea (solo si la orden no está cerrada).
     */
    public function destroy(Request $request, ProductionOrder $productionOrder, ProductionOrderLineAdjustment $adjustment): RedirectResponse
    {
        $this->authorize('updateOperationalData', $productionOrder);

        if ((int) $adjustment->production_order_id !== $productionOrder->id) {
            abort(404);
        }

        try {
            $this->removeLineAdjustment->execute($productionOrder, $adjustment, $request->user());
        } catch (\DomainException $exception) {
            return $this->staleOrderResponse($exception);
        }

        Inertia::flash('success', 'Ajuste de línea eliminado.');

        return redirect()->route('production-orders.show', $productionOrder);
    }
}
