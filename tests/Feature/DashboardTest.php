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
use App\Models\FinishedProductBatch;
use App\Models\FinishedProductBatchStock;
use App\Models\Formula;
use App\Models\InventoryBatch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderConsumptionReason;
use App\Models\ProductVariant;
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
        'type' => AlertType::LowStock,
        'raw_material_id' => $rawMaterial->id,
        'severity' => AlertSeverity::High,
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
            ->where('alerts.low_stock', 1)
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
            ->where('alerts.low_stock', 1)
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

test('whoever only sees their own records gets no figures from another seller', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
    // Con `sales_orders.approve`, que Comercial no tiene, para medir también la cola de aprobación.
    $user = userWithPermissions([
        Permission::DashboardView,
        Permission::QuotationsViewOwn,
        Permission::SalesOrdersViewOwn,
        Permission::SalesOrdersApprove,
    ]);
    $seller = User::factory()->create();

    // Una enviada que vence el 24 de noviembre, una aceptada este mes, un pedido en curso y otro por aprobar: de otra persona.
    Quotation::factory()->create(['created_by' => $seller->id, 'status' => QuotationStatus::Sent, 'quotation_date' => '2026-10-25']);
    Quotation::factory()->create(['created_by' => $seller->id, 'status' => QuotationStatus::Accepted, 'quotation_date' => '2026-11-05']);
    SalesOrder::factory()->create(['created_by' => $seller->id, 'status' => SalesOrderStatus::Pending]);
    SalesOrder::factory()->create(['created_by' => $seller->id, 'status' => SalesOrderStatus::PendingApproval]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('quotes.active', 0)
            ->where('quotes.accepted', 0)
            ->where('quotes.quoted_value.value', '0')
            ->has('quotes.expiring', 0)
            ->where('quotes_trend.5', ['period' => '2026-11', 'quoted' => '0', 'accepted' => '0'])
            ->where('sales_orders.open', 0)
            ->has('sales_orders.orders', 0)
            ->where('sales_approval.awaiting', 0)
            ->has('sales_approval.orders', 0));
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

/**
 * OP completada con lo que salió y, si se pasa, lo planeado (galones, a 4 kg por galón).
 *
 * @param  array<string, mixed>  $attributes
 */
function dashboardCompletedOrder(string $number, string $date, string $gallons, ?string $planned = null, array $attributes = []): ProductionOrder
{
    $test = test();

    return ProductionOrder::create([
        'order_number' => $number,
        'lot_number' => fake()->unique()->numberBetween(100000, 999999),
        'product_id' => $test->product->id,
        'formula_id' => Formula::query()->firstOrFail()->id,
        'warehouse_id' => $test->warehouse->id,
        'quantity' => 10,
        'status' => ProductionOrderStatus::Completed,
        'planned_date' => $date,
        'completion_date' => $date,
        'yield_real_quantity' => $gallons,
        'kg_per_product_unit' => '4',
        'yield_theoretical_quantity' => $planned,
        'created_by' => User::query()->firstOrFail()->id,
        ...$attributes,
    ]);
}

test('the month figures compare kilograms, yield and overconsumption with the previous month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));

    $withReason = dashboardCompletedOrder('OP-2026-0010', '2026-11-03', '45', '50');
    dashboardCompletedOrder('OP-2026-0011', '2026-11-20', '5', '4');
    dashboardCompletedOrder('OP-2026-0012', '2026-10-31', '40', '50');
    ProductionOrderConsumptionReason::create([
        'production_order_id' => $withReason->id,
        'raw_material_id' => RawMaterial::query()->firstOrFail()->id,
        'reason' => 'Derrame en el tanque',
        'created_by' => User::query()->firstOrFail()->id,
    ]);

    actingAsRole(SystemRole::Production, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            // 200 kg contra 160: +25 %.
            ->where('production_month.kilograms.value', '200.0')
            ->where('production_month.kilograms.previous', '160.0')
            ->where('production_month.kilograms.change', '25.0')
            // 200 kg de 216 planeados: 92,6 % (el promedio de 90 % y 125 % diría 107,5 %), contra 80 %: +12,6 puntos.
            ->where('production_month.yield.value', '92.6')
            ->where('production_month.yield.change', '12.6')
            ->where('production_month.overconsumption.value', '1')
            // Sin sobreconsumo el mes anterior: no hay % que calcular.
            ->where('production_month.overconsumption.change', null));
});

