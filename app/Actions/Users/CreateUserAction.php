<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use App\Services\Users\UserSignatureStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Crea un usuario ya verificado, con su rol y el registro en la auditoría: si algo falla, no queda el usuario ni su firma.
 */
class CreateUserAction
{
    public function __construct(
        private readonly UserSignatureStore $signatures,
        private readonly AssignUserRoleAction $assignUserRole,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @param  string|null  $source  De dónde viene si no es de la pantalla (`audit.sources`).
     */
    public function execute(array $validated, ?UploadedFile $signature = null, ?string $source = null): User
    {
        $user = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => ! empty($validated['phone']) ? $validated['phone'] : null,
            'job_title' => ! empty($validated['job_title']) ? $validated['job_title'] : null,
            'password' => $validated['password'],
            'is_active' => $validated['is_active'],
        ]);

        $this->signatures->save($user, $signature, false, function (array $signatureAttributes) use ($user, $validated, $source): void {
            DB::transaction(function () use ($user, $validated, $signatureAttributes, $source): void {
                $user->fill($signatureAttributes);
                // No es asignable en masa: junto con los demás se descartaría sin avisar.
                $user->forceFill(['email_verified_at' => now()])->save();

                $this->assignUserRole->execute($user, $validated['role'], $source);
            });
        });

        return $user;
    }
}
