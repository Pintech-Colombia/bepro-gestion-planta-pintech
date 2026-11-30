<?php

declare(strict_types=1);

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\Permission;
use App\Enums\ProductionOrderStatus;
use App\Enums\QuotationStatus;
use App\Enums\QuotationValidity;
use App\Enums\SalesOrderStatus;
use App\Enums\SystemRole;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Formula;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\Quotation;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\SalesOrder;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $systemUser = User::factory()->create();

    $this->unit = UnitOfMeasure::create([
        'code' => 'KG',
        'name' => 'Kilogramo',
        'symbol' => 'kg',
        'is_active' => true,
    ]);

    $this->category = ProductCategory::create([
        'code' => 'CAT',
        'name' => 'Categoría',
        'is_active' => true,
    ]);

    $this->product = Product::create([
        'name' => 'Producto Test',
        'category_id' => $this->category->id,
        'unit_of_measure_id' => $this->unit->id,
        'is_active' => true,
    ]);

    $this->warehouse = Warehouse::create([
        'name' => 'Bodega',
        'city' => 'Cali',
        'type' => 'factory',
        'is_active' => true,
    ]);

    $rawMaterialCategory = RawMaterialCategory::create([
        'name' => 'MP Cat',
        'is_active' => true,
    ]);

    $rawMaterial = RawMaterial::create([
        'code' => 'RM-DASH',
        'category_id' => $rawMaterialCategory->id,
        'unit_of_measure_id' => $this->unit->id,
        'minimum_stock' => 10,
        'alert_days_before_expiry' => 30,
        'is_active' => true,
    ]);

    $formula = Formula::create([
        'product_id' => $this->product->id,
        'version' => 1,
        'is_active' => true,
        'created_by' => $systemUser->id,
    ]);

    ProductionOrder::create([
        'order_number' => 'OP-2026-0001',
        'lot_number' => fake()->unique()->numberBetween(100000, 999999),
        'product_id' => $this->product->id,
        'formula_id' => $formula->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 100,
        'status' => ProductionOrderStatus::Pending,
        'planned_date' => now()->toDateString(),
        'created_by' => $systemUser->id,
    ]);

    ProductionOrder::create([
        'order_number' => 'OP-2026-0002',
        'lot_number' => fake()->unique()->numberBetween(100000, 999999),
        'product_id' => $this->product->id,
        'formula_id' => $formula->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 50,
        'status' => ProductionOrderStatus::InProgress,
        'planned_date' => now()->toDateString(),
        'created_by' => $systemUser->id,
    ]);

    ProductionOrder::create([
        'order_number' => 'OP-2026-0003',
        'lot_number' => fake()->unique()->numberBetween(100000, 999999),
        'product_id' => $this->product->id,
        'formula_id' => $formula->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 200,
        'status' => ProductionOrderStatus::PendingReview,
        'planned_date' => now()->addDay()->toDateString(),
        'created_by' => $systemUser->id,
    ]);

    Alert::factory()->create([
        'type' => AlertType::StockBajo,
        'raw_material_id' => $rawMaterial->id,
        'severity' => AlertSeverity::Alta,
        'message' => 'Stock bajo de prueba',
    ]);
});

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('admin sees the blocks of every area it has permission for, without catalog counts', function () {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Dashboard/Index')
            ->where('roleLabel', SystemRole::Admin->label())
            ->where('production_review.count', 1)
            ->has('production_review.orders', 1)
            ->where('production_open.pending', 1)
            ->where('production_open.in_progress', 1)
            ->has('production_open.orders', 2)
            ->where('alerts.stock_bajo', 1)
            ->has('recentAlerts', 1)
            ->has('sales_approval')
            ->has('production_month')
            ->missing('stats')
            ->missing('profile'));
});

test('production sees review, open orders and alerts, but not the approval queue', function () {
    actingAsRole(SystemRole::Production, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_review.count', 1)
            ->where('production_open.pending', 1)
            ->where('alerts.stock_bajo', 1)
            ->missing('sales_approval')
            ->missing('quotes'));
});

test('operator sees open orders and the month, without alerts or review', function () {
    actingAsRole(SystemRole::Operator, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_open.pending', 1)
            ->where('production_open.in_progress', 1)
            ->has('production_month')
            ->where('recentAlerts', [])
            ->missing('alerts')
            ->missing('production_review'));
});