test('an order is on time when the plant sent it to review by its planned date, whatever the review took', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
    $order = fn (string $number, string $completed, string $planned, ?string $submittedAt) => dashboardCompletedOrder($number, $completed, '10', attributes: [
        'planned_date' => $planned,
        'submitted_at' => $submittedAt,
    ]);

    $order('OP-2026-0050', '2026-11-12', '2026-11-10', '2026-11-10 15:00:00');  // la revisión tardó dos días: a tiempo
    $order('OP-2026-0051', '2026-11-10', '2026-11-10', '2026-11-11 03:00:00');  // 10 p. m. del 10 en Bogotá: a tiempo
    $order('OP-2026-0052', '2026-11-11', '2026-11-10', '2026-11-11 15:00:00');  // un día tarde
    $order('OP-2026-0053', '2026-11-13', '2026-11-12', null);                   // sin revisión, se mide por el cierre: tarde
    $order('OP-2026-0054', '2026-10-10', '2026-10-15', '2026-10-10 15:00:00');  // mes anterior, antes de la fecha

    actingAsRole(SystemRole::Production, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_month.completed', 4)
            ->where('production_month.completed_on_time', 2)
            ->where('production_month.on_time.value', '50.0')
            ->where('production_month.on_time.change', '-50.0')
            // Sin cantidad planeada guardada no hay rendimiento que medir.
            ->where('production_month.yield.value', null));
});

// El mes es el de planta: el 1 de diciembre a las 3 a. m. UTC todavía es 30 de noviembre en Bogotá.
test('the month figures use the plant month, not the UTC month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 03:00:00', 'UTC'));
    dashboardCompletedOrder('OP-2026-0013', '2026-11-30', '12.5');

    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_month.completed', 1)
            ->where('production_month.kilograms.value', '50.0'));
});

test('the production trend groups kilograms by day, week and month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
    dashboardCompletedOrder('OP-2026-0020', '2026-11-17', '10');   // martes
    dashboardCompletedOrder('OP-2026-0021', '2026-11-19', '15');   // jueves, misma semana
    dashboardCompletedOrder('OP-2026-0022', '2026-09-02', '2.5');

    actingAsRole(SystemRole::Operator, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('production_trend.days', 30)
            ->where('production_trend.days.29', ['period' => '2026-11-20', 'kilograms' => '0.0'])
            ->where('production_trend.days.27', ['period' => '2026-11-18', 'kilograms' => '0.0'])
            ->where('production_trend.days.26', ['period' => '2026-11-17', 'kilograms' => '40.0'])
            ->has('production_trend.weeks', 12)
            // La semana del lunes 16 suma las dos.
            ->where('production_trend.weeks.11', ['period' => '2026-11-16', 'kilograms' => '100.0'])
            ->has('production_trend.months', 12)
            ->where('production_trend.months.11', ['period' => '2026-11', 'kilograms' => '100.0'])
            ->where('production_trend.months.9', ['period' => '2026-09', 'kilograms' => '10.0']));
});

/**
 * Cotizaciones de un comercial, sin IVA: devuelve la función que las crea.
 */
