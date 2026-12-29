<?php

declare(strict_types=1);

namespace App\Actions\Warehouses;

use App\Models\Warehouse;
use App\Services\DeactivationGuardService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Edita una bodega: no se desactiva si tiene stock, saldos disponibles u órdenes en curso
 * (docs/POLITICA_ELIMINACION.md §3.1).
 */
class UpdateWarehouseAction
{
    public function __construct(
        private readonly DeactivationGuardService $deactivationGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     *
     * @throws DomainException si no se puede desactivar, con el motivo. No se guarda nada.
     */
    public function execute(Warehouse $warehouse, array $validated): void
    {
        $deactivating = array_key_exists('is_active', $validated) && ! $validated['is_active'] && $warehouse->is_active;

        DB::transaction(function () use ($warehouse, $validated, $deactivating): void {
            // Misma serialización que en productos: CreateProductionOrderAction bloquea la bodega en modo compartido.
            if ($deactivating) {
                $blocker = $this->deactivationGuard->warehouseBlocker(Warehouse::query()->lockForUpdate()->findOrFail($warehouse->id));

                if ($blocker !== null) {
                    throw new DomainException($blocker);
                }
            }

            $warehouse->update($validated);
        });
    }
}