test('commercial sees its quotations and orders, not production', function () {
    $comercial = userWithRole(SystemRole::Commercial, ['email_verified_at' => now()]);
    $client = Client::create(['business_name' => 'Cliente Test', 'nit' => '123456', 'is_active' => true]);

    Quotation::create([
        'client_id' => $client->id,
        'quotation_number' => 1,
        'status' => QuotationStatus::Draft,
        'subtotal' => 1000,
        'iva_percentage' => 19,
        'iva_amount' => 190,
        'total' => 1190,
        'created_by' => $comercial->id,
    ]);
    SalesOrder::create(['client_id' => $client->id, 'status' => SalesOrderStatus::Pending, 'created_by' => $comercial->id]);
    SalesOrder::create(['client_id' => $client->id, 'status' => SalesOrderStatus::InProgress, 'created_by' => $comercial->id]);

    $this->actingAs($comercial)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('quotes.active', 1)
            ->where('quotes.accepted', 0)
            ->where('sales_orders.open', 2)
            ->has('sales_orders.orders', 2)
            ->where('sales_orders.orders.0.client_name', 'Cliente Test')
            ->missing('production_open')
            ->missing('sales_approval'));
});

test('a role with permissions from two areas sees the blocks of both', function () {
    $this->seed(RolePermissionSeeder::class);
    Role::create(['name' => 'coordinador-operaciones', 'guard_name' => 'web'])->givePermissionTo([
        Permission::DashboardView->value,
        Permission::ProductionOrdersView->value,
        Permission::QuotationsViewOwn->value,
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->assignRole('coordinador-operaciones');

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('roleLabel', 'coordinador-operaciones')
            ->where('production_open.pending', 1)
            ->where('quotes.active', 0)
            ->missing('alerts')
            ->missing('sales_orders'));
});

test('a custom role without dashboard data gets no blocks instead of an error', function () {
    $this->seed(RolePermissionSeeder::class);
    Role::create(['name' => 'visitante', 'guard_name' => 'web'])
        ->givePermissionTo(Permission::DashboardView->value);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->assignRole('visitante');

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Dashboard/Index')
            ->missing('production_open')
            ->missing('quotes')
            ->missing('alerts'));
});

test('a role with view_all sees everyone\'s quotations and orders', function () {
    $this->seed(RolePermissionSeeder::class);
    Role::create(['name' => 'jefe-ventas', 'guard_name' => 'web'])->givePermissionTo([
        Permission::DashboardView->value,
        Permission::QuotationsViewAll->value,
        Permission::SalesOrdersViewAll->value,
    ]);

    $manager = User::factory()->create(['email_verified_at' => now()]);
    $manager->assignRole('jefe-ventas');
    $seller = User::factory()->create();
    $client = Client::create(['business_name' => 'Cliente Ventas', 'nit' => '900111', 'is_active' => true]);

    Quotation::create([
        'client_id' => $client->id,
        'quotation_number' => 2,
        'status' => QuotationStatus::Draft,
        'subtotal' => 100,
        'iva_percentage' => 19,
        'iva_amount' => 19,
        'total' => 119,
        'created_by' => $seller->id,
    ]);
    SalesOrder::create(['client_id' => $client->id, 'status' => SalesOrderStatus::Pending, 'created_by' => $seller->id]);

    $this->actingAs($manager)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('quotes.active', 1)
            ->where('sales_orders.open', 1)
            ->has('sales_orders.orders', 1));
});

test('users without the dashboard.view permission receive a 403', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertForbidden();
});

test('open orders list the ones returned by review first, with their reason', function () {
    ProductionOrder::query()->where('order_number', 'OP-2026-0002')->update(['rejection_reason' => 'Falta el registro de viscosidad']);
    actingAsRole(SystemRole::Operator, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_open.returned', 1)
            ->where('production_open.orders.0.order_number', 'OP-2026-0002')
            ->where('production_open.orders.0.rejection_reason', 'Falta el registro de viscosidad')
            ->where('production_open.orders.1.rejection_reason', null));
});

test('the approval queue counts awaiting and on hold orders, oldest first', function () {
    $client = Client::create(['business_name' => 'Cliente Cola', 'nit' => '800222', 'is_active' => true]);
    $creator = User::factory()->create();
    $older = SalesOrder::create(['client_id' => $client->id, 'status' => SalesOrderStatus::OnHold, 'created_by' => $creator->id, 'created_at' => now()->subDays(3)]);
    SalesOrder::create(['client_id' => $client->id, 'status' => SalesOrderStatus::PendingApproval, 'created_by' => $creator->id]);
    SalesOrder::create(['client_id' => $client->id, 'status' => SalesOrderStatus::Pending, 'created_by' => $creator->id]);

    actingAsRole(SystemRole::CommercialCoordination, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sales_approval.awaiting', 1)
            ->where('sales_approval.on_hold', 1)
            ->has('sales_approval.orders', 2)
            ->where('sales_approval.orders.0.id', $older->id));
});

