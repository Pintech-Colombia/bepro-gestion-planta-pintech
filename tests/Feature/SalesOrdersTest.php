<?php

declare(strict_types=1);

use App\Enums\SalesOrderPriority;
use App\Enums\SalesOrderStatus;
use App\Enums\SystemRole;
use App\Models\Client;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Support\EnumOptions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

function createTestProduct(): array
{
    $category = ProductCategory::create(['name' => 'Test Category']);
    $uom = UnitOfMeasure::create(['code' => 'U', 'name' => 'Unidad', 'symbol' => 'u']);

    $product = Product::create([
        'name' => 'Test Product',
        'category_id' => $category->id,
        'unit_of_measure_id' => $uom->id,
        'is_active' => true,
    ]);

    $variant = ProductVariant::create([
        'product_id' => $product->id,
        'code' => 'VAR-001',
        'presentation_label' => 'Test Variant',
        'presentation_value' => 1,
        'unit_of_measure_id' => $uom->id,
        'is_active' => true,
    ]);

    return [$product, $variant];
}

it('allows comercial to create a sales order', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    $client = Client::factory()->create();
    [$product, $variant] = createTestProduct();

    $this->actingAs($user)
        ->post(route('sales-orders.store'), [
            'client_id' => $client->id,
            'priority' => 'high',
            'shipping_address' => 'Calle 1 # 2-3, Cali',
            'required_date' => now()->addDays(5)->format('Y-m-d'),
            'estimated_delivery_date' => now()->addDays(10)->format('Y-m-d'),
            'notes' => 'Pedido urgente',
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_variant_id' => $variant->id,
                    'quantity' => 10,
                ],
            ],
        ])
        ->assertRedirect();

    $order = SalesOrder::latest()->first();
    expect($order)->not->toBeNull();
    expect($order->client_id)->toBe($client->id);
    expect($order->created_by)->toBe($user->id);
    expect($order->notes)->toBe('Pedido urgente');
    // La fecha estimada la pone quien responde al cliente, después: aquí se ignora.
    expect($order->estimated_delivery_date)->toBeNull();
    expect($order->items)->toHaveCount(1);
});

// 3.4: en un pedido directo el comercial escribe el color por línea (opcional).
it('stores the color of each line of a direct order, empty as null', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);
    $client = Client::factory()->create();
    [$product, $variant] = createTestProduct();

    $this->actingAs($user)
        ->post(route('sales-orders.store'), [
            'client_id' => $client->id,
            'priority' => 'medium',
            'shipping_address' => 'Calle 1 # 2-3, Cali',
            'required_date' => now()->addDays(5)->format('Y-m-d'),
            'items' => [
                ['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 4, 'color' => 'RAL 3020'],
                ['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 2, 'color' => ''],
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $order = SalesOrder::latest('id')->first();
    expect($order->items()->orderBy('id')->pluck('color')->all())->toBe(['RAL 3020', null]);

    $this->get(route('sales-orders.show', $order))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('order.items.0.color', 'RAL 3020')
            ->where('order.items.1.color', null));
});

it('rejects a line color longer than 100 characters', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);
    $client = Client::factory()->create();
    [$product, $variant] = createTestProduct();

    $this->actingAs($user)
        ->post(route('sales-orders.store'), [
            'client_id' => $client->id,
            'priority' => 'medium',
            'required_date' => now()->addDays(5)->format('Y-m-d'),
            'items' => [
                ['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 4, 'color' => str_repeat('R', 101)],
            ],
        ])
        ->assertSessionHasErrors('items.0.color');

    expect(SalesOrder::query()->count())->toBe(0);
});

it('validates required fields when creating a sales order', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    $this->actingAs($user)
        ->post(route('sales-orders.store'), [])
        ->assertSessionHasErrors(['client_id', 'priority', 'required_date', 'items']);
});

it('allows comercial to view their own orders', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    $order = SalesOrder::factory()->create([
        'created_by' => $user->id,
        'required_date' => '2026-12-01',
        'shipping_address' => 'Calle 10 # 20-30, Cali',
    ]);

    $this->actingAs($user)
        ->get(route('sales-orders.index'))
        ->assertOk();

    $this->actingAs($user)
        ->get(route('sales-orders.show', ['sales_order' => $order, 'return_to' => '/sales-orders?status=pending']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('SalesOrders/Show')
            ->where('order.required_date', '2026-12-01')
            ->where('order.shipping_address', 'Calle 10 # 20-30, Cali')
            ->where('order.creator.name', $user->name)
            ->where('priorityOptions', EnumOptions::for(SalesOrderPriority::cases()))
            ->where('returnTo', '/sales-orders?status=pending')
        );
});

it('sends priority options on sales order create', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    $this->actingAs($user)
        ->get(route('sales-orders.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('SalesOrders/Create')
            ->where('priorityOptions', EnumOptions::for(SalesOrderPriority::cases()))
        );
});

