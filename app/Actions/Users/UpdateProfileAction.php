<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use App\Services\Users\UserSignatureStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Guarda los datos y la firma del propio perfil. El rol y el estado no llegan hasta aquí: ProfileUpdateRequest no los valida.
 */
class UpdateProfileAction
{
    public function __construct(
        private readonly UserSignatureStore $signatures,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  Sin `signature` ni `remove_signature`: van aparte.
     */
    public function execute(User $user, array $validated, ?UploadedFile $signature, bool $removeSignature): void
    {
        $validated['phone'] = ! empty($validated['phone']) ? $validated['phone'] : null;
        $validated['job_title'] = ! empty($validated['job_title']) ? $validated['job_title'] : null;

        $this->signatures->save($user, $signature, $removeSignature, function (array $signatureAttributes) use ($user, $validated): void {
            DB::transaction(function () use ($user, $validated, $signatureAttributes): void {
                // El correo no cambia desde el perfil (D-USR1): solo llega el mismo, a lo sumo con otras mayúsculas, y no
                // hay nada que volver a verificar.
                $user->fill([...$validated, ...$signatureAttributes]);
                $user->save();
            });
        });
    }
}
