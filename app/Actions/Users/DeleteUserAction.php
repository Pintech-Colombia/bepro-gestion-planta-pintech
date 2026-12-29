<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Models\User;
use App\Services\Users\LastSuperAdminGuard;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Elimina un usuario que nunca hizo nada en el sistema (docs/POLITICA_ELIMINACION.md §4). Su firma se borra con él, cuando
 * el borrado se confirma (User::booted).
 */
class DeleteUserAction
{
    public function __construct(
        private readonly LastSuperAdminGuard $lastSuperAdmin,
        private readonly DeleteUnusedRecordAction $deleteUnused,
    ) {}

    /**
     * @return bool `false` si tiene registros asociados (se ofrece desactivarlo).
     *
     * @throws DomainException si es uno mismo, si tiene actividad o si es el único SuperAdmin activo, con el motivo.
     */
    public function execute(User $user, User $actor): bool
    {
        if ($user->id === $actor->id) {
            throw new DomainException('No puedes eliminar tu propia cuenta.');
        }

        // La autoría en la auditoría no tiene clave foránea; el resto del historial lo protegen las claves foráneas.
        if ($user->hasActivity()) {
            throw new DomainException('No se puede eliminar el usuario porque tiene actividad registrada en el sistema. Desactiva su cuenta en su lugar.');
        }

        return DB::transaction(function () use ($user): bool {
            // Mismo bloqueo que UpdateUserAction: dos SuperAdmins que se eliminan o desactivan a la vez no pueden dejar el
            // sistema sin ninguno activo.
            if ($user->isSuperAdmin() && $user->is_active) {
                $this->lastSuperAdmin->lockAndRequireAnother($user, 'No se puede eliminar al único super administrador activo del sistema.');
            }

            return $this->deleteUnused->execute($user);
        });
    }
}
