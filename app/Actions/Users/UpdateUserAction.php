<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Enums\SystemRole;
use App\Models\User;
use App\Services\Users\LastSuperAdminGuard;
use App\Services\Users\UserSignatureStore;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Edita un usuario, su rol y su firma, todo o nada. Nadie se desactiva ni se cambia el rol a sí mismo, y siempre queda un
 * SuperAdmin activo.
 *
 * Quién puede cambiar el rol lo decide el controlador antes de llamarla.
 */
class UpdateUserAction
{
    public function __construct(
        private readonly UserSignatureStore $signatures,
        private readonly LastSuperAdminGuard $lastSuperAdmin,
        private readonly AssignUserRoleAction $assignUserRole,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     *
     * @throws DomainException si no se puede, con el motivo.
     */
    public function execute(User $user, array $validated, User $actor, ?UploadedFile $signature, bool $removeSignature): void
    {
        $roleChanged = $validated['role'] !== $user->roles->first()?->name;

        if ($user->id === $actor->id) {
            if (! $validated['is_active']) {
                throw new DomainException('No puedes desactivar tu propia cuenta de usuario.');
            }

            if ($roleChanged) {
                throw new DomainException('No puedes cambiar tu propio rol.');
            }
        }

        $losesSuperAdmin = $user->isSuperAdmin()
            && (! $validated['is_active'] || $validated['role'] !== SystemRole::SuperAdmin->value);

        $this->signatures->save($user, $signature, $removeSignature, function (array $signatureAttributes) use ($user, $validated, $roleChanged, $losesSuperAdmin): void {
            DB::transaction(function () use ($user, $validated, $signatureAttributes, $roleChanged, $losesSuperAdmin): void {
                if ($losesSuperAdmin) {
                    $this->lastSuperAdmin->lockAndRequireAnother($user, 'No se puede desactivar o degradar al único super administrador activo del sistema.');
                }

                // Antes de guardar el usuario: los roles se bloquean primero (AssignUserRoleAction).
                if ($roleChanged) {
                    $this->assignUserRole->execute($user, $validated['role']);
                }

                $user->update([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'phone' => ! empty($validated['phone']) ? $validated['phone'] : null,
                    'job_title' => ! empty($validated['job_title']) ? $validated['job_title'] : null,
                    'is_active' => $validated['is_active'],
                    ...$signatureAttributes,
                ]);
            });
        });
    }
}