function dashboardQuotes(User $seller): Closure
{
    $client = Client::create(['business_name' => 'Cliente Cifras', 'nit' => '500555', 'is_active' => true]);

    return fn (int $number, QuotationStatus $status, string $date, int $total = 100000, ?QuotationValidity $validity = null) => Quotation::create([
        'client_id' => $client->id,
        'quotation_number' => $number,
        'status' => $status,
        'quotation_date' => $date,
        'validity_days' => $validity,
        'subtotal' => $total,
        'iva_percentage' => 0,
        'iva_amount' => 0,
        'total' => $total,
        'created_by' => $seller->id,
    ]);
}

test('the commercial figures compare the quoted value with the previous month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
    $comercial = userWithRole(SystemRole::Commercial, ['email_verified_at' => now()]);
    $quote = dashboardQuotes($comercial);

    $quote(30, QuotationStatus::Accepted, '2026-11-05', 1000000);
    $quote(31, QuotationStatus::Sent, '2026-11-10', 500000);
    $quote(32, QuotationStatus::Rejected, '2026-11-12', 500000);
    $quote(33, QuotationStatus::Draft, '2026-11-15', 9000000);      // borrador: no cuenta
    $quote(34, QuotationStatus::Accepted, '2026-10-10', 1000000);

    $this->actingAs($comercial)
        ->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('quotes.quoted_value.value', '2000000')
            ->where('quotes.quoted_value.change', '100.0')
            // Ninguna terminó su validez todavía: ni la aceptada da un 100 % que nadie se ha ganado.
            ->where('quotes.closing_total', 0)
            ->where('quotes.closing_rate.value', null)
            ->has('quotes_trend', 6)
            ->where('quotes_trend.5', ['period' => '2026-11', 'quoted' => '2000000', 'accepted' => '1000000'])
            ->where('quotes_trend.4', ['period' => '2026-10', 'quoted' => '1000000', 'accepted' => '1000000'])
            ->missing('production_trend')
            ->missing('costs'));
});

test('the closing rate counts every quotation whose validity ended in the month, answered or not', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
    $comercial = userWithRole(SystemRole::Commercial, ['email_verified_at' => now()]);
    $quote = dashboardQuotes($comercial);

    // Terminaron en noviembre: 1 aceptada de 4.
    $quote(40, QuotationStatus::Accepted, '2026-10-02', validity: QuotationValidity::ThirtyDays);   // 1 de noviembre
    $quote(41, QuotationStatus::Rejected, '2026-10-05', validity: QuotationValidity::ThirtyDays);
    $quote(42, QuotationStatus::Sent, '2026-10-20', validity: QuotationValidity::ThirtyDays);       // ayer, sin respuesta
    $quote(43, QuotationStatus::Sent, '2026-09-10');                                                // sin validez: 60 días
    // Terminaron en octubre: 1 aceptada de 2.
    $quote(44, QuotationStatus::Accepted, '2026-10-01', validity: QuotationValidity::ThirtyDays);   // 31 de octubre
    $quote(45, QuotationStatus::Sent, '2026-08-02', validity: QuotationValidity::SixtyDays);        // 1 de octubre
    // No cuentan: siguen vigentes, son borradores o terminaron antes.
    $quote(46, QuotationStatus::Accepted, '2026-11-02', validity: QuotationValidity::ThirtyDays);
    $quote(47, QuotationStatus::Sent, '2026-10-21', validity: QuotationValidity::ThirtyDays);       // vence hoy
    $quote(48, QuotationStatus::Accepted, '2026-10-10');                                            // sin validez: 9 de diciembre
    $quote(49, QuotationStatus::Draft, '2026-10-05', validity: QuotationValidity::ThirtyDays);
    $quote(50, QuotationStatus::Accepted, '2026-08-01', validity: QuotationValidity::SixtyDays);    // 30 de septiembre

    $this->actingAs($comercial)
        ->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('quotes.closing_accepted', 1)
            ->where('quotes.closing_total', 4)
            ->where('quotes.closing_rate.value', '25.0')
            ->where('quotes.closing_rate.previous', '50.0')
            ->where('quotes.closing_rate.change', '-25.0'));
});

