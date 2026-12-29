<?php

declare(strict_types=1);

namespace App\Actions\PaintDevelopmentRequests;

use App\Enums\PaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use App\Models\User;
use App\Services\Alerts\AlertService;
use App\Services\PaintDevelopmentRequests\PaintDevelopmentRequestSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdatePaintDevelopmentRequestStatusAction
{
    public function __construct(
        private readonly PaintDevelopmentRequestSender $sender,
        private readonly AlertService $alertService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PaintDevelopmentRequest $paintRequest, array $data, User $user): PaintDevelopmentRequest
    {
        return DB::transaction(function () use ($paintRequest, $data, $user): PaintDevelopmentRequest {
            $locked = PaintDevelopmentRequest::query()
                ->where('id', $paintRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Ya validado por el Form Request contra las transiciones del estado que vio el usuario.
            $newStatus = PaintDevelopmentRequestStatus::from($data['status']);

            $currentStatus = $locked->status;

            if (! $currentStatus->canTransitionTo($newStatus)) {
                throw ValidationException::withMessages([
                    'status' => __(
                        'No se puede transicionar de :from a :to.',
                        [
                            // El estado bloqueado, el mismo que decidió la transición.
                            'from' => $currentStatus->label(),
                            'to' => $newStatus->label(),
                        ]
                    ),
                ]);
            }

            // Enviar un borrador es lo mismo desde aquí que con el botón «Enviar». El error va en el campo de esta ventana.
            if ($newStatus === PaintDevelopmentRequestStatus::Submitted) {
                $this->sender->send($locked, dateErrorKey: 'status');

                return $locked->fresh();
            }

            $updateData = ['status' => $newStatus];

            if ($newStatus === PaintDevelopmentRequestStatus::InReview
                || $newStatus === PaintDevelopmentRequestStatus::Approved
                || $newStatus === PaintDevelopmentRequestStatus::Rejected
            ) {
                $updateData['reviewed_by'] = $user->id;
                $updateData['reviewed_at'] = now();
                $updateData['review_notes'] = $data['review_notes'] ?? null;
            }

            $locked->update($updateData);

            // La alerta «Nueva solicitud» avisaba que había algo por atender: al salir de «Enviada» ya se atendió.
            if ($currentStatus === PaintDevelopmentRequestStatus::Submitted) {
                $this->alertService->resolvePaintDevelopmentAlerts($locked->id, $user->id);
            }

            return $locked->fresh();
        });
    }
}