test('orders in progress come by nearest required date, without the closed or unapproved ones', function () {
    $comercial = userWithRole(SystemRole::Commercial, ['email_verified_at' => now()]);
    $client = Client::create(['business_name' => 'Cliente Entregas', 'nit' => '600444', 'is_active' => true]);
    $order = fn (SalesOrderStatus $status, ?string $date) => SalesOrder::create([
        'client_id' => $client->id,
        'status' => $status,
        'required_date' => $date,
        'created_by' => $comercial->id,
    ]);

    $later = $order(SalesOrderStatus::Pending, now()->addDays(10)->toDateString());
    $sooner = $order(SalesOrderStatus::Ready, now()->addDays(2)->toDateString());
    $undated = $order(SalesOrderStatus::InProgress, null);
    $order(SalesOrderStatus::Delivered, now()->addDay()->toDateString());
    $order(SalesOrderStatus::PendingApproval, now()->addDay()->toDateString());

    $this->actingAs($comercial)
        ->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sales_orders.open', 3)
            ->where('sales_orders.orders.0.id', $sooner->id)
            ->where('sales_orders.orders.1.id', $later->id)
            ->where('sales_orders.orders.2.id', $undated->id));
});

test('expiring quotations are the sent ones whose validity ends within a week', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
    $comercial = userWithRole(SystemRole::Commercial, ['email_verified_at' => now()]);
    $client = Client::create(['business_name' => 'Cliente Vigencia', 'nit' => '700333', 'is_active' => true]);

    $quote = fn (int $number, QuotationStatus $status, string $date) => Quotation::create([
        'client_id' => $client->id,
        'client_business_name' => 'Cliente Vigencia',
        'quotation_number' => $number,
        'status' => $status,
        'quotation_date' => $date,
        'validity_days' => QuotationValidity::ThirtyDays,
        'subtotal' => 100,
        'iva_percentage' => 19,
        'iva_amount' => 19,
        'total' => 119,
        'created_by' => $comercial->id,
    ]);

    $quote(10, QuotationStatus::Sent, '2026-10-25');     // vence el 24 de noviembre: entra
    $quote(11, QuotationStatus::Sent, '2026-10-21');     // vence hoy, 20 de noviembre: entra
    $quote(12, QuotationStatus::Sent, '2026-11-10');     // vence el 10 de diciembre: todavía no
    $quote(13, QuotationStatus::Sent, '2026-10-15');     // venció el 14 de noviembre: ya no
    $quote(14, QuotationStatus::Draft, '2026-10-25');    // borrador: no se envió

    $this->actingAs($comercial)
        ->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('quotes.expiring', 2)
            ->where('quotes.expiring.0.quotation_number', 11)
            ->where('quotes.expiring.0.expires_on', '2026-11-20')
            ->where('quotes.expiring.1.quotation_number', 10)
            ->where('quotes.expiring.1.client_name', 'Cliente Vigencia'));
});

test('the month block averages the yield of the orders completed this plant month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
    $formula = Formula::query()->firstOrFail();
    $creator = User::query()->firstOrFail();

    foreach ([['OP-2026-0010', '2026-11-03', '98.50'], ['OP-2026-0011', '2026-11-20', '101.00'], ['OP-2026-0012', '2026-10-31', '50.00']] as [$number, $date, $yield]) {
        ProductionOrder::create([
            'order_number' => $number,
            'lot_number' => fake()->unique()->numberBetween(100000, 999999),
            'product_id' => $this->product->id,
            'formula_id' => $formula->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity' => 10,
            'status' => ProductionOrderStatus::Completed,
            'planned_date' => $date,
            'completion_date' => $date,
            'yield_percentage' => $yield,
            'created_by' => $creator->id,
        ]);
    }

    actingAsRole(SystemRole::Production, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_month.completed', 2)
            ->where('production_month.completed_today', 1)
            ->where('production_month.average_yield', '99.8'));
});

// «Hoy» es el día de planta: a las 8 p. m. del 14 en Bogotá ya es el 15 en UTC. La prueba lo protege si alguien vuelve
// a un `today()` en UTC.
test('completed today counts the plant day, not the UTC day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 01:00:00', 'UTC'));

    ProductionOrder::create([
        'order_number' => 'OP-2026-0004',
        'lot_number' => fake()->unique()->numberBetween(100000, 999999),
        'product_id' => $this->product->id,
        'formula_id' => Formula::query()->firstOrFail()->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 10,
        'status' => ProductionOrderStatus::Completed,
        'planned_date' => '2026-11-14',
        'completion_date' => '2026-11-14',
        'created_by' => User::query()->firstOrFail()->id,
    ]);

    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_month.completed_today', 1));
});
