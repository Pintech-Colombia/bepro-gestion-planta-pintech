<?php

declare(strict_types=1);

use App\Enums\FinishedInventoryMovementReason;
use App\Enums\QuotationStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SystemRole;
use App\Models\Client;
use App\Models\FinishedInventoryMovement;
use App\Models\FinishedProductBatch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\UnitOfMeasure;
use App\Services\FinishedInventory\FinishedInventoryMovementService;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

/*
 * Un producto que no se vende (una pasta que solo va dentro de otros): no se le ofrece a un cliente, pero se formula, se
 * produce y tiene inventario y costo como cualquiera. Los documentos que ya lo tenían conservan su línea.
 */

beforeEach(function (): void {
    $this->admin = actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $this->client = Client::factory()->create();
    $this->paint = ProductVariant::factory()->create(['current_price' => 100]);
    $this->paste = ProductVariant::factory()->create(['current_price' => 100]);
    $this->paste->product->update(['is_for_sale' => false]);
});

/** @return array<string, mixed> */
function notForSaleQuotation(int $clientId, ProductVariant $variant): array
{
    return [
        'client_id' => $clientId,
        'iva_percentage' => 19,
        'items' => [[
            'product_id' => $variant->product_id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'price_adjustment_pct' => 0,
        ]],
    ];
}

it('is for sale unless the form unchecks it, and the change is audited', function (): void {
    $payload = [
        'name' => 'Pasta azul',
        'category_id' => ProductCategory::factory()->create()->id,
        'unit_of_measure_id' => UnitOfMeasure::factory()->create()->id,
        'cif_percentage' => '20',
        'price_threshold' => '3',
    ];

    $this->post(route('products.store'), $payload)->assertSessionHasNoErrors();
    $product = Product::query()->where('name', 'PASTA AZUL')->sole();
    expect($product->is_for_sale)->toBeTrue();

    $this->put(route('products.update', $product), [...$payload, 'is_for_sale' => false])->assertSessionHasNoErrors();
    expect($product->fresh()->is_for_sale)->toBeFalse()
        ->and(Activity::query()->forSubject($product)->latest('id')->first()->properties['attributes'])
        ->toBe(['is_for_sale' => false]);
});

it('leaves it out of what is offered to a client, and keeps it in costs', function (): void {
    $only = fn ($products): bool => collect($products)->pluck('id')->all() === [$this->paint->product_id];

    $this->get(route('prices.index'))->assertInertia(fn (Assert $page) => $page->where('products.data', $only));
    $this->get(route('quotations.create'))->assertInertia(fn (Assert $page) => $page->where('products', $only));
    $this->get(route('sales-orders.create'))->assertInertia(fn (Assert $page) => $page->where('products', $only));

    $this->get(route('admin.costs.index'))->assertInertia(fn (Assert $page) => $page
        ->where('products.data', fn ($products): bool => collect($products)->firstWhere('id', $this->paste->product_id)['is_for_sale'] === false));
    $this->get(route('production-orders.create'))->assertInertia(fn (Assert $page) => $page
        ->where('products', fn ($products): bool => collect($products)->contains('id', $this->paste->product_id)));
});

it('is rejected by the server in a new quotation and a new sales order', function (): void {
    $this->post(route('quotations.store'), notForSaleQuotation($this->client->id, $this->paste))
        ->assertSessionHasErrors('items.0.product_id');
    $this->post(route('sales-orders.store'), notForSaleQuotation($this->client->id, $this->paste))
        ->assertSessionHasErrors('items.0.product_id');

    $this->post(route('quotations.store'), notForSaleQuotation($this->client->id, $this->paint))
        ->assertSessionHasNoErrors();
});

it('keeps the line of a draft quotation and an open order that already had it', function (): void {
    $quotation = Quotation::factory()->create(['client_id' => $this->client->id, 'created_by' => $this->admin->id, 'status' => QuotationStatus::Draft]);
    QuotationItem::factory()->create(['quotation_id' => $quotation->id, 'product_id' => $this->paste->product_id, 'product_variant_id' => $this->paste->id]);

    $this->put(route('quotations.update', $quotation), notForSaleQuotation($this->client->id, $this->paste))
        ->assertSessionHasNoErrors();

    $order = SalesOrder::factory()->create(['client_id' => $this->client->id, 'created_by' => $this->admin->id, 'status' => SalesOrderStatus::PendingApproval->value]);
    SalesOrderItem::factory()->create(['sales_order_id' => $order->id, 'product_id' => $this->paste->product_id, 'product_variant_id' => $this->paste->id, 'quantity' => 1]);

    $this->put(route('sales-orders.items.update', $order), [
        'lines_version' => $order->linesVersion(),
        'items' => [['product_id' => $this->paste->product_id, 'product_variant_id' => $this->paste->id, 'quantity' => 5, 'color' => null]],
    ])->assertSessionHasNoErrors();

    expect($order->items()->sole()->quantity)->toBe(5);
});

it('leaves the warehouse by any reason but a sale', function (): void {
    $order = ProductionOrder::factory()->create(['product_id' => $this->paste->product_id]);
    $batch = FinishedProductBatch::create([
        'product_id' => $this->paste->product_id,
        'product_variant_id' => $this->paste->id,
        'production_order_id' => $order->id,
        'initial_quantity' => 10,
        'entry_date' => plantToday(),
    ]);
    app(FinishedInventoryMovementService::class)->registerEntry($batch->id, $order->warehouse_id, '10', FinishedInventoryMovementReason::Production, $this->admin->id);

    $exit = fn (string $reason) => $this->post(route('finished-inventory-movements.store'), [
        'finished_product_batch_id' => $batch->id,
        'warehouse_id' => $order->warehouse_id,
        'type' => 'exit',
        'reason' => $reason,
        'quantity' => 1,
        'movement_date' => plantToday(),
    ]);

    $exit('sale')->assertSessionHasErrors('reason');
    $exit('sample')->assertSessionHasNoErrors();

    expect(FinishedInventoryMovement::query()->where('type', 'exit')->sole()->reason)->toBe(FinishedInventoryMovementReason::Sample);

    $this->paste->product->update(['is_for_sale' => true]);
    $exit('sale')->assertSessionHasNoErrors();
});
