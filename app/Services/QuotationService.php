<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NumberType;
use App\Enums\QuotationStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\SalesOrders\SalesOrderNotifier;
use App\Support\LinePairing;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuotationService
{
    public function __construct(
        private readonly QuotationPricingService $pricingService,
        private readonly TimezoneService $timezone,
        private readonly DecimalCalculator $calculator,
        private readonly SalesOrderNotifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $user): Quotation
    {
        return DB::transaction(function () use ($data, $user): Quotation {
            $ivaPercentage = isset($data['iva_percentage']) ? (string) $data['iva_percentage'] : '19';
            ['items' => $preparedItems, 'totals' => $totals] = $this->price($data['items'] ?? [], $ivaPercentage);

            $quotation = Quotation::create([
                'client_id' => $data['client_id'],
                'client_business_name' => $data['client_business_name'] ?? null,
                'client_nit' => $data['client_nit'] ?? null,
                'client_contact_name' => $data['client_contact_name'] ?? null,
                'client_phone' => $data['client_phone'] ?? null,
                'quotation_number' => $this->generateQuotationNumber(),
                'technology' => $data['technology'] ?? null,
                'line' => $data['line'] ?? null,
                'thickness_mils' => $data['thickness_mils'] ?? null,
                'application_method' => $data['application_method'] ?? null,
                'quotation_date' => $data['quotation_date'] ?? $this->timezone->todayInPlant(),
                'validity_days' => $data['validity_days'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'delivery_time' => $data['delivery_time'] ?? null,
                'area' => $data['area'] ?? null,
                'notes' => $data['notes'] ?? null,
                'subtotal' => $totals['subtotal'],
                'iva_percentage' => $ivaPercentage,
                'iva_amount' => $totals['iva_amount'],
                'total' => $totals['total'],
                'status' => QuotationStatus::Draft,
                'created_by' => $user->id,
            ]);

            // La cotización ya deja su entrada al crearse: sus líneas solo se auditan cuando cambian después.
            foreach ($preparedItems as $index => $item) {
                $quotation->items()->make($this->itemAttributes($item, $index))->disableLogging()->save();
            }

            return $quotation->load(['client', 'creator', 'items.product', 'items.productVariant']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Quotation $quotation, array $data): Quotation
    {
        return DB::transaction(function () use ($quotation, $data): Quotation {
            $lockedQuotation = Quotation::query()->where('id', $quotation->id)->lockForUpdate()->first();

            if ($lockedQuotation?->status !== QuotationStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => __('Solo se pueden editar cotizaciones en borrador.'),
                ]);
            }

            $ivaPercentage = isset($data['iva_percentage']) ? (string) $data['iva_percentage'] : '19';
            ['items' => $preparedItems, 'totals' => $totals] = $this->price(
                $data['items'] ?? [],
                $ivaPercentage,
                $lockedQuotation->keptRecords()['variant_ids'],
            );

            $quotation->update([
                'client_id' => $data['client_id'],
                'client_business_name' => $data['client_business_name'] ?? null,
                'client_nit' => $data['client_nit'] ?? null,
                'client_contact_name' => $data['client_contact_name'] ?? null,
                'client_phone' => $data['client_phone'] ?? null,
                'technology' => $data['technology'] ?? null,
                'line' => $data['line'] ?? null,
                'thickness_mils' => $data['thickness_mils'] ?? null,
                'application_method' => $data['application_method'] ?? null,
                'quotation_date' => $data['quotation_date'] ?? $quotation->quotation_date,
                'validity_days' => $data['validity_days'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'delivery_time' => $data['delivery_time'] ?? null,
                'area' => $data['area'] ?? null,
                'notes' => $data['notes'] ?? null,
                'subtotal' => $totals['subtotal'],
                'iva_percentage' => $ivaPercentage,
                'iva_amount' => $totals['iva_amount'],
                'total' => $totals['total'],
            ]);

            $this->syncItems($quotation, $preparedItems);

            return $quotation->fresh(['client', 'creator', 'items.product', 'items.productVariant']);
        });
    }

    /**
     * Las líneas de la cotización editada, una por una por el modelo para que se auditen: las que siguen se actualizan,
     * las nuevas se crean y las que se quitaron se borran. El formulario no envía el id de cada línea, así que se
     * emparejan por presentación (`LinePairing`), desempatando por color y luego por la línea idéntica: con dos líneas de
     * la misma presentación en distinto color, la que sigue es la del mismo color. Quitar una del medio no cambia las demás.
     *
     * @param  list<array<string, mixed>>  $preparedItems
     */
    private function syncItems(Quotation $quotation, array $preparedItems): void
    {
        // Producto y presentación enteros: el identificador de la auditoría los usa al actualizar o borrar cada línea.
        $existing = $quotation->items()->with(['product', 'productVariant'])->orderBy('sort_order')->orderBy('id')->get()->values();
        $signature = fn (array $item): array => [
            (string) $item['product_variant_id'],
            (string) ($item['color'] ?? ''),
            implode('|', [
                $item['product_variant_id'],
                $item['type'] ?? '',
                $item['description'] ?? '',
                $item['color'] ?? '',
                $this->calculator->round((string) $item['quantity'], 0),
                $this->calculator->round((string) $item['price_adjustment_pct'], 2),
                $this->calculator->round((string) $item['unit_price'], 4),
            ]),
        ];

        $pairs = LinePairing::pair(
            $existing->map(fn (QuotationItem $line): array => $signature([
                'product_variant_id' => $line->product_variant_id,
                'type' => $line->type?->value,
                'description' => $line->description,
                'color' => $line->color,
                'quantity' => $line->quantity,
                'price_adjustment_pct' => $line->price_adjustment_pct,
                'unit_price' => $line->unit_price,
            ]))->all(),
            array_map($signature, $preparedItems),
        );
        $pairedExisting = array_flip($pairs);

        $existing->each(function (QuotationItem $line, int $index) use ($pairedExisting, $quotation): void {
            if (! isset($pairedExisting[$index])) {
                $line->setRelation('quotation', $quotation)->delete();
            }
        });

        // Las presentaciones de las líneas nuevas, con su producto, en una consulta: la auditoría de cada una las nombra y,
        // sin esto, las consultaría línea por línea con la cotización bloqueada.
        $newVariantIds = collect($preparedItems)->reject(fn (array $item, int $index): bool => isset($pairs[$index]))->pluck('product_variant_id');
        $newVariants = $newVariantIds->isEmpty()
            ? collect()
            : ProductVariant::query()->with('product')->whereKey($newVariantIds->unique()->all())->get()->keyBy('id');

        foreach ($preparedItems as $index => $item) {
            $line = isset($pairs[$index]) ? $existing[$pairs[$index]] : null;

            if ($line === null) {
                $variant = $newVariants->get((int) $item['product_variant_id']);
                $line = new QuotationItem(['quotation_id' => $quotation->id]);
                $line->setRelation('productVariant', $variant)->setRelation('product', $variant?->product);
            }

            $line->fill($this->itemAttributes($item, $index))->setRelation('quotation', $quotation)->save();
        }
    }

    /**
     * @param  array<string, mixed>  $item  una línea de `prepareItems`
     * @return array<string, mixed>
     */
    private function itemAttributes(array $item, int $index): array
    {
        return [
            'product_id' => $item['product_id'],
            'product_variant_id' => $item['product_variant_id'],
            'type' => $item['type'] ?? null,
            'description' => $item['description'],
            'color' => $item['color'],
            'quantity' => $item['quantity'],
            'list_unit_price' => $item['list_unit_price'],
            'price_adjustment_pct' => $item['price_adjustment_pct'],
            'unit_price' => $item['unit_price'],
            'subtotal' => $item['subtotal'],
            'sort_order' => $index + 1,
        ];
    }

    public function updateStatus(Quotation $quotation, QuotationStatus $status): Quotation
    {
        return DB::transaction(function () use ($quotation, $status): Quotation {
            $lockedQuotation = Quotation::query()->where('id', $quotation->id)->lockForUpdate()->first();

            if ($lockedQuotation === null) {
                throw ValidationException::withMessages([
                    'status' => __('La cotización ya no existe.'),
                ]);
            }

            if ($lockedQuotation->convert_to_order_id !== null) {
                throw ValidationException::withMessages([
                    'status' => __('No se puede cambiar el estado de una cotización convertida en pedido.'),
                ]);
            }

            if (! in_array($status, $lockedQuotation->status->nextTransitions(), true)) {
                throw ValidationException::withMessages([
                    'status' => __('La transición de estado no es válida.'),
                ]);
            }

            $lockedQuotation->update(['status' => $status]);

            return $lockedQuotation->fresh();
        });
    }

    /**
     * Vista previa del formulario: los mismos precios y totales que se guardarían, sin guardar nada. El front no calcula
     * dinero; muestra lo que devuelve este método (PR 4b de la auditoría 3.6).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, int>  $keptVariantIds
     * @return array{items: array<int, array{list_unit_price: string, price_adjustment_pct: string, unit_price: string, subtotal: string}>, totals: array{subtotal: string, iva_amount: string, total: string}}
     */
    public function previewPricing(array $items, string $ivaPercentage, array $keptVariantIds = []): array
    {
        ['items' => $prepared, 'totals' => $totals] = $this->price($items, $ivaPercentage, $keptVariantIds);

        return [
            'items' => array_map(fn (array $item): array => [
                'list_unit_price' => $item['list_unit_price'],
                'price_adjustment_pct' => $item['price_adjustment_pct'],
                'unit_price' => $item['unit_price'],
                'subtotal' => $item['subtotal'],
            ], $prepared),
            'totals' => $totals,
        ];
    }

    /**
     * Precios de las líneas y totales del documento, comprobando que quepan en sus columnas (COT-02): una cantidad o un
     * precio enormes dan un error de validación y no un 500 al guardar en PostgreSQL.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, int>  $keptVariantIds
     * @return array{items: array<int, array<string, mixed>>, totals: array{subtotal: string, iva_amount: string, total: string}}
     */
    private function price(array $items, string $ivaPercentage, array $keptVariantIds = []): array
    {
        $prepared = $this->prepareItems($items, $keptVariantIds);
        $totals = $this->pricingService->calculateQuotationTotals($prepared, $ivaPercentage);

        foreach ($prepared as $index => $item) {
            NumberType::Money->ensureFits(
                $item['subtotal'],
                "items.{$index}.quantity",
                __('El subtotal de esta línea es demasiado grande. Revisa la cantidad y el precio.'),
            );
        }

        NumberType::Money->ensureFits(
            $totals['total'],
            'items',
            __('El total de la cotización es demasiado grande. Revisa las cantidades y los precios.'),
        );

        return ['items' => $prepared, 'totals' => $totals];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, int>  $keptVariantIds  Presentaciones que la cotización ya tenía: válidas aunque estén inactivas.
     * @return array<int, array<string, mixed>>
     */
    private function prepareItems(array $items, array $keptVariantIds = []): array
    {
        $variantIds = array_unique(array_map(
            fn (array $item): int => (int) $item['product_variant_id'],
            $items
        ));

        $variants = ProductVariant::query()
            ->with('product:id,description,name,sales_margin')
            ->whereIn('id', $variantIds)
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $keptVariantIds))
            ->get()
            ->keyBy('id');

        $prepared = [];

        foreach ($items as $item) {
            $variant = $variants->get((int) $item['product_variant_id']);

            if ($variant === null || $variant->product_id !== (int) $item['product_id']) {
                throw ValidationException::withMessages([
                    'items' => __('Una o más presentaciones no son válidas para el producto seleccionado.'),
                ]);
            }

            $listUnitPrice = $this->pricingService->resolveListUnitPrice($variant);

            if ($listUnitPrice === null) {
                throw ValidationException::withMessages([
                    'items' => __('El producto :name no tiene precio de venta configurado.', [
                        'name' => $variant->display_name,
                    ]),
                ]);
            }

            $pricing = $this->pricingService->resolveItemPricing(
                $listUnitPrice,
                isset($item['price_adjustment_pct']) ? (string) $item['price_adjustment_pct'] : null,
                isset($item['unit_price']) ? (string) $item['unit_price'] : null,
            );

            $quantity = (string) $item['quantity'];
            $subtotal = $this->pricingService->calculateLineSubtotal($quantity, $pricing['unit_price']);

            $prepared[] = [
                'product_id' => (int) $item['product_id'],
                'product_variant_id' => (int) $item['product_variant_id'],
                'type' => $item['type'] ?? null,
                'description' => $item['description'] ?? $variant->product?->description ?? $variant->product?->name,
                'color' => $item['color'] ?? null,
                'quantity' => $quantity,
                'list_unit_price' => $pricing['list_unit_price'],
                'price_adjustment_pct' => $pricing['price_adjustment_pct'],
                'unit_price' => $pricing['unit_price'],
                'subtotal' => $subtotal,
            ];
        }

        return $prepared;
    }

    /**
     * Crea el pedido «Por aprobar» y avisa a quien aprueba, aquí y no en quien llama: todo pedido que nace de una
     * cotización avisa, venga de donde venga. `$actor` es quien convierte (no recibe su propio aviso).
     *
     * @param  array<string, mixed>  $data
     */
    public function convertToOrder(Quotation $quotation, array $data, ?User $actor = null): SalesOrder
    {
        return DB::transaction(function () use ($quotation, $data, $actor): SalesOrder {
            $lockedQuotation = Quotation::query()->where('id', $quotation->id)->lockForUpdate()->first();

            if ($lockedQuotation?->status !== QuotationStatus::Accepted) {
                throw ValidationException::withMessages([
                    'status' => __('Solo se pueden convertir cotizaciones aceptadas.'),
                ]);
            }

            if ($lockedQuotation?->convert_to_order_id !== null) {
                throw ValidationException::withMessages([
                    'status' => __('Esta cotización ya fue convertida en un pedido.'),
                ]);
            }

            $lockedQuotation->loadMissing('items');

            if ($lockedQuotation->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'status' => __('La cotización no tiene productos para convertir en pedido.'),
                ]);
            }

            $order = SalesOrder::create([
                'client_id' => $lockedQuotation->client_id,
                // Todo pedido nace por aprobar, también el que viene de una cotización.
                'status' => SalesOrderStatus::PendingApproval,
                'priority' => $data['priority'],
                'required_date' => $data['required_date'],
                'notes' => $data['notes'] ?? null,
                'client_business_name' => $lockedQuotation->client_business_name,
                'client_nit' => $lockedQuotation->client_nit,
                'client_contact_name' => $lockedQuotation->client_contact_name,
                'client_phone' => $lockedQuotation->client_phone,
                'shipping_address' => $data['shipping_address'] ?? null,
                'quotation_id' => $lockedQuotation->id,

                /**
                 * Business Rule: The order creator is the quotation's original
                 * creator, not the user performing the conversion. This ensures
                 * the commercial responsible for the client relationship
                 * remains the order owner.
                 */
                'created_by' => $lockedQuotation->created_by,
            ]);

            foreach ($lockedQuotation->items as $item) {
                // Sin auditoría por línea: el pedido ya registra su creación (`SalesOrderItem::$recordEvents`).
                $order->items()->make([
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $item->quantity,
                    // El color que pidió el cliente pasa al pedido (3.4).
                    'color' => $item->color,
                ])->disableLogging()->save();
            }

            $lockedQuotation->update(['convert_to_order_id' => $order->id]);
            $this->notifier->awaitingApproval($order, $actor);

            return $order->load(['client', 'creator', 'items.product', 'items.productVariant']);
        });
    }

    private function generateQuotationNumber(): int
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(801339)');
        }

        $startNumber = (int) config('quotation.start_number', 1);
        $lastNumber = Quotation::query()->max('quotation_number');

        // Igual que el lote de la OP: subir el número inicial surte efecto aunque ya existan cotizaciones (por ejemplo,
        // de prueba), y bajarlo nunca repite un número.
        return $lastNumber === null ? $startNumber : max((int) $lastNumber + 1, $startNumber);
    }

    /**
     * Catálogo del formulario: productos y presentaciones activos, más los que la cotización ya usa al editarla.
     *
     * @param  array{client_id: int|null, product_ids: array<int, int>, variant_ids: array<int, int>}|null  $kept
     * @return array<int, array<string, mixed>>
     */
    public function catalogProducts(?array $kept = null): array
    {
        $keptProductIds = $kept['product_ids'] ?? [];
        $keptVariantIds = $kept['variant_ids'] ?? [];

        return Product::query()
            ->with([
                'variants' => fn ($query) => $query
                    ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $keptVariantIds))
                    ->orderedByPresentation(),
            ])
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $keptProductIds))
            ->orderBy('name')
            ->get(['id', 'name', 'description', 'sales_margin'])
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'description' => $product->description,
                'variants' => $product->variants->map(function (ProductVariant $variant) {
                    $listPrice = $this->pricingService->resolveListUnitPrice($variant);

                    return [
                        'id' => $variant->id,
                        'presentation_label' => $variant->presentation_label,
                        'presentation_value' => $variant->presentation_value,
                        'sales_price' => $listPrice !== null ? (float) $listPrice : null,
                    ];
                }),
            ])
            ->all();
    }
}
