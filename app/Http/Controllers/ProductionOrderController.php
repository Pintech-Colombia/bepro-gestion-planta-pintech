<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Production\BuildProductionOrderExportDataAction;
use App\Actions\Production\BuildProductionOrderShowDataAction;
use App\Actions\Production\CancelProductionOrderAction;
use App\Actions\Production\CompleteProductionOrderAction;
use App\Actions\Production\CreateProductionOrderAction;
use App\Actions\Production\RejectProductionOrderReviewAction;
use App\Actions\Production\StartProductionOrderAction;
use App\Actions\Production\SubmitProductionOrderForReviewAction;
use App\Actions\Production\UpdateProductionOrderAction;
use App\Actions\Production\UpdateProductionOrderColorAction;
use App\Concerns\RejectsStaleOrderWrites;
use App\Enums\Permission;
use App\Enums\ProductionOrderStatus;
use App\Enums\RawMaterialType;
use App\Enums\WarehouseType;
use App\Exceptions\StockShortageException;
use App\Exports\ProductionOrderExport;
use App\Filters\ProductionOrderFilter;
use App\Http\Requests\Production\CancelProductionOrderRequest;
use App\Http\Requests\Production\CompleteProductionOrderRequest;
use App\Http\Requests\Production\IndexProductionOrderRequest;
use App\Http\Requests\Production\PreviewProductionOrderCostsRequest;
use App\Http\Requests\Production\RejectProductionOrderReviewRequest;
use App\Http\Requests\Production\StartProductionOrderRequest;
use App\Http\Requests\Production\StoreProductionOrderRequest;
use App\Http\Requests\Production\SubmitProductionOrderForReviewRequest;
use App\Http\Requests\Production\UpdateProductionOrderColorRequest;
use App\Http\Requests\Production\UpdateProductionOrderRequest;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Production\BatchSourceDrawdown;
use App\Services\Production\ProductionOrderCompletionLines;
use App\Services\Production\ProductionOrderCostSummary;
use App\Services\TimezoneService;
use App\Support\EnumOptions;
use App\Support\ImageDataUri;
use App\Support\NumberFormat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductionOrderController extends Controller
{
    use RejectsStaleOrderWrites;

    public function __construct(
        private readonly CreateProductionOrderAction $createProductionOrder,
        private readonly ProductionOrderCompletionLines $completionLines,
        private readonly CompleteProductionOrderAction $completeProductionOrder,
        private readonly CancelProductionOrderAction $cancelProductionOrder,
        private readonly ProductionOrderCostSummary $productionOrderCostSummary,
        private readonly BuildProductionOrderShowDataAction $buildProductionOrderShowData,
        private readonly BuildProductionOrderExportDataAction $buildProductionOrderExportData,
        private readonly SubmitProductionOrderForReviewAction $submitProductionOrderForReview,
        private readonly StartProductionOrderAction $startProductionOrder,
        private readonly RejectProductionOrderReviewAction $rejectProductionOrderReview,
        private readonly UpdateProductionOrderColorAction $updateProductionOrderColor,
        private readonly UpdateProductionOrderAction $updateProductionOrder,
        private readonly TimezoneService $timezoneService,
        private readonly BatchSourceDrawdown $batchSources,
    ) {}

    /**
     * Listado de órdenes de producción.
     */
    public function index(IndexProductionOrderRequest $request): Response
    {
        $orders = (new ProductionOrderFilter($request))
            ->apply(ProductionOrder::query())
            ->with(['product:id,name,unit_of_measure_id', 'product.unitOfMeasure:id,symbol', 'formula:id,version', 'warehouse:id,name'])
            // `latest('id')` desempata: sin él la paginación puede repetir o saltarse registros.
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->onEachSide(1)
            ->withQueryString()
            // Array explícito: el producto completo expondría costo, CIF, margen y precio interno (docs/MATRIZ_RBAC.md, principio 1).
            ->through(fn (ProductionOrder $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'lot_number' => $order->lot_number,
                // Nombre con el color que pidió el cliente (3.4); `product.name` sigue siendo el nombre real.
                'product_display_name' => $order->productDisplayName(),
                'product' => $order->product ? [
                    'id' => $order->product->id,
                    'name' => $order->product->name,
                    // La cantidad de la OP va en la unidad del producto.
                    'unit_symbol' => $order->product->unitOfMeasure?->symbol,
                ] : null,
                'formula' => $order->formula ? [
                    'id' => $order->formula->id,
                    'version' => $order->formula->version,
                ] : null,
                'warehouse' => $order->warehouse ? [
                    'id' => $order->warehouse->id,
                    'name' => $order->warehouse->name,
                ] : null,
                'quantity' => $order->quantity,
                'status' => $order->status->value,
                'planned_date' => $order->planned_date?->format('Y-m-d'),
                'completion_date' => $order->completion_date?->format('Y-m-d'),
                'created_at' => $order->created_at?->toJSON(),
            ]);

        return Inertia::render('Production/Orders/Index', [
            'orders' => $orders,
            'filters' => $request->validated(),
            'statusOptions' => EnumOptions::for(ProductionOrderStatus::cases()),
            'can' => [
                'create' => $request->user()?->can('create', ProductionOrder::class) ?? false,
            ],
        ]);
    }

    /**
     * Detalle de una orden para consulta o cierre.
     */
    public function show(Request $request, ProductionOrder $productionOrder): Response
    {
        $this->authorize('view', $productionOrder);

        // Ajustes de línea: solo químicos, como las fórmulas. Se suman al granel; un envase o una etiqueta no son granel.
        $rawMaterials = RawMaterial::query()
            ->where('is_active', true)
            ->usableInFormulas()
            ->orderBy('code')
            ->get(['id', 'code'])
            ->map(fn (RawMaterial $rm) => [
                'id' => $rm->id,
                'label' => $rm->code,
            ]);

        // Presentaciones que se pueden agregar al plan: una presentación va una sola vez por orden, porque cada una deja
        // un lote de PT y el lote se identifica por el número de la OP más la presentación.
        $availableVariants = ProductVariant::query()
            ->where('product_id', $productionOrder->product_id)
            ->where('is_active', true)
            ->whereNotIn('id', $productionOrder->packagingPlans()->select('product_variant_id'))
            ->orderedByPresentation()
            ->get(['id', 'presentation_label', 'presentation_value'])
            ->map(fn (ProductVariant $v) => [
                'id' => $v->id,
                'presentation_label' => $v->presentation_label,
                // El string del cast: con `(float)` llegaba 0 y se veía «(0 gal)».
                'presentation_value' => $v->presentation_value,
            ]);

        $user = $request->user();
        $includeCosts = $user?->can('previewCosts', $productionOrder) ?? false;
        $canPlanRemnant = $user?->can('planRemnant', $productionOrder) ?? false;

        // Firmantes del certificado: quien puede completar órdenes (misma regla que CompleteProductionOrderRequest).
        $qualitySigners = User::permission(Permission::ProductionOrdersComplete->value)
            ->active()
            ->whereNotNull('job_title')
            ->whereNotNull('signature_path')
            ->get(['id', 'name', 'job_title', 'signature_path'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'job_title' => $u->job_title,
                'signature_url' => $u->signature_url,
            ]);

        return Inertia::render('Production/Orders/Show', [
            'order' => $this->buildProductionOrderShowData->execute($productionOrder, $includeCosts, $canPlanRemnant),
            'rawMaterials' => $rawMaterials,
            // Etiquetas para el plan de envasado: las activas, más las inactivas que ya tiene algún plan de esta orden.
            'labelMaterials' => RawMaterial::query()
                ->where(fn ($query) => $query
                    ->where(fn ($active) => $active->where('is_active', true)->ofType(RawMaterialType::Label))
                    ->orWhereIn('id', $productionOrder->packagingPlans()->whereNotNull('label_raw_material_id')->select('label_raw_material_id')))
                ->orderBy('code')
                ->get(['id', 'code', 'is_active']),
            'availableVariants' => $availableVariants,
            'qualitySigners' => $qualitySigners,
            'returnTo' => $this->resolveReturnTo($request),
            'can' => [
                'startProduction' => $user?->can('startProduction', $productionOrder) ?? false,
                'submitForReview' => $user?->can('submitForReview', $productionOrder) ?? false,
                'complete' => $user?->can('complete', $productionOrder) ?? false,
                'rejectReview' => $user?->can('rejectReview', $productionOrder) ?? false,
                'previewCosts' => $user?->can('previewCosts', $productionOrder) ?? false,
                'planRemnant' => $canPlanRemnant,
                'updateColor' => $user?->can('updateColor', $productionOrder) ?? false,
                'update' => $user?->can('update', $productionOrder) ?? false,
                'printLabels' => $user?->can('printLabels', $productionOrder) ?? false,
                // El botón «Cancelar orden» (D-OPX2). La acción vuelve a revisar el estado con la fila bloqueada.
                'cancel' => $user?->can('cancelable', $productionOrder) ?? false,
            ],
        ]);
    }

    /**
     * Exportar orden de producción como PDF (ficha industrial FPR-01).
     */
    public function exportPdf(ProductionOrder $productionOrder): \Illuminate\Http\Response
    {
        $this->authorize('view', $productionOrder);

        $orderData = $this->buildProductionOrderExportData->execute($productionOrder);
        $filename = "orden-produccion-{$orderData['order_number']}.pdf";

        // Copia opaca y pequeña, como en la cotización: sin Imagick, DomPDF recorre la transparencia píxel por píxel y,
        // con Xdebug activo (desarrollo), el logo transparente sube el pico de 14 a 46 MB.
        $logoBase64 = ImageDataUri::fromFile(public_path('images/logo-pintech-pdf.png'));

        $viewData = [
            'order' => $orderData,
            'logoBase64' => $logoBase64,
            'generatedAt' => $this->timezoneService->formatPlantDateTime(now()),
        ];

        /** @var \Barryvdh\DomPDF\PDF $pdf */
        $pdf = Pdf::loadView('pdf.production-order', $viewData);
        $pdf->setPaper('letter');
        $pdf->render();

        if ($pdf->getDomPDF()->getCanvas()->get_page_count() > 1) {
            /** @var \Barryvdh\DomPDF\PDF $compactPdf */
            $compactPdf = Pdf::loadView('pdf.production-order', [...$viewData, 'compactPass' => true]);
            $compactPdf->setPaper('letter');
            $compactPdf->render();

            if ($compactPdf->getDomPDF()->getCanvas()->get_page_count() <= $pdf->getDomPDF()->getCanvas()->get_page_count()) {
                $pdf = $compactPdf;
            }
        }

        return $pdf->stream($filename);
    }

    /**
     * Exportar orden de producción como Excel.
     *
     * NOTE: Diseñado para una orden individual. Si se requiere exportación
     * masiva desde el índice en el futuro, se deberá refactorizar esta clase.
     */
    public function exportExcel(ProductionOrder $productionOrder): BinaryFileResponse
    {
        $this->authorize('view', $productionOrder);

        $orderData = $this->buildProductionOrderExportData->execute($productionOrder);
        $filename = "orden-produccion-{$orderData['order_number']}.xlsx";

        return Excel::download(new ProductionOrderExport($orderData), $filename);
    }

    /**
     * Mostrar formulario para crear nueva orden.
     */
    public function create(): Response
    {
        $this->authorize('create', ProductionOrder::class);

        $products = Product::query()
            ->with([
                'unitOfMeasure:id,name,symbol',
                // Todas las activas: planta produce con la que elija (D-FOR1). La de referencia de precio va primero.
                'formulas' => fn ($q) => $q->where('is_active', true)->orderByDesc('is_price_reference')->orderBy('version'),
                'variants' => fn ($q) => $q->where('is_active', true)->orderedByPresentation(),
            ])
            ->where('is_active', true)
            ->get()
            ->map(fn (Product $product): array => $this->productOption($product));

        return Inertia::render('Production/Orders/Create', [
            'products' => $products,
            'warehouses' => $this->factoryWarehouses(),
        ]);
    }

    /**
     * Formulario para editar una orden pendiente: el de crear, con el producto fijo.
     */
    public function edit(Request $request, ProductionOrder $productionOrder): Response|RedirectResponse
    {
        $this->authorize('create', ProductionOrder::class);

        // Una página vieja (la orden ya se inició o se canceló) vuelve al detalle con el motivo, no a un 403.
        if ($request->user()?->cannot('update', $productionOrder)) {
            Inertia::flash('error', __(UpdateProductionOrderAction::NOT_EDITABLE, ['status' => $productionOrder->status->label()]));

            return redirect()->route('production-orders.show', $productionOrder);
        }

        $currentFormulaId = (int) $productionOrder->formula_id;
        $product = Product::query()
            ->with([
                'unitOfMeasure:id,name,symbol',
                // Las activas y la de la orden, aunque ya no lo esté: se puede guardar sin cambiarla.
                'formulas' => fn ($q) => $q->where(fn ($active) => $active->where('is_active', true)->orWhere('id', $currentFormulaId))
                    ->orderByDesc('is_price_reference')->orderBy('version'),
                'variants' => fn ($q) => $q->where('is_active', true)->orderedByPresentation(),
            ])
            ->findOrFail($productionOrder->product_id);

        return Inertia::render('Production/Orders/Edit', [
            'order' => [
                'id' => $productionOrder->id,
                'order_number' => $productionOrder->order_number,
                'lot_number' => $productionOrder->lot_number,
                'formula_id' => (string) $productionOrder->formula_id,
                'warehouse_id' => (string) $productionOrder->warehouse_id,
                'quantity' => $productionOrder->quantity,
                'planned_date' => $productionOrder->planned_date?->format('Y-m-d'),
                'notes' => $productionOrder->notes,
                'color' => $productionOrder->color,
                'packaging' => $productionOrder->packagingPlans()->orderBy('id')->get()
                    ->map(fn ($plan): array => [
                        'product_variant_id' => (string) $plan->product_variant_id,
                        'planned_units' => (string) $plan->planned_units,
                    ]),
                // Las estampitas ya impresas siguen sirviendo, salvo las de una presentación que se quite.
                'labels_printed' => $productionOrder->qrCode()->exists(),
                // Si la orden cambia mientras el formulario está abierto (el color desde el detalle, otra persona), no se
                // guarda encima (`UpdateProductionOrderAction`).
                'updated_at' => $productionOrder->updated_at?->toJSON(),
            ],
            'product' => $this->productOption($product),
            'warehouses' => $this->factoryWarehouses(),
        ]);
    }

    /**
     * Guardar la orden pendiente editada. Como al crearla, si falta materia prima o producto el formulario lo muestra y
     * se reenvía con la confirmación.
     */
    public function update(UpdateProductionOrderRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        try {
            $result = $this->updateProductionOrder->execute($productionOrder, $request->validated(), $request->user());
        } catch (\DomainException $exception) {
            // La orden ya no está pendiente o cambió mientras se editaba: al detalle, con el motivo. Volver al formulario
            // no sirve (ya no se puede editar, o mostraría datos viejos).
            Inertia::flash('error', $exception->getMessage());

            return redirect()->route('production-orders.show', $productionOrder);
        } catch (StockShortageException $exception) {
            Inertia::flash('stockShortages', $exception->shortages);

            if ($exception->productShortages !== []) {
                Inertia::flash('productShortages', $exception->productShortages);
            }

            return back();
        }

        $message = ['Orden de producción actualizada.'];

        if ($result['released'] !== []) {
            $message[] = 'Se liberaron las fuentes de '.collect($result['released'])->join(', ', ' y ').': elígelas de nuevo si se necesitan.';
        }

        foreach ($result['over_reserved'] as $over) {
            $message[] = __('Revisa las fuentes de :product: tiene :reserved kg reservados para :planned.', [
                'product' => $over['name'],
                'reserved' => NumberFormat::quantity($over['reserved']),
                'planned' => NumberFormat::quantity($over['planned']),
            ]);
        }

        if ($result['removed_printed_presentations']) {
            $message[] = 'Ya se habían impreso estampitas de la presentación que se quitó: esas no se usan.';
        }

        if ($result['replanned']) {
            $message[] = 'Si ya imprimiste la hoja de planta, vuelve a imprimirla.';
        }

        Inertia::flash('success', implode(' ', $message));

        return redirect()->route('production-orders.show', $productionOrder);
    }

    /**
     * Un producto para el formulario de la orden: su unidad, sus fórmulas y sus presentaciones.
     *
     * @return array<string, mixed>
     */
    private function productOption(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            // La OP y el contenido de sus presentaciones van en la unidad del producto.
            'unit' => $product->unitOfMeasure ? ['name' => $product->unitOfMeasure->name, 'symbol' => $product->unitOfMeasure->symbol] : null,
            'formulas' => $product->formulas->map(fn ($f) => [
                'id' => $f->id,
                'version' => $f->version,
                'name' => $f->name,
                'is_price_reference' => $f->is_price_reference,
                // Al editar, la de la orden puede estar inactiva: se ve marcada.
                'is_active' => $f->is_active,
            ]),
            'variants' => $product->variants->map(fn ($v) => [
                'id' => $v->id,
                'presentation_label' => $v->presentation_label,
                'presentation_value' => $v->presentation_value,
            ]),
        ];
    }

    /**
     * @return Collection<int, Warehouse>
     */
    private function factoryWarehouses(): Collection
    {
        return Warehouse::query()
            ->where('is_active', true)
            ->where('type', WarehouseType::Factory->value)
            ->get(['id', 'name']);
    }

    /**
     * Crear una nueva orden (Planificación).
     */
    public function store(StoreProductionOrderRequest $request): RedirectResponse
    {
        try {
            $order = $this->createProductionOrder->execute(
                data: $request->validated(),
                userId: $this->authenticatedUserId()
            );
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages([
                'formula_id' => $exception->getMessage(),
            ]);
        } catch (StockShortageException $exception) {
            // No se guardó nada: el formulario muestra lo que falta y, si lo aceptan, se reenvía con la confirmación.
            Inertia::flash('stockShortages', $exception->shortages);

            if ($exception->productShortages !== []) {
                Inertia::flash('productShortages', $exception->productShortages);
            }

            return back();
        }

        Inertia::flash('success', 'Orden de producción creada con éxito.');

        return redirect()->route('production-orders.show', $order);
    }

    /**
     * Finalizar orden con datos reales de planta.
     */
    public function complete(CompleteProductionOrderRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $this->completeProductionOrder->execute(
                order: $productionOrder,
                data: $validated,
                user: $request->user(),
            );
        } catch (\DomainException $exception) {
            Inertia::flash('error', $exception->getMessage());

            return back();
        }

        Inertia::flash('success', 'Producción finalizada e inventario actualizado.');

        return redirect()->route('production-orders.show', $productionOrder);
    }

    /**
     * Iniciar producción en planta (pending → in_progress).
     */
    public function startProduction(StartProductionOrderRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        try {
            $this->startProductionOrder->execute(
                order: $productionOrder,
                user: $request->user(),
            );
        } catch (\DomainException $exception) {
            Inertia::flash('error', $exception->getMessage());

            return back();
        }

        Inertia::flash('success', 'Producción iniciada. Ya puedes registrar los datos de planta.');

        return redirect()->route('production-orders.show', $productionOrder);
    }

    /**
     * Enviar orden a revisión (precierre por operador de planta).
     */
    public function submitForReview(SubmitProductionOrderForReviewRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $this->submitProductionOrderForReview->execute(
                order: $productionOrder,
                data: $validated,
                user: $request->user(),
            );
        } catch (\DomainException $exception) {
            Inertia::flash('error', $exception->getMessage());

            return back();
        }

        Inertia::flash('success', 'Orden enviada a revisión. Producción validará el cierre definitivo.');

        return redirect()->route('production-orders.show', $productionOrder);
    }

    /**
     * Devolver una orden de producción a planta (rechazo de revisión).
     */
    public function rejectReview(RejectProductionOrderReviewRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        try {
            $this->rejectProductionOrderReview->execute(
                order: $productionOrder,
                reason: $request->validated('reason'),
                user: $request->user(),
            );
        } catch (\DomainException $exception) {
            // Error de validación también: el diálogo no se cierra ni borra el motivo escrito.
            return $this->staleOrderResponse($exception);
        }

        Inertia::flash('success', 'Orden devuelta a planta para correcciones.');

        return redirect()->route('production-orders.show', $productionOrder);
    }

    /**
     * Cancelar una orden de producción.
     */
    public function cancel(CancelProductionOrderRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        try {
            $this->cancelProductionOrder->execute($productionOrder, $request->user(), $request->validated('reason'));

            Inertia::flash('success', 'Orden de producción cancelada con éxito.');

            return redirect()->route('production-orders.show', $productionOrder);
        } catch (\DomainException $exception) {
            // Aviso y error de validación: el diálogo de cancelar no se cierra ni pierde el motivo escrito.
            return $this->staleOrderResponse($exception);
        }
    }

    /**
     * Corregir el color que pidió el cliente mientras la orden sigue abierta (3.4).
     */
    public function updateColor(UpdateProductionOrderColorRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        try {
            $this->updateProductionOrderColor->execute($productionOrder, $request->validated('color'), $request->user());

            Inertia::flash('success', 'Color de la orden actualizado.');

            return redirect()->route('production-orders.show', $productionOrder);
        } catch (\DomainException $exception) {
            // Error de validación también: el diálogo no se cierra como si se hubiera guardado.
            return $this->staleOrderResponse($exception);
        }
    }

    /**
     * Vista previa de costos estimados durante el cierre de la orden: el costo de cada línea y el resumen de la tarjeta.
     */
    public function previewCosts(PreviewProductionOrderCostsRequest $request, ProductionOrder $productionOrder): JsonResponse
    {
        $validated = $request->validated();
        $density = isset($validated['kg_per_product_unit']) ? (string) $validated['kg_per_product_unit'] : null;

        return response()->json(
            $this->productionOrderCostSummary->preview(
                order: $productionOrder,
                ingredients: $validated['ingredients'],
                packaging: $validated['packaging'] ?? [],
                remnantQuantity: $this->completionLines->remnantQuantity($validated['remnant_quantity_kg'] ?? null, $density),
                density: $density,
                batchUsage: isset($validated['batch_consumptions']) ? $this->batchSources->typedUsage($validated['batch_consumptions']) : null,
            )
        );
    }

    private function authenticatedUserId(): int
    {
        return (int) (auth()->id() ?? throw new \RuntimeException('No authenticated user'));
    }
}
