<?php

declare(strict_types=1);

namespace App\Actions\RawMaterials;

use App\Models\RawMaterial;
use App\Services\Alerts\AlertService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Reactiva una materia prima y vuelve a revisar su alerta de stock bajo, que se cerró al desactivarla.
 */
class ReactivateRawMaterialAction
{
    public function __construct(
        private readonly AlertService $alertService,
    ) {}

    /**
     * @throws DomainException si ya está activa.
     */
    public function execute(RawMaterial $rawMaterial): void
    {
        DB::transaction(function () use ($rawMaterial): void {
            // Con la fila bloqueada: otra persona pudo reactivarla después de que la petición la leyó.
            $lockedRawMaterial = RawMaterial::query()->lockForUpdate()->findOrFail($rawMaterial->id);

            if ($lockedRawMaterial->is_active) {
                throw new DomainException(__('La materia prima ya se encuentra activa.'));
            }

            $lockedRawMaterial->update(['is_active' => true]);
            $this->alertService->evaluateLowStock((int) $lockedRawMaterial->id);
        });
    }
}
