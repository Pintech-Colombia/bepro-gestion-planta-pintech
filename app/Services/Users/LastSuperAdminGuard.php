<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\SystemRole;
use App\Models\User;
use App\Services\Roles\AssignableRoleService;
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Siempre debe quedar al menos un SuperAdmin activo, o nadie podría recuperar el acceso (docs/MATRIZ_RBAC.md §4). Es la
 * única regla ligada a un rol: los demás usuarios se protegen por permisos (UserPolicy). La usan editar y eliminar.
 */
class LastSuperAdminGuard
{
    public function __construct(
        private readonly AssignableRoleService $assignableRoles,
    ) {}

    /**
     * Bloquear el rol serializa las degradaciones simultáneas: sin esto, dos SuperAdmins que se desactivan o eliminan a la
     * vez verían al otro todavía activo y no quedaría ninguno.
     *
     * @throws DomainException con el mensaje dado, si no hay otro SuperAdmin activo.
     */
    public function lockAndRequireAnother(User $user, string $deniedMessage): void
    {
        if (DB::transactionLevel() === 0) {
            // Fuera de una transacción el bloqueo se suelta en la misma consulta: no protegería nada.
            throw new LogicException('LastSuperAdminGuard::lockAndRequireAnother debe llamarse dentro de una transacción.');
        }

        $this->assignableRoles->lock(SystemRole::SuperAdmin->value);

        if (! User::superAdmins()->active()->whereKeyNot($user->id)->exists()) {
            throw new DomainException($deniedMessage);
        }
    }
}
