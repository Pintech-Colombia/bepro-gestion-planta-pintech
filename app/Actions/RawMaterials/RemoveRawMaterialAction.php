<?php

declare(strict_types=1);

namespace App\Actions\RawMaterials;

use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Models\RawMaterial;
use App\Models\User;
use App\Services\Alerts\AlertService;
use App\Services\DeactivationGuardService;
use App\Services\RawMaterials\RawMaterialUsageService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * «Eliminar» una materia prima: la borra de verdad si el usuario puede y nunca se usó; si no, la desactiva
 * (docs/POLITICA_ELIMINACION.md §3.1).
 */
class RemoveRawMaterialAction
{
    public function __construct(
        private readonly RawMaterialUsageService $usage,
        private readonly DeleteUnusedRecordAction $deleteUnused,
        private readonly DeactivationGuardService $deactivationGuard,
        private readonly AlertService $alertService,
    ) {}

    /**
     * @return bool `true` si la borró; `false` si la desactivó.
     *
     * @throws DomainException si ya estaba inactiva y no se puede borrar, o si tiene lotes con saldo, con el motivo.
     */
    public function execute(RawMaterial $rawMaterial, User $user): bool
    {
        return DB::transaction(function () use ($rawMaterial, $user): bool {
            /** @var RawMaterial $lockedRawMaterial */
            $lockedRawMaterial = RawMaterial::query()
                ->lockForUpdate()
                ->findOrFail($rawMaterial->id);

            $hasActivity = $this->usage->hasActivity($lockedRawMaterial);

            // Misma decisión que muestran el listado y el detalle. Las claves foráneas siguen de red (docs/POLITICA_ELIMINACION.md
            // §4): si aun así tiene historial, el borrado no ocurre y se desactiva.
            if ($this->usage->deletesPermanently($user, $lockedRawMaterial, $hasActivity) && $this->deleteUnused->execute($lockedRawMaterial)) {
                return true;
            }

            if (! $lockedRawMaterial->is_active) {
                throw new DomainException($hasActivity
                    ? __('La materia prima tiene historial: no se puede eliminar y ya se encuentra inactiva.')
                    : __('La materia prima ya se encuentra inactiva.'));
            }

            $blocker = $this->deactivationGuard->rawMaterialBlocker($lockedRawMaterial);

            if ($blocker !== null) {
                throw new DomainException($blocker);
            }

            $lockedRawMaterial->update(['is_active' => false]);
            // Inactiva y sin saldo no tendrá otro movimiento que cierre su alerta de stock bajo.
            $this->alertService->evaluateLowStock((int) $lockedRawMaterial->id);

            return false;
        }, attempts: 3);
    }
}