it('prevents comercial from viewing other users orders', function () {
    $userA = User::factory()->create();
    $userA->assignRole(SystemRole::Commercial->value);

    $userB = User::factory()->create();
    $userB->assignRole(SystemRole::Commercial->value);

    $order = SalesOrder::factory()->create(['created_by' => $userB->id]);

    $this->actingAs($userA)
        ->get(route('sales-orders.show', $order))
        ->assertForbidden();
});

it('allows admin to access sales orders', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $order = SalesOrder::factory()->create();

    $this->actingAs($admin)
        ->get(route('sales-orders.index'))
        ->assertOk();

    $this->actingAs($admin)
        ->get(route('sales-orders.show', $order))
        ->assertOk();
});

it('exposes viewQuotation permission on order linked to quotation', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $comercial = User::factory()->create();
    $comercial->assignRole(SystemRole::Commercial->value);

    $quotation = Quotation::factory()->create(['created_by' => $comercial->id]);
    $order = SalesOrder::factory()->create(['quotation_id' => $quotation->id, 'created_by' => $comercial->id]);

    $this->actingAs($admin)
        ->get(route('sales-orders.show', $order))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can.viewQuotation', true)
            // El enlace dice «Cotización No. N»: hace falta el número, no solo el id.
            ->where('order.quotation.id', $quotation->id)
            ->where('order.quotation.quotation_number', $quotation->quotation_number)
        );

    $this->actingAs($comercial)
        ->get(route('sales-orders.show', $order))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can.viewQuotation', true)
        );
});

it('hides the linked quotation from a user who cannot view it', function () {
    $comercial = User::factory()->create();
    $comercial->assignRole(SystemRole::Commercial->value);

    $produccion = User::factory()->create();
    $produccion->assignRole(SystemRole::Production->value);

    $quotation = Quotation::factory()->create(['created_by' => $comercial->id]);
    $order = SalesOrder::factory()->create(['quotation_id' => $quotation->id, 'created_by' => $comercial->id]);

    // Producción ve todos los pedidos pero no las cotizaciones: ni el enlace ni el número de la cotización.
    $this->actingAs($produccion)
        ->get(route('sales-orders.show', $order))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can.viewQuotation', false)
            ->where('order.quotation', null)
        );
});

it('allows produccion to update sales order status', function (SalesOrderStatus $from, SalesOrderStatus $to) {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Production->value);

    $order = SalesOrder::factory()->create(['status' => $from]);

    $this->actingAs($user)
        ->patch(route('sales-orders.update-status', $order), [
            'status' => $to->value,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($order->fresh()->status)->toBe($to);
})->with([
    'arranca' => [SalesOrderStatus::Pending, SalesOrderStatus::InProgress],
    'queda lista' => [SalesOrderStatus::InProgress, SalesOrderStatus::Ready],
    'se entrega' => [SalesOrderStatus::Ready, SalesOrderStatus::Delivered],
    'se cancela en progreso' => [SalesOrderStatus::InProgress, SalesOrderStatus::Cancelled],
]);

it('lets comercial edit an own order but not set its estimated delivery date', function () {
    $user = userWithRole(SystemRole::Commercial);
    $order = SalesOrder::factory()->create([
        'created_by' => $user->id,
        'status' => SalesOrderStatus::PendingApproval,
        'estimated_delivery_date' => null,
        'notes' => null,
    ]);

    $this->actingAs($user)
        ->patch(route('sales-orders.update', $order), ['estimated_delivery_date' => now()->addDays(10)->format('Y-m-d')])
        ->assertSessionHasErrors('estimated_delivery_date');
    expect($order->fresh()->estimated_delivery_date)->toBeNull();

    $this->actingAs($user)
        ->patch(route('sales-orders.update', $order), ['notes' => 'Llamar antes de entregar'])
        ->assertSessionHasNoErrors();
    expect($order->fresh()->notes)->toBe('Llamar antes de entregar');
});

it('prevents produccion from editing order data', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Production->value);

    $order = SalesOrder::factory()->pending()->create(['priority' => 'low']);

    $this->actingAs($user)
        ->patch(route('sales-orders.update', $order), ['priority' => 'high'])
        ->assertForbidden();

    expect($order->fresh()->priority->value)->toBe('low');
});

it('allows admin to edit data of a pending order without touching its status', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $order = SalesOrder::factory()->pending()->create(['priority' => 'low']);

    $this->actingAs($admin)
        ->patch(route('sales-orders.update', $order), [
            'priority' => 'high',
            'status' => 'in_progress',
        ])
        ->assertRedirect();

    $order->refresh();
    expect($order->priority->value)->toBe('high')
        ->and($order->status->value)->toBe('pending');
});

