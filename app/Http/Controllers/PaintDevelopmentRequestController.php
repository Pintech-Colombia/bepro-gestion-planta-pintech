<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\PaintDevelopmentRequests\CreatePaintDevelopmentRequestAction;
use App\Actions\PaintDevelopmentRequests\SubmitPaintDevelopmentRequestAction;
use App\Actions\PaintDevelopmentRequests\UpdatePaintDevelopmentRequestAction;
use App\Actions\PaintDevelopmentRequests\UpdatePaintDevelopmentRequestStatusAction;
use App\Enums\PaintDevelopmentRequestStatus;
use App\Enums\Permission;
use App\Filters\PaintDevelopmentRequestFilter;
use App\Http\Requests\PaintDevelopmentRequests\IndexPaintDevelopmentRequestRequest;
use App\Http\Requests\PaintDevelopmentRequests\StorePaintDevelopmentRequest;
use App\Http\Requests\PaintDevelopmentRequests\UpdatePaintDevelopmentRequest;
use App\Http\Requests\PaintDevelopmentRequests\UpdatePaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use App\Services\TimezoneService;
use App\Support\EnumOptions;
use App\Support\ImageDataUri;
use App\Support\PaintDevelopmentOptions;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PaintDevelopmentRequestController extends Controller
{
    public function __construct(
        private readonly CreatePaintDevelopmentRequestAction $createRequest,
        private readonly UpdatePaintDevelopmentRequestAction $updateRequest,
        private readonly SubmitPaintDevelopmentRequestAction $submitRequest,
        private readonly UpdatePaintDevelopmentRequestStatusAction $updateRequestStatus,
        private readonly TimezoneService $timezoneService,
    ) {}

    public function index(IndexPaintDevelopmentRequestRequest $request): Response
    {
        $user = $request->user();
        $canViewAll = $user?->can(Permission::PaintDevelopmentRequestsViewAll->value) ?? false;

        $requests = (new PaintDevelopmentRequestFilter($request))
            ->apply(PaintDevelopmentRequest::query())
            ->visibleTo($user)
            ->with(['creator'])
            // `latest('id')` desempata: sin él la paginación puede repetir o saltarse registros.
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->onEachSide(1)
            ->withQueryString()
            ->through(fn (PaintDevelopmentRequest $paintRequest) => [
                'id' => $paintRequest->id,
                'request_number' => $paintRequest->request_number,
                'client_name' => $paintRequest->client_name,
                'creator' => $canViewAll && $paintRequest->creator ? [
                    'name' => $paintRequest->creator->name,
                ] : null,
                'status' => $paintRequest->status->value,
                'project_name' => $paintRequest->project_name,
                'sample_due_date' => $paintRequest->sample_due_date?->toDateString(),
                'city' => $paintRequest->city,
                'created_at' => $paintRequest->created_at?->toIso8601String(),
                // La política ya exige borrador, `paint_development_requests.edit` y acceso a la solicitud.
                'can' => [
                    'update' => $user?->can('update', $paintRequest) ?? false,
                ],
            ]);

        return Inertia::render('PaintDevelopmentRequests/Index', [
            'requests' => $requests,
            'filters' => $request->validated(),
            'statusOptions' => EnumOptions::for(PaintDevelopmentRequestStatus::cases()),
            'can' => [
                'create' => $user?->can('create', PaintDevelopmentRequest::class) ?? false,
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', PaintDevelopmentRequest::class);

        return Inertia::render('PaintDevelopmentRequests/Create', [
            // «Guardar y enviar» solo con el permiso de enviar; sin él, se guarda en borrador.
            'canSubmit' => $request->user()?->can(Permission::PaintDevelopmentRequestsSubmit->value) ?? false,
            'options' => PaintDevelopmentOptions::forFrontend(),
        ]);
    }

    public function store(StorePaintDevelopmentRequest $request): RedirectResponse
    {
        $paintRequest = $this->createRequest->execute(
            $request->validated(),
            $request->user(),
            $request->boolean('_draft', true),
        );

        $message = $paintRequest->status === PaintDevelopmentRequestStatus::Submitted
            ? __('Solicitud enviada para revisión.')
            : __('Solicitud de desarrollo guardada en borrador.');

        Inertia::flash('success', $message);

        return redirect()->route('paint-development-requests.show', $paintRequest);
    }

    public function show(Request $request, PaintDevelopmentRequest $paintDevelopmentRequest): Response
    {
        $this->authorize('view', $paintDevelopmentRequest);

        $paintDevelopmentRequest->load(['creator', 'reviewer']);

        $canSubmit = $request->user()?->can('submit', $paintDevelopmentRequest) ?? false;

        return Inertia::render('PaintDevelopmentRequests/Show', [
            'request' => $this->buildRequestData($paintDevelopmentRequest),
            'can' => [
                'update' => $request->user()?->can('update', $paintDevelopmentRequest) ?? false,
                'exportPdf' => $request->user()?->can('exportPdf', $paintDevelopmentRequest) ?? false,
                'updateStatus' => $request->user()?->can('updateStatus', $paintDevelopmentRequest) ?? false,
                'submit' => $canSubmit,
            ],
            // «Enviada» solo se ofrece a quien puede enviar: el servidor la rechaza a los demás.
            'nextStatusOptions' => EnumOptions::for(array_values(array_filter(
                $paintDevelopmentRequest->status->nextTransitions(),
                fn (PaintDevelopmentRequestStatus $status): bool => $canSubmit || $status !== PaintDevelopmentRequestStatus::Submitted,
            ))),
            'options' => PaintDevelopmentOptions::forFrontend(),
        ]);
    }

    public function edit(Request $request, PaintDevelopmentRequest $paintDevelopmentRequest): Response
    {
        $this->authorize('update', $paintDevelopmentRequest);

        $paintDevelopmentRequest->load(['creator']);

        return Inertia::render('PaintDevelopmentRequests/Edit', [
            'request' => $this->buildRequestData($paintDevelopmentRequest),
            'canSubmit' => $request->user()?->can('submit', $paintDevelopmentRequest) ?? false,
            'options' => PaintDevelopmentOptions::forFrontend(),
        ]);
    }

    public function update(
        UpdatePaintDevelopmentRequest $request,
        PaintDevelopmentRequest $paintDevelopmentRequest
    ): RedirectResponse {
        $this->updateRequest->execute(
            $paintDevelopmentRequest,
            $request->validated(),
            $request->boolean('_draft', true),
        );

        $message = $paintDevelopmentRequest->fresh()->status === PaintDevelopmentRequestStatus::Submitted
            ? __('Solicitud enviada para revisión.')
            : __('Solicitud de desarrollo actualizada.');

        Inertia::flash('success', $message);

        return redirect()->route('paint-development-requests.show', $paintDevelopmentRequest);
    }

    public function submit(PaintDevelopmentRequest $paintDevelopmentRequest): RedirectResponse
    {
        $this->authorize('submit', $paintDevelopmentRequest);

        $this->submitRequest->execute($paintDevelopmentRequest);

        Inertia::flash('success', __('Solicitud enviada para revisión.'));

        return redirect()->route('paint-development-requests.show', $paintDevelopmentRequest);
    }

    public function updateStatus(
        UpdatePaintDevelopmentRequestStatus $request,
        PaintDevelopmentRequest $paintDevelopmentRequest
    ): RedirectResponse {
        $this->updateRequestStatus->execute($paintDevelopmentRequest, $request->validated(), $request->user());

        Inertia::flash('success', __('Estado de la solicitud actualizado.'));

        return redirect()->route('paint-development-requests.show', $paintDevelopmentRequest);
    }

    public function exportPdf(PaintDevelopmentRequest $paintDevelopmentRequest): \Illuminate\Http\Response
    {
        $this->authorize('exportPdf', $paintDevelopmentRequest);

        $paintDevelopmentRequest->load(['creator', 'reviewer']);
        $filename = 'SDR-'.($paintDevelopmentRequest->request_number).'.pdf';

        $requestData = $this->buildRequestData($paintDevelopmentRequest);
        $pdfRequestData = [
            ...$requestData,
            // La pantalla lee la etiqueta de la prop compartida `enums`; el PDF no la tiene.
            'status_label' => $paintDevelopmentRequest->status->label(),
            'created_at' => $this->timezoneService->formatPlantDateTime($paintDevelopmentRequest->created_at),
            'sample_due_date' => $paintDevelopmentRequest->sample_due_date?->format('d/m/Y'),
            'reviewed_at' => $paintDevelopmentRequest->reviewed_at
                ? $this->timezoneService->formatPlantDateTime($paintDevelopmentRequest->reviewed_at)
                : null,
        ];

        $logoBase64 = ImageDataUri::fromFile(public_path('images/logo-pintech-pdf.png'));

        /** @var \Barryvdh\DomPDF\PDF $pdf */
        $pdf = Pdf::loadView('pdf.paint-development-request', [
            'request' => $pdfRequestData,
            'logoBase64' => $logoBase64,
            'generatedAt' => $this->timezoneService->formatPlantDateTime(now()),
        ]);

        $pdf->setPaper('letter');

        return $pdf->stream($filename);
    }

    private function buildRequestData(PaintDevelopmentRequest $request): array
    {
        return [
            'id' => $request->id,
            'request_number' => $request->request_number,
            'client_name' => $request->client_name,
            'project_name' => $request->project_name,
            'responsible' => $request->responsible,
            'city' => $request->city,
            'sample_due_date' => $request->sample_due_date?->format('Y-m-d'),
            'current_product' => $request->current_product,
            'context_payload' => $request->context_payload ?? [],
            'performance_payload' => $request->performance_payload ?? [],
            'application_payload' => $request->application_payload ?? [],
            'specifications_payload' => $request->specifications_payload ?? [],
            'schema_version' => $request->schema_version,
            'status' => $request->status->value,
            'review_notes' => $request->review_notes,
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'reviewer' => $request->reviewer ? [
                'name' => $request->reviewer->name,
            ] : null,
            'created_at' => $request->created_at?->toIso8601String(),
            'creator' => $request->creator ? [
                'name' => $request->creator->name,
                'email' => $request->creator->email,
            ] : null,
        ];
    }
}
