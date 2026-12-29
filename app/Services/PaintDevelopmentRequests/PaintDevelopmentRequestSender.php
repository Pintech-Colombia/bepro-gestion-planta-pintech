<?php

declare(strict_types=1);

namespace App\Services\PaintDevelopmentRequests;

use App\Enums\AlertSeverity;
use App\Enums\PaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use App\Services\Alerts\AlertService;
use App\Services\TimezoneService;
use Illuminate\Validation\ValidationException;

/**
 * La única forma de enviar una solicitud. La usan editar, enviar y cambiar el estado; crear envía con
 * `SubmitPaintDevelopmentRequestAction`.
 */
class PaintDevelopmentRequestSender
{
    public function __construct(
        private readonly AlertService $alertService,
        private readonly TimezoneService $timezone,
    ) {}

    /**
     * Pasa a «Enviada» un borrador ya bloqueado por quien llama, y avisa a I+D. Ni abre la transacción ni la exige: es una
     * parte de algo mayor, y la transacción y el bloqueo son de quien llama.
     *
     * @throws ValidationException en `$dateErrorKey`, si la fecha de muestra ya pasó.
     */
    public function send(PaintDevelopmentRequest $locked, string $dateErrorKey = 'sample_due_date'): void
    {
        // I+D no debe recibir un compromiso que ya venció: un borrador olvidado pudo quedar con la fecha pasada (D-PDR2).
        $sampleDueDate = $locked->sample_due_date?->toDateString();

        if ($sampleDueDate !== null && $sampleDueDate < $this->timezone->todayInPlant()) {
            throw ValidationException::withMessages([
                $dateErrorKey => __('La fecha de entrega de muestra ya pasó; actualízala antes de enviar.'),
            ]);
        }

        $locked->update(['status' => PaintDevelopmentRequestStatus::Submitted]);

        $this->alertService->createPaintDevelopmentAlert(
            requestId: $locked->id,
            severity: AlertSeverity::Medium,
            message: sprintf(
                'Nueva solicitud de desarrollo %s — %s',
                $locked->request_number,
                $locked->client_name,
            ),
        );
    }
}