it('prevents editing order data once the order is in progress', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $order = SalesOrder::factory()->create(['status' => 'in_progress', 'priority' => 'low']);

    $this->actingAs($admin)
        ->patch(route('sales-orders.update', $order), ['priority' => 'high'])
        ->assertForbidden();

    expect($order->fresh()->priority->value)->toBe('low');
});

it('sends the next status transitions with their tone on sales order show', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Production->value);

    $order = SalesOrder::factory()->pending()->create();

    // Con `tone`: la pantalla confirma en rojo la que anula el pedido (Cancelado).
    $this->actingAs($user)
        ->get(route('sales-orders.show', $order))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('SalesOrders/Show')
            ->where('statusTransitions', EnumOptions::for(SalesOrderStatus::Pending->nextTransitions()))
            ->where('statusTransitions.1.tone', 'danger')
        );
});

it('saves every field of the edit data dialog, including the shipping address', function () {
    $admin = User::factory()->create();
    $admin->assignRole(SystemRole::Admin->value);

    $order = SalesOrder::factory()->pending()->create([
        'priority' => 'low',
        'shipping_address' => 'Calle 1 # 2-3, Cali',
    ]);

    $this->actingAs($admin)
        ->patch(route('sales-orders.update', $order), [
            'priority' => 'high',
            'estimated_delivery_date' => '',
            'shipping_address' => 'Carrera 50 # 10-20, Bodega 3, Yumbo',
            'client_contact_name' => 'Ana Pérez',
            'client_phone' => '3001234567',
            'notes' => 'Entregar en portería.',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $order->refresh();
    expect($order->priority->value)->toBe('high')
        ->and($order->shipping_address)->toBe('Carrera 50 # 10-20, Bodega 3, Yumbo')
        ->and($order->client_contact_name)->toBe('Ana Pérez')
        ->and($order->notes)->toBe('Entregar en portería.');
});

it('rejects an empty shipping address in the edit data dialog', function () {
    $admin = User::factory()->create();
    $admin->assignRole(SystemRole::Admin->value);

    $order = SalesOrder::factory()->pending()->create(['shipping_address' => 'Calle 1 # 2-3, Cali']);

    $this->actingAs($admin)
        ->patch(route('sales-orders.update', $order), ['shipping_address' => ''])
        ->assertSessionHasErrors(['shipping_address']);

    expect($order->fresh()->shipping_address)->toBe('Calle 1 # 2-3, Cali');
});

it('lets the edit data dialog save an order without shipping address when the address is not sent', function () {
    $admin = User::factory()->create();
    $admin->assignRole(SystemRole::Admin->value);

    // Un pedido viejo puede no tener dirección: la columna acepta vacío. El diálogo solo la manda si el usuario la
    // cambió, así que cambiar la prioridad no exige inventar una dirección.
    $order = SalesOrder::factory()->pending()->create([
        'priority' => 'low',
        'shipping_address' => null,
    ]);

    $this->actingAs($admin)
        ->patch(route('sales-orders.update', $order), [
            'priority' => 'high',
            'estimated_delivery_date' => '',
            'client_contact_name' => '',
            'client_phone' => '',
            'notes' => '',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $order->refresh();
    expect($order->priority->value)->toBe('high')
        ->and($order->shipping_address)->toBeNull();
});

it('prevents invalid status transitions', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Production->value);

    $order = SalesOrder::factory()->pending()->create();

    $this->actingAs($user)
        ->patch(route('sales-orders.update-status', $order), [
            'status' => 'delivered',
        ])
        ->assertSessionHasErrors(['status']);
});

it('prevents produccion from accessing sales order create', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Production->value);

    $this->actingAs($user)
        ->get(route('sales-orders.create'))
        ->assertForbidden();
});

it('rejects orders for inactive clients', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    $client = Client::factory()->create(['is_active' => false]);
    [$product, $variant] = createTestProduct();

    $this->actingAs($user)
        ->post(route('sales-orders.store'), [
            'client_id' => $client->id,
            'priority' => 'medium',
            'required_date' => now()->addDays(5)->format('Y-m-d'),
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_variant_id' => $variant->id,
                    'quantity' => 5,
                ],
            ],
        ])
        ->assertSessionHasErrors(['client_id']);
});

it('rejects orders with an inactive product or presentation', function (string $inactive, string $errorKey) {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    $client = Client::factory()->create();
    [$product, $variant] = createTestProduct();
    ($inactive === 'product' ? $product : $variant)->update(['is_active' => false]);

    $this->actingAs($user)
        ->post(route('sales-orders.store'), [
            'client_id' => $client->id,
            'priority' => 'medium',
            'required_date' => now()->addDays(5)->format('Y-m-d'),
            'items' => [
                [
                    'product_id' => $product->id,
                    'product_variant_id' => $variant->id,
                    'quantity' => 5,
                ],
            ],
        ])
        ->assertSessionHasErrors([$errorKey]);

    expect(SalesOrder::query()->count())->toBe(0);
})->with([
    'producto' => ['product', 'items.0.product_id'],
    'presentación' => ['variant', 'items.0.product_variant_id'],
]);