test('the cost figures value raw materials and finished products and need costs.view', function () {
    $rawMaterial = RawMaterial::query()->firstOrFail();
    InventoryBatch::factory()->create(['raw_material_id' => $rawMaterial->id, 'warehouse_id' => $this->warehouse->id, 'initial_quantity' => 10, 'remaining_quantity' => 4, 'unit_price' => '2500.5']);
    InventoryBatch::factory()->create(['raw_material_id' => $rawMaterial->id, 'warehouse_id' => $this->warehouse->id, 'initial_quantity' => 5, 'remaining_quantity' => 0, 'unit_price' => '9999']);

    // PT: 3 × 1.500,5 en una bodega y 2 en otra, un lote ya agotado y uno sin costo guardado.
    $variant = ProductVariant::factory()->create(['product_id' => $this->product->id]);
    $otherWarehouse = Warehouse::factory()->create();
    $lot = function (string $number, ?string $cost, array $stocks) use ($variant): void {
        $batch = FinishedProductBatch::create([
            'product_id' => $this->product->id,
            'product_variant_id' => $variant->id,
            'production_order_id' => dashboardCompletedOrder($number, '2026-01-10', '10')->id,
            'initial_quantity' => 10,
            'transfer_unit_cost' => $cost,
            'entry_date' => '2026-01-10',
        ]);

        foreach ($stocks as $warehouseId => $quantity) {
            FinishedProductBatchStock::create(['finished_product_batch_id' => $batch->id, 'warehouse_id' => $warehouseId, 'quantity' => $quantity]);
        }
    };
    $lot('OP-2026-0060', '1500.5', [$this->warehouse->id => 3, $otherWarehouse->id => 2]);
    $lot('OP-2026-0061', '9999', [$this->warehouse->id => 0]);
    $lot('OP-2026-0062', null, [$this->warehouse->id => 4, $otherWarehouse->id => 1]);

    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('costs.inventory_value', '10002')
            // 5 × 1.500,5 = 7.502,5, en pesos enteros.
            ->where('costs.finished_inventory_value', '7503')
            ->where('costs.finished_lots_without_cost', 1));

    actingAsRole(SystemRole::Operator, ['email_verified_at' => now()]);
    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('costs'));
});

// Restar meses a un 31 desborda (31 de enero − 11 meses = 3 de marzo): la barra de febrero quedaba sin sus OP.
test('the 12-month trend keeps the oldest month on the 31st', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-31 15:00:00', 'UTC'));
    dashboardCompletedOrder('OP-2026-0030', '2026-02-10', '18.75');

    actingAsRole(SystemRole::Operator, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_trend.months.0', ['period' => '2026-02', 'kilograms' => '75.0']));
});

test('a chart bar and the month figure round the same total', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
    foreach (['OP-2026-0040', 'OP-2026-0041', 'OP-2026-0042'] as $number) {
        dashboardCompletedOrder($number, '2026-11-20', '10.29');
    }

    actingAsRole(SystemRole::Production, ['email_verified_at' => now()]);

    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            // 10,29 gal × 4 kg = 41,16 kg cada una: redondear por OP daría 123,6.
            ->where('production_month.kilograms.value', '123.5')
            ->where('production_trend.days.29.kilograms', '123.5')
            ->where('production_trend.months.11.kilograms', '123.5'));
});

test('orders in review stay in the open list for whoever cannot review them', function () {
    actingAsRole(SystemRole::Operator, ['email_verified_at' => now()]);
    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_open.in_review', 1)
            ->has('production_open.orders', 3)
            ->where('production_open.orders', fn ($orders) => collect($orders)->contains('order_number', 'OP-2026-0003')));

    // Quien revisa ya las tiene en «OP por revisar»: en su lista no se repiten, pero el conteo sí está.
    actingAsRole(SystemRole::Production, ['email_verified_at' => now()]);
    $this->get(route('dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('production_open.in_review', 1)
            ->has('production_open.orders', 2));
});
