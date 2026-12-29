<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Enums\SystemRole;
use App\Models\User;
use App\Services\Roles\AssignableRoleService;
use Illuminate\Support\Facades\DB;

/**
 * El rol de un usuario y su registro en la auditoría, en la misma transacción: un cambio de acceso nunca queda sin rastro.
 * Un rol por usuario (docs/MATRIZ_RBAC.md §0): el nuevo reemplaza al anterior.
 */
class AssignUserRoleAction
{
    public function __construct(
        private readonly AssignableRoleService $assignableRoles,
    ) {}

    /**
     * @param  string|null  $source  De dónde viene si no es de la pantalla (`audit.sources`).
     */
    public function execute(User $user, string $role, ?string $source = null): void
    {
        DB::transaction(function () use ($user, $role, $source): void {
            // Primero el rol y luego el usuario, siempre en ese orden, para que dos cambios no se bloqueen entre sí.
            $this->assignableRoles->lock($role);
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            // Con el usuario bloqueado: es el rol que de verdad se reemplaza, no el que se leyó al abrir el formulario.
            $oldRole = $user->roles()->value('name');

            if ($oldRole === $role) {
                return;
            }

            $user->syncRoles([$role]);

            activity('security')
                ->performedOn($user)
                ->event('role_changed')
                ->withProperties([
                    'old_role' => $oldRole,
                    'new_role' => $role,
                    'source' => $source,
                ])
                ->log($this->description($user, $oldRole, $role, $source));
        }, attempts: 3);
    }

    private function description(User $user, ?string $oldRole, string $role, ?string $source): string
    {
        if ($user->wasRecentlyCreated) {
            return 'Usuario creado '.($source === 'console' ? 'por consola ' : '').'con el rol '.SystemRole::labelFor($role);
        }

        return 'Rol de usuario modificado de '.SystemRole::labelFor($oldRole).' a '.SystemRole::labelFor($role);
    }
}