it('prevents comercial from updating sales order status', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    $order = SalesOrder::factory()->create();

    $this->actingAs($user)
        ->patch(route('sales-orders.update-status', $order), [
            'status' => 'in_progress',
        ])
        ->assertForbidden();
});

it('prevents operador from accessing sales order routes', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Operator->value);

    $this->actingAs($user)
        ->get(route('sales-orders.index'))
        ->assertForbidden();
});

it('saves client snapshot data on order creation', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    $client = Client::factory()->create();
    [$product, $variant] = createTestProduct();

    $this->actingAs($user)
        ->post(route('sales-orders.store'), [
            'client_id' => $client->id,
            'priority' => 'low',
            'shipping_address' => 'Calle 1 # 2-3, Cali',
            'client_business_name' => $client->business_name,
            'client_nit' => $client->nit,
            'client_contact_name' => 'Pedido Contact',
            'client_phone' => '555-9999',
            'required_date' => now()->addDays(5)->format('Y-m-d'),
            'items' => [
                ['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 5],
            ],
        ])
        ->assertRedirect();

    $order = SalesOrder::latest()->first();
    expect($order->client_business_name)->toBe($client->business_name);
    expect($order->client_nit)->toBe($client->nit);
    expect($order->client_contact_name)->toBe('Pedido Contact');
    expect($order->client_phone)->toBe('555-9999');
});

it('filters orders by status', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    SalesOrder::factory()->pending()->create(['created_by' => $user->id]);
    SalesOrder::factory()->delivered()->create(['created_by' => $user->id]);

    $this->actingAs($user)
        ->get(route('sales-orders.index', ['status' => 'pending']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('orders.data', 1)
            ->where('orders.data.0.status', 'pending')
        );
});

it('does not expose product costs or creator contact data on the sales order screens', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);

    [$product, $variant] = createTestProduct();
    $product->forceFill([
        'current_cost' => 50,
        'cif_percentage' => 20,
        'price_threshold' => 5,
        'sales_margin' => 30,
    ])->save();

    $order = SalesOrder::factory()->create(['created_by' => $user->id, 'status' => 'pending']);
    SalesOrderItem::create([
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'product_variant_id' => $variant->id,
        'quantity' => 5,
    ]);

    $this->actingAs($user)
        ->get(route('sales-orders.show', $order))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('order.items.0.product.name', 'TEST PRODUCT')
            ->missing('order.items.0.product.current_cost')
            ->missing('order.items.0.product.cif_percentage')
            ->missing('order.items.0.product.price_threshold')
            ->missing('order.items.0.product.sales_margin')
            ->missing('order.items.0.product_variant.current_cost')
            ->where('order.creator.name', $user->name)
            ->missing('order.creator.email'));

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)
        ->get(route('sales-orders.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('orders.data.0.creator.name', $user->name)
            ->missing('orders.data.0.creator.email')
            ->missing('orders.data.0.client.nit'));
});

// Auditoría 3.6, PR 5: PV-04. Los IDs llegaban crudos al `exists` y a la consulta de la presentación: 500 en PostgreSQL.
it('rejects client, product and presentation ids that are not integers with a field error', function (string $field, mixed $id) {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Commercial->value);
    $client = Client::factory()->create();
    [$product, $variant] = createTestProduct();

    $payload = [
        'client_id' => $client->id,
        'priority' => 'high',
        'required_date' => plantToday(),
        'items' => [['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 2]],
    ];
    data_set($payload, $field, $id);

    $this->actingAs($user)
        ->post(route('sales-orders.store'), $payload)
        ->assertSessionHasErrors($field);

    expect(SalesOrder::query()->count())->toBe(0);
})->with([
    'cliente' => ['client_id'],
    'producto' => ['items.0.product_id'],
    'presentación' => ['items.0.product_variant_id'],
])->with([
    'texto' => ['abc'],
    'decimal' => ['1.5'],
    'mayor que un bigint' => ['9223372036854775808'],
]);

it('keeps return_to when changing the status of an order', function () {
    $user = User::factory()->create();
    $user->assignRole(SystemRole::Production->value);

    $order = SalesOrder::factory()->pending()->create();

    $this->actingAs($user)
        ->patch(route('sales-orders.update-status', ['sales_order' => $order, 'return_to' => '/sales-orders?status=pending']), [
            'status' => 'in_progress',
        ])
        ->assertRedirect(route('sales-orders.show', ['sales_order' => $order, 'return_to' => '/sales-orders?status=pending']));
});
