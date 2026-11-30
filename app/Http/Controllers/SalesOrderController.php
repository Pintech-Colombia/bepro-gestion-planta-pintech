<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\SalesOrders\ApproveSalesOrderAction;
use App\Actions\SalesOrders\HoldSalesOrderAction;
use App\Actions\SalesOrders\SalesOrderItemsUpdateResult;
use App\Actions\SalesOrders\UpdateSalesOrderAction;
use App\Actions\SalesOrders\UpdateSalesOrderItemsAction;
use App\Actions\SalesOrders\UpdateSalesOrderStatusAction;
use App\Enums\Permission;
use App\Enums\SalesOrderPriority;
use App\Enums\SalesOrderStatus;
use App\Filters\SalesOrderFilter;
use App\Http\Requests\SalesOrders\ApproveSalesOrderRequest;
use App\Http\Requests\SalesOrders\HoldSalesOrderRequest;
use App\Http\Requests\SalesOrders\IndexSalesOrderRequest;
use App\Http\Requests\SalesOrders\StoreSalesOrderRequest;
use App\Http\Requests\SalesOrders\UpdateSalesOrderItemsRequest;
use App\Http\Requests\SalesOrders\UpdateSalesOrderRequest;
use App\Http\Requests\SalesOrders\UpdateSalesOrderStatusRequest;
use App\Models\Client;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Services\SalesOrders\SalesOrderNotifier;
use App\Support\EnumOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SalesOrderController extends Controller
{
    public function __construct(
        private readonly ApproveSalesOrderAction $approveSalesOrder,
        private readonly HoldSalesOrderAction $holdSalesOrder,
        private readonly UpdateSalesOrderAction $updateSalesOrder,
        private readonly UpdateSalesOrderItemsAction $updateSalesOrderItems,
        private readonly UpdateSalesOrderStatusAction $updateSalesOrderStatus,
        private readonly SalesOrderNotifier $notifier,
    ) {}

    public function index(IndexSalesOrderRequest $request): Response
    {
        $user = $request->user();
        // Quien ve todos los pedidos gestiona el listado completo (columna de creador incluida).
        $canManage = $user?->can(Permission::SalesOrdersViewAll->value) ?? false;

        $orders = (new SalesOrderFilter($request))
            ->apply(SalesOrder::query())
            ->visibleTo($user)
            ->with($canManage ? ['client', 'creator'] : ['client'])
            ->withCount('items')
            // `latest('id')` desempata: sin él la paginación puede repetir o saltarse registros.
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->onEachSide(1)
            ->withQueryString()
            ->through(fn (SalesOrder $order) => [
                'id' => $order->id,
                'client' => $order->client ? [
                    'id' => $order->client->id,
                    'business_name' => $order->client->business_name,
                ] : null,
                'creator' => $canManage && $order->creator ? ['name' => $order->creator->name] : null,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'priority' => $order->priority->value,
                'priority_label' => $order->priority->label(),
                'required_date' => $order->required_date?->format('Y-m-d'),
                'estimated_delivery_date' => $order->estimated_delivery_date?->format('Y-m-d'),
                'items_count' => $order->items_count,
                'created_at' => $order->created_at?->toIso8601String(),
            ]);

        return Inertia::render('SalesOrders/Index', [
            'orders' => $orders,
            'filters' => $request->validated(),
            'can' => [
                'create' => $user?->can('create', SalesOrder::class) ?? false,
                'manage' => $canManage,
            ],
            'statusOptions' => EnumOptions::for(SalesOrderStatus::cases()),
            'priorityOptions' => EnumOptions::for(SalesOrderPriority::cases()),
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', SalesOrder::class);

        $clients = Client::query()
            ->active()
            ->orderBy('business_name')
            ->get(['id', 'business_name', 'nit', 'contact_name', 'phone', 'shipping_address']);

        return Inertia::render('SalesOrders/Create', [
            'clients' => $clients,
            'products' => $this->catalogProducts(),
            'priorityOptions' => EnumOptions::for(SalesOrderPriority::cases()),
        ]);
    }

    public function store(StoreSalesOrderRequest $request): RedirectResponse
    {
        $this->authorize('create', SalesOrder::class);

        $validated = $request->validated();
        $user = $request->user();

        $order = DB::transaction(function () use ($validated, $user): SalesOrder {
            $order = SalesOrder::create([
                'client_id' => $validated['client_id'],
                // Todo pedido nace por aprobar: la planta lo ve cuando se aprueba.
                'status' => SalesOrderStatus::PendingApproval,
                'priority' => $validated['priority'],
                'required_date' => $validated['required_date'],
                'notes' => $validated['notes'] ?? null,
                'shipping_address' => $validated['shipping_address'] ?? null,
                'client_business_name' => $validated['client_business_name'] ?? null,
                'client_nit' => $validated['client_nit'] ?? null,
                'client_contact_name' => $validated['client_contact_name'] ?? null,
                'client_phone' => $validated['client_phone'] ?? null,
                'created_by' => $user?->id,
            ]);

            foreach ($validated['items'] as $item) {
                // Sin auditoría por línea: el pedido ya registra su creación (`SalesOrderItem::$recordEvents`).
                $order->items()->make([
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'] ?? null,
                    'quantity' => $item['quantity'],
                    'color' => $item['color'] ?? null,
                ])->disableLogging()->save();
            }

            $this->notifier->awaitingApproval($order, $user);

            return $order;
        });

        Inertia::flash('success', 'Pedido creado. Queda por aprobar.');

        return redirect()->route('sales-orders.show', $order);
    }

    public function show(Request $request, SalesOrder $salesOrder): Response
    {
        $this->authorize('view', $salesOrder);
        $user = $request->user();

        $salesOrder->load([
            'creator',
            'approver',
            'holder',
            'items.product',
            'items.productVariant',
            'quotation.items',
            'remainder:id,parent_sales_order_id',
        ]);

        $statusTransitions = $salesOrder->status->nextTransitions();
        $canViewQuotation = $salesOrder->quotation !== null && ($user?->can('view', $salesOrder->quotation) ?? false);
        $canApprove = $user?->can('approve', $salesOrder) ?? false;

        return Inertia::render('SalesOrders/Show', [
            'order' => $this->buildOrderData($salesOrder, $canViewQuotation),
            // Solo con la cotización a la vista: el aviso enlaza a ella.
            'differsFromQuotation' => $canViewQuotation && $salesOrder->differsFromQuotation(),
            // Con `tone`: la pantalla confirma en rojo la que anula el pedido (Cancelado).
            'statusTransitions' => EnumOptions::for($statusTransitions),
            'priorityOptions' => EnumOptions::for(SalesOrderPriority::cases()),
            'returnTo' => $this->resolveReturnTo($request),
            'can' => [
                'update' => $user?->can('update', $salesOrder) ?? false,
                'updateDeliveryEstimate' => $user?->can('updateDeliveryEstimate', $salesOrder) ?? false,
                'updateStatus' => $user?->can('updateStatus', $salesOrder) ?? false,
                'approve' => $canApprove,
                'approvePartially' => $canApprove && $salesOrder->canBeSplit(),
                'hold' => $user?->can('hold', $salesOrder) ?? false,
                'viewQuotation' => $canViewQuotation,
            ],
        ]);
    }

    public function update(UpdateSalesOrderRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        $this->updateSalesOrder->execute($salesOrder, $request->user(), $request->validated());

        Inertia::flash('success', 'Pedido actualizado con éxito.');

        return $this->redirectToRecord($request, 'sales-orders.show', ['sales_order' => $salesOrder]);
    }

    /**
     * Editar las líneas del pedido (producto, presentación, cantidad y color), en una página propia con el mismo bloque
     * de productos que crear.
     */
    public function editItems(Request $request, SalesOrder $salesOrder): Response
    {
        $this->authorize('update', $salesOrder);

        $salesOrder->load('items');
        $kept = $salesOrder->keptItemRecords();

        return Inertia::render('SalesOrders/EditItems', [
            'order' => [
                'id' => $salesOrder->id,
                'items' => $salesOrder->items->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $item->quantity,
                    'color' => $item->color,
                ]),
            ],
            'products' => $this->catalogProducts($kept['product_ids'], $kept['variant_ids']),
            // Pendiente: al guardar cambios vuelve a aprobación, y la pantalla lo avisa antes.
            'returnsToApproval' => $salesOrder->status === SalesOrderStatus::Pending,
            'returnTo' => $this->resolveReturnTo($request),
        ]);
    }

    public function updateItems(UpdateSalesOrderItemsRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        $result = $this->updateSalesOrderItems->execute($salesOrder, $request->user(), $request->items());

        Inertia::flash('success', match ($result) {
            SalesOrderItemsUpdateResult::Unchanged => 'No hubo cambios en los productos del pedido.',
            SalesOrderItemsUpdateResult::Saved => 'Productos del pedido actualizados.',
            SalesOrderItemsUpdateResult::ReturnedToApproval => 'Productos del pedido actualizados. El pedido volvió a aprobación.',
        });

        return $this->redirectToRecord($request, 'sales-orders.show', ['sales_order' => $salesOrder]);
    }

    public function updateStatus(UpdateSalesOrderStatusRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        $this->updateSalesOrderStatus->execute(
            $salesOrder,
            $request->user(),
            SalesOrderStatus::from($request->validated('status')),
        );

        Inertia::flash('success', 'Estado del pedido actualizado con éxito.');

        return $this->redirectToRecord($request, 'sales-orders.show', ['sales_order' => $salesOrder]);
    }

    public function approve(ApproveSalesOrderRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        $isPartial = $request->boolean('is_partial');

        $this->approveSalesOrder->execute(
            $salesOrder,
            $request->user(),
            $isPartial,
            $request->validated('note'),
            $request->approvedQuantities(),
        );

        Inertia::flash('success', $isPartial ? 'Pedido aprobado como parcial.' : 'Pedido aprobado.');

        return $this->redirectToRecord($request, 'sales-orders.show', ['sales_order' => $salesOrder]);
    }

    public function hold(HoldSalesOrderRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        $this->holdSalesOrder->execute($salesOrder, $request->user(), $request->validated('reason'));

        Inertia::flash('success', 'Pedido retenido.');

        return $this->redirectToRecord($request, 'sales-orders.show', ['sales_order' => $salesOrder]);
    }

    /**
     * Catálogo del bloque de productos: productos y presentaciones activos, más los que el pedido ya usa al editarlo
     * (aunque estén inactivos, para que la línea se vea y se pueda conservar).
     *
     * @param  list<int>  $keptProductIds
     * @param  list<int>  $keptVariantIds
     * @return Collection<int, array<string, mixed>>
     */
    private function catalogProducts(array $keptProductIds = [], array $keptVariantIds = []): Collection
    {
        return Product::query()
            ->with([
                'variants' => fn ($query) => $query
                    ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $keptVariantIds))
                    ->orderedByPresentation(),
            ])
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $keptProductIds))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'variants' => $product->variants->map(fn ($variant) => [
                    'id' => $variant->id,
                    'presentation_label' => $variant->presentation_label,
                    'presentation_value' => $variant->presentation_value,
                ]),
            ]);
    }

    private function buildOrderData(SalesOrder $salesOrder, bool $canViewQuotation): array
    {
        return [
            'id' => $salesOrder->id,
            'client' => [
                'id' => $salesOrder->client_id,
                'business_name' => $salesOrder->client_business_name,
                'nit' => $salesOrder->client_nit,
                'contact_name' => $salesOrder->client_contact_name,
                'phone' => $salesOrder->client_phone,
            ],
            'status' => $salesOrder->status->value,
            'status_label' => $salesOrder->status->label(),
            'priority' => $salesOrder->priority->value,
            'priority_label' => $salesOrder->priority->label(),
            'required_date' => $salesOrder->required_date?->format('Y-m-d'),
            'estimated_delivery_date' => $salesOrder->estimated_delivery_date?->format('Y-m-d'),
            'notes' => $salesOrder->notes,
            'shipping_address' => $salesOrder->shipping_address,
            // El número, no solo el id: el enlace dice «Cotización No. 57», como el título de la cotización.
            // Solo si el usuario puede abrirla: sin permiso, ni su número llega al navegador.
            'quotation' => $canViewQuotation ? [
                'id' => $salesOrder->quotation->id,
                'quotation_number' => $salesOrder->quotation->quotation_number,
            ] : null,
            // Solo los campos que usa la vista: el modelo completo expondría costos y márgenes (docs/MATRIZ_RBAC.md).
            'items' => $salesOrder->items->map(fn ($item) => [
                'id' => $item->id,
                'product' => $item->product ? [
                    'id' => $item->product->id,
                    'name' => $item->product->name,
                ] : null,
                'product_variant' => $item->productVariant ? [
                    'id' => $item->productVariant->id,
                    'presentation_label' => $item->productVariant->presentation_label,
                ] : null,
                'quantity' => $item->quantity,
                'color' => $item->color,
            ]),
            'created_at' => $salesOrder->created_at?->toIso8601String(),
            // Límite inferior de la fecha estimada de entrega (D-PV3), el mismo que valida UpdateSalesOrderRequest.
            'created_on' => $salesOrder->createdOnPlantDay(),
            'creator' => $salesOrder->creator ? ['name' => $salesOrder->creator->name] : null,
            // La decisión: retenido (y por quién) y/o aprobado. Al aprobar un retenido se ven las dos.
            // Los enlaces de una aprobación parcial: el pedido del que salió este resto y el pedido con lo que no se
            // aprobó de este. Comparten creador, así que quien abre uno puede abrir el otro.
            'approval' => [
                'parent_id' => $salesOrder->parent_sales_order_id,
                'remainder_id' => $salesOrder->remainder?->id,
                'approved_by' => $salesOrder->approver?->name,
                'approved_at' => $salesOrder->approved_at?->toIso8601String(),
                'note' => $salesOrder->approval_note,
                'held_by' => $salesOrder->holder?->name,
                'held_at' => $salesOrder->held_at?->toIso8601String(),
                'hold_reason' => $salesOrder->hold_reason,
            ],
        ];
    }
}
