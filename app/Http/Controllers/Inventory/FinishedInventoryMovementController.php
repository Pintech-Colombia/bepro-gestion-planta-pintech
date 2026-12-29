<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Enums\FinishedInventoryMovementReason;
use App\Enums\InventoryMovementType;
use App\Enums\Permission;
use App\Filters\FinishedInventoryMovementFilter;
use App\Http\Controllers\Controller;
use App\Http\Requests\FinishedInventory\StoreFinishedInventoryMovementRequest;
use App\Http\Requests\Inventory\IndexFinishedInventoryMovementRequest;
use App\Models\FinishedInventoryMovement;
use App\Models\FinishedProductBatch;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\FinishedInventory\FinishedInventoryMovementService;
use App\Services\Warehouses\WarehouseContextService;
use App\Support\EnumOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class FinishedInventoryMovementController extends Controller
{
    public function __construct(
        private readonly FinishedInventoryMovementService $movementService,
        private readonly WarehouseContextService $warehouseContextService,
    ) {}

    public function index(IndexFinishedInventoryMovementRequest $request): Response
    {
        $canViewCosts = $request->user()?->can(Permission::CostsView->value) ?? false;

        $user = $request->user();
        $currentWarehouse = $user !== null
            ? $this->warehouseContextService->resolveCurrentWarehouse(
                $user,
                $request->session()->get('current_warehouse_id'),
            )
            : null;

        return Inertia::render('Inventory/FinishedMovements/Index', [
            // En un cierre: la recarga parcial del cajón (lotes de una presentación) no vuelve a paginar el historial.
            'movements' => fn () => (new FinishedInventoryMovementFilter($request))
                ->apply(
                    FinishedInventoryMovement::query()->visibleTo($user)->with([
                        'product:id,name',
                        'productVariant:id,code,presentation_label',
                        'batch:id,product_id,production_order_id,entry_date',
                        // El lote de PT se identifica con el número de lote de su OP, no con su id (B55).
                        'batch.productionOrder:id,lot_number,color',
                        'warehouse:id,name,city',
                        'productionOrder:id,order_number',
                        'createdBy:id,name',
                    ])
                )
                ->latest('movement_date')
                ->latest('id')
                ->paginate(20)
                ->onEachSide(1)
                ->withQueryString()
                ->through(fn (FinishedInventoryMovement $movement) => $canViewCosts ? $movement : $movement->makeHidden('cost_price')),
            // Opciones del formulario del cajón: con `once()` el cliente las conserva en el 422 de un envío inválido
            // (auditoría 3.6, PT-01; ver InventoryMovementController).
            // Salidas y traslados: solo los lotes con existencia en las bodegas donde registra. Antes iban todos los
            // lotes que han existido, y la lista crecía con cada OP completada (D4).
            'batches' => Inertia::optional(fn () => $this->batchOptions(
                FinishedProductBatch::query()
                    ->whereHas('stocks', fn ($query) => $query
                        ->where('quantity', '>', 0)
                        ->whereIn('warehouse_id', $this->registerableWarehouseIds($user))),
                $user,
            ))->once(as: 'finished-inventory-movements:batches'),
            // Entradas (devolución, ajuste): el lote puede estar agotado, así que la presentación se elige de las que
            // tienen algún lote, y sus lotes llegan al elegirla (`entryBatches`). Solo productos y presentaciones
            // activos: una entrada a uno inactivo la rechaza `StoreFinishedInventoryMovementRequest`.
            'entryVariants' => Inertia::optional(fn () => ProductVariant::query()
                ->active()
                ->whereHas('product', fn ($query) => $query->active())
                ->whereHas('finishedProductBatches')
                ->with('product:id,name')
                ->select('id', 'product_id', 'code', 'presentation_label', 'presentation_value')
                ->orderedByPresentation()
                ->get()
                // Agrupadas por producto para la cascada producto → presentación (el orden de PHP es estable).
                ->sortBy(fn (ProductVariant $variant) => mb_strtolower($variant->product->name))
                ->values()
                ->map(fn (ProductVariant $variant) => [
                    'product' => ['id' => $variant->product->id, 'name' => $variant->product->name],
                    'variant' => ['id' => $variant->id, 'code' => $variant->code, 'presentation_label' => $variant->presentation_label],
                ]))
                ->once(as: 'finished-inventory-movements:entry-variants'),
            'entryBatches' => Inertia::optional(fn () => $request->validated('entry_variant_id') === null ? [] : $this->batchOptions(
                FinishedProductBatch::query()->where('product_variant_id', $request->validated('entry_variant_id')),
                $user,
            ))->once(as: 'finished-inventory-movements:entry-batches'),
            // Formulario de alta: registra en sus bodegas activas; el destino de un traslado es cualquiera activa.
            'warehouses' => Inertia::optional(fn () => $user !== null ? $this->warehouseContextService->availableWarehouses($user) : [])
                ->once(as: 'finished-inventory-movements:warehouses'),
            'destinationWarehouses' => Inertia::optional(fn () => Warehouse::query()->active()->select('id', 'name', 'city', 'type')->orderBy('name')->get())
                ->once(as: 'finished-inventory-movements:destination-warehouses'),
            // Filtro del historial: sus bodegas, también las inactivas.
            'warehouseOptions' => Warehouse::query()
                ->visibleTo($user)
                ->select('id', 'name')
                ->orderBy('name')
                ->get()
                ->map(fn (Warehouse $w) => ['value' => (string) $w->id, 'label' => $w->name])
                ->all(),
            'currentWarehouseId' => $currentWarehouse?->id,
            // `entry_variant_id` lo usa solo el cajón de entradas; no es un filtro del historial.
            'filters' => Arr::except($request->validated(), 'entry_variant_id'),
            'typeOptions' => EnumOptions::for(InventoryMovementType::cases()),
            'reasonOptions' => EnumOptions::for(FinishedInventoryMovementReason::cases()),
            // Razones del cajón: las que acepta `StoreFinishedInventoryMovementRequest` para cada tipo, sin copia en el front.
            'entryReasonOptions' => $this->manualReasonOptions(InventoryMovementType::Entry),
            'exitReasonOptions' => $this->manualReasonOptions(InventoryMovementType::Exit),
            'can' => [
                'create' => Gate::allows('create', FinishedInventoryMovement::class),
            ],
        ]);
    }

    public function store(StoreFinishedInventoryMovementRequest $request): RedirectResponse
    {
        $this->authorize('create', FinishedInventoryMovement::class);

        $validated = $request->validated();
        $userId = (int) $request->user()->id;
        $reason = FinishedInventoryMovementReason::from($validated['reason']);

        if ($reason === FinishedInventoryMovementReason::Transfer) {
            $this->movementService->transfer(
                batchId: (int) $validated['finished_product_batch_id'],
                fromWarehouseId: (int) $validated['warehouse_id'],
                toWarehouseId: (int) $validated['destination_warehouse_id'],
                quantity: (string) $validated['quantity'],
                userId: $userId,
                notes: $validated['notes'] ?? null,
                movementDate: $validated['movement_date'],
            );
        } elseif ($validated['type'] === InventoryMovementType::Entry->value) {
            $this->movementService->registerEntry(
                batchId: (int) $validated['finished_product_batch_id'],
                warehouseId: (int) $validated['warehouse_id'],
                quantity: (string) $validated['quantity'],
                reason: $reason,
                userId: $userId,
                notes: $validated['notes'] ?? null,
                movementDate: $validated['movement_date'],
            );
        } else {
            $this->movementService->registerExit(
                batchId: (int) $validated['finished_product_batch_id'],
                warehouseId: (int) $validated['warehouse_id'],
                quantity: (string) $validated['quantity'],
                reason: $reason,
                userId: $userId,
                notes: $validated['notes'] ?? null,
                movementDate: $validated['movement_date'],
            );
        }

        Inertia::flash('success', __('Movimiento de inventario de producto terminado registrado exitosamente.'));

        return redirect()->route('finished-inventory-movements.index');
    }

    public function show(Request $request, FinishedInventoryMovement $finishedInventoryMovement): Response
    {
        $this->authorize('view', $finishedInventoryMovement);

        $finishedInventoryMovement->load([
            'product:id,name',
            'productVariant:id,code,presentation_label',
            'batch:id,production_order_id,entry_date,initial_quantity',
            'batch.productionOrder:id,lot_number,color',
            'warehouse:id,name,city',
            'productionOrder:id,order_number',
            'createdBy:id,name',
        ]);

        // El costo del movimiento solo con costs.view (docs/MATRIZ_RBAC.md, principio 1).
        $canViewCosts = $request->user()?->can(Permission::CostsView->value) ?? false;

        if (! $canViewCosts) {
            $finishedInventoryMovement->makeHidden('cost_price');
        }

        return Inertia::render('Inventory/FinishedMovements/Show', [
            'movement' => $finishedInventoryMovement,
            'can' => [
                'viewCosts' => $canViewCosts,
            ],
        ]);
    }

    /**
     * Las razones del cajón, cada una con si exige una nota: el front no repite esa regla.
     *
     * @return list<array{value: string, label: string, tone?: string, requires_note: bool}>
     */
    private function manualReasonOptions(InventoryMovementType $type): array
    {
        $reasons = FinishedInventoryMovementReason::manualReasonsFor($type);

        return array_map(
            fn (array $option, FinishedInventoryMovementReason $reason): array => [...$option, 'requires_note' => $reason->requiresNote()],
            EnumOptions::for($reasons),
            $reasons,
        );
    }

    /**
     * Bodegas donde el usuario registra movimientos: sus bodegas activas (la misma regla de `warehouse_id` en
     * `StoreFinishedInventoryMovementRequest`).
     *
     * @return list<int>
     */
    private function registerableWarehouseIds(?User $user): array
    {
        // Una sola consulta por petición, aunque la pidan varias props.
        return once(fn () => $user !== null ? $this->warehouseContextService->availableWarehouses($user)->modelKeys() : []);
    }

    /**
     * Lotes de PT como opciones del cajón, con la existencia de cada uno en las bodegas donde el usuario registra.
     *
     * @param  Builder<FinishedProductBatch>  $query
     * @return Collection<int, array<string, mixed>>
     */
    private function batchOptions(Builder $query, ?User $user): Collection
    {
        $warehouseIds = $this->registerableWarehouseIds($user);

        return $query
            ->with([
                'product:id,name',
                'productVariant:id,code,presentation_label',
                'productionOrder:id,lot_number,color',
                'stocks' => fn ($stocks) => $stocks->whereIn('warehouse_id', $warehouseIds),
            ])
            ->select('id', 'product_id', 'product_variant_id', 'production_order_id', 'entry_date', 'initial_quantity')
            ->fifoOrder()
            ->get()
            ->map(fn (FinishedProductBatch $batch) => [
                'id' => $batch->id,
                'product' => $batch->product ? ['id' => $batch->product->id, 'name' => $batch->product->name] : null,
                'variant' => $batch->productVariant ? ['id' => $batch->productVariant->id, 'code' => $batch->productVariant->code, 'presentation_label' => $batch->productVariant->presentation_label] : null,
                // Número de lote de la OP: con la presentación identifica el lote, porque una OP no repite presentación (B55).
                'lot_number' => $batch->productionOrder->lot_number,
                // El color de la OP junto al lote (3.4): el sobrante de un RAL 3020 no se despacha como el producto base.
                'color' => $batch->productionOrder->color,
                'entry_date' => $batch->entry_date?->toDateString(),
                'initial_quantity' => $batch->initial_quantity,
                'stocks' => $batch->stocks->map(fn ($stock) => ['warehouse_id' => $stock->warehouse_id, 'quantity' => $stock->quantity]),
            ]);
    }
}
