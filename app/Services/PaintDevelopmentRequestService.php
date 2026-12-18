<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\PaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaintDevelopmentRequestService
{
    public function __construct(
        private readonly AlertService $alertService,
        private readonly TimezoneService $timezone,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $user, bool $draft = true): PaintDevelopmentRequest
    {
        return DB::transaction(function () use ($data, $user, $draft): PaintDevelopmentRequest {
            $request = new PaintDevelopmentRequest([
                'status' => PaintDevelopmentRequestStatus::Draft,
                ...$this->fillData($data),
                'schema_version' => 1,
                'created_by' => $user->id,
            ]);
            $request->request_number = $this->generateRequestNumber();
            $request->save();

            if (! $draft) {
                $request = $this->submit($request);
            }

            return $request->load(['creator']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(PaintDevelopmentRequest $paintRequest, array $data, bool $draft = true): PaintDevelopmentRequest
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
            $locked->update($this->fillData($data));

            if (! $draft) {
                $this->sendToReview($locked);
            }

            return $locked->fresh(['creator']);
        });
    }

    public function submit(PaintDevelopmentRequest $paintRequest): PaintDevelopmentRequest
    {
        return DB::transaction(function () use ($paintRequest): PaintDevelopmentRequest {
            $locked = PaintDevelopmentRequest::query()
                ->where('id', $paintRequest->id)
                ->lockForUpdate()
                ->first();

            if ($locked?->status !== PaintDevelopmentRequestStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => __('Solo se pueden enviar solicitudes en borrador.'),
                ]);
            }

            $this->sendToReview($locked);

            return $locked->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateStatus(PaintDevelopmentRequest $paintRequest, array $data): PaintDevelopmentRequest
    {
        return DB::transaction(function () use ($paintRequest, $data): PaintDevelopmentRequest {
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
                $this->sendToReview($locked, dateErrorKey: 'status');

                return $locked->fresh();
            }

            $updateData = ['status' => $newStatus];

            if ($newStatus === PaintDevelopmentRequestStatus::InReview
                || $newStatus === PaintDevelopmentRequestStatus::Approved
                || $newStatus === PaintDevelopmentRequestStatus::Rejected
            ) {
                $updateData['reviewed_by'] = auth()->id();
                $updateData['reviewed_at'] = now();
                $updateData['review_notes'] = $data['review_notes'] ?? null;
            }

            $locked->update($updateData);

            // La alerta «Nueva solicitud» avisaba que había algo por atender: al salir de «Enviada» ya se atendió.
            if ($currentStatus === PaintDevelopmentRequestStatus::Submitted) {
                $this->alertService->resolvePaintDevelopmentAlerts($locked->id, auth()->id());
            }

            return $locked->fresh();
        });
    }

    /**
     * Pasa a «Enviada» un borrador ya bloqueado por quien llama, y avisa a I+D. La única forma de enviar una solicitud.
     */
    private function sendToReview(PaintDevelopmentRequest $locked, string $dateErrorKey = 'sample_due_date'): void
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

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fillData(array $data): array
    {
        return [
            'client_name' => $data['client_name'],
            'project_name' => $data['project_name'],
            'responsible' => $data['responsible'],
            'city' => $data['city'],
            'sample_due_date' => $data['sample_due_date'],
            'current_product' => $data['current_product'] ?? null,
            'context_payload' => $data['context_payload'] ?? [],
            'performance_payload' => $data['performance_payload'] ?? [],
            'application_payload' => $data['application_payload'] ?? [],
            'specifications_payload' => $data['specifications_payload'] ?? [],
        ];
    }

    private function generateRequestNumber(): int
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(801340)');
        }

        $lastNumber = PaintDevelopmentRequest::query()->max('request_number');

        return $lastNumber !== null
            ? (int) $lastNumber + 1
            : 1;
    }
}
