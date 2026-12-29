<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Quotations\ConvertQuotationToOrderAction;
use App\Actions\Quotations\CreateQuotationAction;
use App\Actions\Quotations\UpdateQuotationAction;
use App\Actions\Quotations\UpdateQuotationStatusAction;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\QuotationItemType;
use App\Enums\QuotationStatus;
use App\Enums\QuotationValidity;
use App\Enums\SalesOrderPriority;
use App\Filters\QuotationFilter;
use App\Http\Requests\Quotations\ConvertQuotationToOrderRequest;
use App\Http\Requests\Quotations\IndexQuotationRequest;
use App\Http\Requests\Quotations\PreviewQuotationPricingRequest;
use App\Http\Requests\Quotations\StoreQuotationRequest;
use App\Http\Requests\Quotations\UpdateQuotationRequest;
use App\Http\Requests\Quotations\UpdateQuotationStatusRequest;
use App\Models\Client;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Quotations\QuotationLineBuilder;
use App\Services\Quotations\QuotationPdfRenderer;
use App\Services\Quotations\QuotationProductCatalog;
use App\Support\EnumOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class QuotationController extends Controller
{
    public function __construct(
        private readonly CreateQuotationAction $createQuotation,
        private readonly UpdateQuotationAction $updateQuotation,
        private readonly UpdateQuotationStatusAction $updateQuotationStatus,
        private readonly ConvertQuotationToOrderAction $convertQuotationToOrder,
        private readonly QuotationLineBuilder $lineBuilder,
        private readonly QuotationProductCatalog $productCatalog,
        private readonly QuotationPdfRenderer $quotationPdfRenderer,
    ) {}

    public function index(IndexQuotationRequest $request): Response
    {
        $user = $request->user();
        $fullVisibility = $user?->can(Permission::QuotationsViewAll->value) ?? false;

        $quotations = (new QuotationFilter($request))
            ->apply(Quotation::query())
            ->visibleTo($user)
            ->with(['client', 'creator'])
            ->withCount('items')
            // `latest('id')` desempata: sin él la paginación puede repetir o saltarse registros.
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->onEachSide(1)
            ->withQueryString()
            ->through(fn (Quotation $quotation) => [
                'id' => $quotation->id,
                'quotation_number' => $quotation->quotation_number,
                'client' => [
                    'id' => $quotation->client_id,
                    'business_name' => $quotation->client_business_name ?? $quotation->client?->business_name,
                ],
                'creator' => $fullVisibility && $quotation->creator ? [
                    'name' => $quotation->creator->name,
                ] : null,
                'status' => $quotation->status->value,
                'quotation_date' => $quotation->quotation_date?->toDateString(),
                'total' => (float) $quotation->total,
                'items_count' => $quotation->items_count,
                'created_at' => $quotation->created_at?->toIso8601String(),
                // La política ya exige borrador, `quotations.edit` y acceso a la cotización.
                'can' => [
                    'update' => $user?->can('update', $quotation) ?? false,
                ],
            ]);

        return Inertia::render('Quotations/Index', [
            'quotations' => $quotations,
            'filters' => $request->validated(),
            'can' => [
                'create' => $user?->can('create', Quotation::class) ?? false,
                'filter_by_creator' => $fullVisibility ?? false,
            ],
            'creatorOptions' => $fullVisibility
                ? User::query()->select('id', 'name')->whereHas('quotations')->orderBy('name')->get()
                : [],
            'statusOptions' => EnumOptions::for(QuotationStatus::cases()),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', Quotation::class);

        return Inertia::render('Quotations/Create', [
            'clients' => $this->clientOptions(),
            'can' => [
                // «Nuevo cliente» sin salir de la cotización (`clients.quick-store`).
                'createClient' => $request->user()?->can('create', Client::class) ?? false,
            ],
            'products' => $this->productCatalog->catalogProducts(),
            'validityDaysOptions' => EnumOptions::for(QuotationValidity::cases()),
            'paymentMethodOptions' => EnumOptions::for(PaymentMethod::cases()),
            'itemTypeOptions' => EnumOptions::for(QuotationItemType::cases()),
        ]);
    }

    public function store(StoreQuotationRequest $request): RedirectResponse
    {
        $quotation = $this->createQuotation->execute(
            $request->validated(),
            $request->user()
        );

        Inertia::flash('success', __('Cotización creada con éxito.'));

        return redirect()->route('quotations.show', $quotation);
    }

    public function show(Request $request, Quotation $quotation): Response
    {
        $this->authorize('view', $quotation);

        $quotation->load(['client', 'creator', 'items.product', 'items.productVariant', 'salesOrder']);

        $salesOrder = $quotation->salesOrder;

        return Inertia::render('Quotations/Show', [
            'quotation' => $this->buildQuotationData($quotation),
            'can' => [
                'update' => $request->user()?->can('update', $quotation) ?? false,
                'exportPdf' => $request->user()?->can('exportPdf', $quotation) ?? false,
                'updateStatus' => $request->user()?->can('updateStatus', $quotation) ?? false,
                'convertToOrder' => $request->user()?->can('convertToOrder', $quotation) ?? false,
                'viewSalesOrder' => $salesOrder !== null && ($request->user()?->can('view', $salesOrder) ?? false),
            ],
            'salesOrderId' => $quotation->convert_to_order_id,
            'statusTransitions' => EnumOptions::for($quotation->status->nextTransitions()),
            'priorityOptions' => EnumOptions::for(SalesOrderPriority::cases()),
            'returnTo' => $this->resolveReturnTo($request),
        ]);
    }

    public function edit(Request $request, Quotation $quotation): Response
    {
        $this->authorize('update', $quotation);

        $quotation->load(['items.product', 'items.productVariant']);
        $kept = $quotation->keptRecords();

        return Inertia::render('Quotations/Edit', [
            'quotation' => $this->buildQuotationData($quotation),
            'clients' => $this->clientOptions($kept['client_id']),
            'products' => $this->productCatalog->catalogProducts($kept),
            'validityDaysOptions' => EnumOptions::for(QuotationValidity::cases()),
            'paymentMethodOptions' => EnumOptions::for(PaymentMethod::cases()),
            'itemTypeOptions' => EnumOptions::for(QuotationItemType::cases()),
            'returnTo' => $this->resolveReturnTo($request),
            'can' => [
                'createClient' => $request->user()?->can('create', Client::class) ?? false,
            ],
        ]);
    }

    /**
     * Precios y totales que se guardarían, para la vista previa del formulario. Sin quotation, al crear; con ella, al
     * editar (acepta las presentaciones que ya tenía aunque estén inactivas).
     */
    public function previewPricing(PreviewQuotationPricingRequest $request, ?Quotation $quotation = null): JsonResponse
    {
        $validated = $request->validated();

        return response()->json($this->lineBuilder->previewPricing(
            $validated['items'],
            (string) $validated['iva_percentage'],
            $request->keptVariantIds(),
        ));
    }

    public function update(UpdateQuotationRequest $request, Quotation $quotation): RedirectResponse
    {
        $quotation = $this->updateQuotation->execute($quotation, $request->validated());

        Inertia::flash('success', __('Cotización actualizada con éxito.'));

        return $this->redirectToRecord($request, 'quotations.show', ['quotation' => $quotation]);
    }

    public function updateStatus(UpdateQuotationStatusRequest $request, Quotation $quotation): RedirectResponse
    {
        $status = QuotationStatus::from($request->validated('status'));
        $this->updateQuotationStatus->execute($quotation, $status);

        Inertia::flash('success', __('Estado de la cotización actualizado.'));

        return $this->redirectToRecord($request, 'quotations.show', ['quotation' => $quotation]);
    }

    public function convertToOrder(ConvertQuotationToOrderRequest $request, Quotation $quotation): RedirectResponse
    {
        $order = $this->convertQuotationToOrder->execute(
            $quotation,
            $request->validated(),
            $request->user(),
        );

        Inertia::flash('success', __('Cotización convertida en pedido. Queda por aprobar.'));

        return redirect()->route('sales-orders.show', $order);
    }

    public function exportPdf(Request $request, Quotation $quotation): \Illuminate\Http\Response
    {
        $this->authorize('exportPdf', $quotation);

        $filename = $quotation->pdfFilename();
        $pdf = $this->quotationPdfRenderer->render($quotation);

        $response = $request->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);

        // Sin caché: tras editar la cotización, abrir el PDF otra vez tiene que mostrar el nuevo (en Android salía el
        // anterior).
        return $response->header('Cache-Control', 'no-store, max-age=0');
    }

    /**
     * Clientes activos, más el de la cotización al editarla aunque se haya desactivado.
     *
     * @return array<int, Client>
     */
    private function clientOptions(?int $keptClientId = null): array
    {
        return Client::query()
            ->where(fn ($query) => $query->where('is_active', true)
                ->when($keptClientId !== null, fn ($q) => $q->orWhere('id', $keptClientId)))
            ->orderBy('business_name')
            ->get(['id', 'business_name', 'nit', 'contact_name', 'phone'])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildQuotationData(Quotation $quotation): array
    {
        return [
            'id' => $quotation->id,
            'quotation_number' => $quotation->quotation_number,
            'pdf_filename' => $quotation->pdfFilename(),
            'client_id' => $quotation->client_id,
            'client' => [
                'id' => $quotation->client_id,
                'business_name' => $quotation->client_business_name,
                'nit' => $quotation->client_nit,
                'contact_name' => $quotation->client_contact_name,
                'phone' => $quotation->client_phone,
                'shipping_address' => $quotation->client?->shipping_address,
            ],
            'technology' => $quotation->technology,
            'line' => $quotation->line,
            'thickness_mils' => $quotation->thickness_mils,
            'application_method' => $quotation->application_method,
            'quotation_date' => $quotation->quotation_date?->format('Y-m-d'),
            'validity_days' => $quotation->validity_days?->value,
            'validity_days_label' => $quotation->validity_days?->label(),
            'payment_method' => $quotation->payment_method?->value,
            'payment_method_label' => $quotation->payment_method?->label(),
            'delivery_time' => $quotation->delivery_time,
            'area' => $quotation->area,
            'notes' => $quotation->notes,
            'subtotal' => (float) $quotation->subtotal,
            'iva_percentage' => (float) $quotation->iva_percentage,
            'iva_amount' => (float) $quotation->iva_amount,
            'total' => (float) $quotation->total,
            'status' => $quotation->status->value,
            'items' => $quotation->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'product' => [
                    'id' => $item->product?->id,
                    'name' => $item->product?->name,
                ],
                'product_variant' => $item->productVariant ? [
                    'id' => $item->productVariant->id,
                    'presentation_label' => $item->productVariant->presentation_label,
                ] : null,
                'type' => $item->type?->value,
                'type_label' => $item->type?->label(),
                'description' => $item->description,
                'color' => $item->color,
                'quantity' => (float) $item->quantity,
                'list_unit_price' => (float) $item->list_unit_price,
                'price_adjustment_pct' => (float) $item->price_adjustment_pct,
                'unit_price' => (float) $item->unit_price,
                'subtotal' => (float) $item->subtotal,
                'sort_order' => $item->sort_order,
            ]),
            'created_at' => $quotation->created_at?->toIso8601String(),
            'creator' => $quotation->creator ? [
                'name' => $quotation->creator->name,
                'email' => $quotation->creator->email,
            ] : null,
        ];
    }
}
