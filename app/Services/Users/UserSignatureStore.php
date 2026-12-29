<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Models\User;
use App\Services\SignatureOptimizerService;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * El archivo de la firma sigue lo que pase con el usuario: si no se puede guardar, el nuevo se borra y el anterior queda;
 * si se guarda, el anterior se borra después. La usan crear, editar y el perfil propio.
 *
 * No abre transacción: la abre la Action, dentro de la función que guarda.
 */
class UserSignatureStore
{
    public function __construct(
        private readonly SignatureOptimizerService $optimizer,
    ) {}

    /**
     * @param  bool  $remove  Se pidió quitar la firma. Con un archivo nuevo no cuenta: se reemplaza.
     * @param  Closure(array{signature_path?: string|null}): void  $save  Guarda el usuario con los atributos de la firma,
     *                                                                    vacíos si no cambia.
     */
    public function save(User $user, ?UploadedFile $signature, bool $remove, Closure $save): void
    {
        $oldSignatureToDelete = null;
        $newSignaturePath = null;
        $attributes = [];

        if ($signature !== null) {
            $newSignaturePath = $this->optimizer->optimizeAndStore($signature);
            $oldSignatureToDelete = $user->signature_path;
            $attributes['signature_path'] = $newSignaturePath;
        } elseif ($remove) {
            $oldSignatureToDelete = $user->signature_path;
            $attributes['signature_path'] = null;
        }

        try {
            $save($attributes);
        } catch (\Throwable $e) {
            if ($newSignaturePath) {
                Storage::disk(User::SIGNATURE_DISK)->delete($newSignaturePath);
            }

            throw $e;
        }

        if ($oldSignatureToDelete) {
            Storage::disk(User::SIGNATURE_DISK)->delete($oldSignatureToDelete);
        }
    }
}
