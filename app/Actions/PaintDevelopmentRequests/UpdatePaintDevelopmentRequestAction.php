<?php

declare(strict_types=1);

namespace App\Actions\PaintDevelopmentRequests;

use App\Enums\PaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use App\Services\PaintDevelopmentRequests\PaintDevelopmentRequestAttributes;
use App\Services\PaintDevelopmentRequests\PaintDevelopmentRequestSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edita un borrador y, con «Guardar y enviar», lo envía. Todo o nada: si no se puede enviar, no queda lo editado.
 */
class UpdatePaintDevelopmentRequestAction
{
    public function __construct(
        private readonly PaintDevelopmentRequestAttributes $attributes,
        private readonly PaintDevelopmentRequestSender $sender,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PaintDevelopmentRequest $paintRequest, array $data, bool $draft = true): PaintDevelopmentRequest
    {
        return DB::transaction(function () use ($paintRequest, $data, $draft): PaintDevelopmentRequest {
            $locked = PaintDevelopmentRequest::query()
                ->where('id', $paintRequest->id)
                ->lockForUpdate()
                ->first();

            if ($locked?->status !== PaintDevelopmentRequestStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => __('Solo se pueden editar solicitudes en borrador.'),
                ]);
            }

            // Sobre la copia bloqueada: la del controlador se leyó antes de esperar el bloqueo, y con ella dos ediciones
            // simultáneas dejaban una solicitud con campos de una y de la otra.
            $locked->update($this->attributes->fromData($data));

            if (! $draft) {
                $this->sender->send($locked);
            }

            return $locked->fresh(['creator']);
        });
    }
}
