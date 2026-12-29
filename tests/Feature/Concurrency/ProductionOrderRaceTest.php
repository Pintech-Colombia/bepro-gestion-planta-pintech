<?php

declare(strict_types=1);

use App\Actions\ShrinkWraps\RegisterShrinkWrapAction;
use App\Enums\AlertType;
use App\Enums\ProductionOrderStatus;
use App\Enums\SystemRole;
use App\Models\Alert;
use App\Models\FinishedProductBatch;
use App\Models\Formula;
use App\Models\FormulaDetail;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderDetail;
use App\Models\ProductionOrderLineAdjustment;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\ShrinkWrap;
use App\Models\ShrinkWrapType;
use App\Models\ShrinkWrapTypeItem;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use App\Services\Alerts\AlertService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CommitsTestData;
use Tests\Support\Concurrency;

/*
 * Escrituras simultáneas sobre una misma OP en planta: completar dos veces, devolverla a planta o agregar un ajuste mientras
 * se completa, y un movimiento manual de la materia prima que está consumiendo. Lo que se comprueba es que el estado final sea uno de los
 * posibles y coherente con el inventario.
 */

uses(CommitsTestData::class);

beforeEach(function (): void {
    if (($reason = Concurrency::unsupportedReason()) !== null) {
        $this->markTestSkipped($reason);
    }

    Queue::fake();
    Storage::fake('local');
    $this->admin = userWithRole(SystemRole::Admin, [
        'email_verified_at' => now(),
        'job_title' => 'Analista de Calidad',
        'signature_path' => 'signatures/test.png',
    ]);

    $warehouse = Warehouse::factory()->factory()->create();
    $unit = UnitOfMeasure::create(['code' => 'L', 'name' => 'Litro', 'symbol' => 'L']);
    $product = Product::create([
        'name' => 'Pintura carrera',
        'category_id' => ProductCategory::create(['name' => 'General'])->id,
        'unit_of_measure_id' => $unit->id,
        'current_cost' => 10,
        'cif_percentage' => 0,
        'current_price' => 10,
        'price_threshold' => 0,
    ]);
    $formula = Formula::create(['product_id' => $product->id, 'version' => 1, 'is_active' => true, 'created_by' => $this->admin->id]);
    $this->material = RawMaterial::create(['code' => 'RM-RACE', 'unit_of_measure_id' => $unit->id, 'current_price' => 5000]);
    FormulaDetail::create([
        'formula_id' => $formula->id,
        'raw_material_id' => $this->material->id,
        'quantity' => 0.5,
        'unit_of_measure_id' => $unit->id,
    ]);
    $variant = ProductVariant::create([
        'product_id' => $product->id,
        'code' => 'VAR-RACE',
        'unit_of_measure_id' => $unit->id,
        'presentation_label' => 'Galón',
        'presentation_value' => 1,
        'is_active' => true,
    ]);

    // Saldo de sobra: si el lote alcanzara para una sola finalización, sería el saldo y no el bloqueo de la OP lo que
    // frenara a la segunda.
    $this->batch = InventoryBatch::create([
        'raw_material_id' => $this->material->id,
        'warehouse_id' => $warehouse->id,
        'initial_quantity' => 1000,
        'remaining_quantity' => 1000,
        'unit_price' => 5,
        'entry_date' => now()->subDay(),
    ]);
    $this->order = ProductionOrder::create([
        'order_number' => 'OP-RACE',
        'lot_number' => 4242,
        'product_id' => $product->id,
        'formula_id' => $formula->id,
        'warehouse_id' => $warehouse->id,
        'quantity' => 100,
        'status' => 'pending',
        'planned_date' => now(),
        'created_by' => $this->admin->id,
    ]);
    $this->detail = ProductionOrderDetail::create([
        'production_order_id' => $this->order->id,
        'raw_material_id' => $this->material->id,
        'batch_id' => $this->batch->id,
        'planned_quantity' => 50,
        'unit_cost' => 5,
        'total_cost' => 250,
    ]);
    $this->plan = ProductionOrderPackagingPlan::create([
        'production_order_id' => $this->order->id,
        'product_variant_id' => $variant->id,
        'planned_units' => 20,
    ]);

    $this->actingAs($this->admin)->post(route('production-orders.start', $this->order))->assertSessionHasNoErrors();
    expect($this->order->fresh()->status)->toBe(ProductionOrderStatus::InProgress);
    // Solo se completa una orden en revisión. Aquí y no en cada petición: las simultáneas deben encontrarla ya así.
    inReview($this->order);
});

/** @return array<string, mixed> */
function raceCompletionPayload(object $test): array
{
    return [
        'responsible_name' => 'Operario Juan',
        'kg_per_product_unit' => 5,
        'quality_responsible_user_id' => $test->admin->id,
        'line_adjustment_ids' => [],
        'remnant_consumption_ids' => [],
        'ingredients' => [['id' => $test->detail->id, 'actual_quantity' => 52]],
        'packaging' => [['id' => $test->plan->id, 'actual_units' => 19]],
    ];
}

/** @return Closure(): array<string, mixed> */
function raceCompleteOrder(object $test): Closure
{
    return fn (): array => Concurrency::describe(
        $test->actingAs($test->admin)->post(route('production-orders.complete', $test->order), raceCompletionPayload($test)),
    );
}

/**
 * Completar, avisando en cuanto ejecuta la consulta que empieza con `$sqlPrefix`. Las escrituras cortas que esperan esa
 * señal caen dentro de la transacción de completar: con el bloqueo de la OP, esperan a que termine; sin él, la pisan.
 *
 * @return Closure(): mixed
 */
function raceCompleteSignalling(object $test, string $sqlPrefix): Closure
{
    return Concurrency::signalWhen('complete', fn (string $sql): bool => str_starts_with($sql, $sqlPrefix), raceCompleteOrder($test));
}

/**
 * La tarea, avisando a las demás justo después de la consulta que cumple `$matches` y quedándose ahí un momento: la otra
 * llega con esta transacción a medias. Solo cuenta dentro de una transacción: la validación del formulario también lee el
 * lote, y una pausa ahí no cruza nada.
 *
 * @param  Closure(string): bool  $matches
 * @param  Closure(): mixed  $task
 * @return Closure(): mixed
 */
function raceHoldingAfter(Closure $matches, Closure $task, int $microseconds = 1_500_000): Closure
{
    $matches = fn (string $sql): bool => DB::transactionLevel() > 0 && $matches($sql);

    return Concurrency::signalWhen('holding', $matches, function () use ($matches, $task, $microseconds): mixed {
        $held = false;
        DB::listen(function (QueryExecuted $query) use ($matches, $microseconds, &$held): void {
            if (! $held && $matches($query->sql)) {
                $held = true;
                usleep($microseconds);
            }
        });

        return $task();
    });
}

/** @return array{status: ProductionOrderStatus, rejection_reason: ?string, lots: int, exits: int, exited: string, remaining: string} */
function raceOrderState(object $test): array
{
    $order = $test->order->fresh();
    $exits = InventoryMovement::query()->where('production_order_id', $order->id)->where('type', 'exit');

    return [
        'status' => $order->status,
        'rejection_reason' => $order->rejection_reason,
        'lots' => FinishedProductBatch::query()->where('production_order_id', $order->id)->count(),
        'exits' => (clone $exits)->count(),
        'exited' => (string) (clone $exits)->sum('quantity'),
        'remaining' => (string) $test->batch->fresh()->remaining_quantity,
    ];
}

it('completes an order only once when complete is sent twice at the same time', function (): void {
    $results = Concurrency::run([raceCompleteOrder($this), raceCompleteOrder($this)]);

    expect($results)->each(fn ($result) => $result->exception->toBeNull());

    // Un solo cierre: un lote de PT, la materia prima descontada una vez (1000 − 52).
    $state = raceOrderState($this);
    expect($state['status'])->toBe(ProductionOrderStatus::Completed)
        ->and($state['lots'])->toBe(1)
        ->and($state['exits'])->toBe(1)
        ->and($state['exited'])->toBe('52.0000')
        ->and($state['remaining'])->toBe('948.0000');
});

it('ends either completed or back in plant, never a mix, when both arrive at the same time', function (): void {
    $reject = fn (): array => Concurrency::describe(
        $this->actingAs($this->admin)->post(route('production-orders.reject-review', $this->order), ['reason' => 'Devolución simultánea de prueba']),
    );

    // Devolver es corto y completar largo: si arrancaran juntos, devolver terminaría antes de que completar leyera la orden.
    // La señal: completar ya leyó la orden con la que va a trabajar.
    $results = Concurrency::run([
        raceCompleteSignalling($this, 'select * from "production_orders" where "production_orders"."id"'),
        Concurrency::after('complete', $reject),
    ]);

    expect($results)->each(fn ($result) => $result->exception->toBeNull());

    $state = raceOrderState($this);
    expect($state['status'])->toBeIn([ProductionOrderStatus::Completed, ProductionOrderStatus::InProgress]);

    if ($state['status'] === ProductionOrderStatus::Completed) {
        // Ganó completar: la devolución se rechazó sin dejar su motivo.
        expect($state['rejection_reason'])->toBeNull()
            ->and($state['lots'])->toBe(1)
            ->and($state['remaining'])->toBe('948.0000');
    } else {
        // Ganó devolver: nada se produjo ni se descontó.
        expect($state['lots'])->toBe(0)
            ->and($state['exits'])->toBe(0)
            ->and($state['remaining'])->toBe('1000.0000');
    }
});

it('never leaves a line adjustment outside the consumption of a completed order', function (): void {
    $adjust = fn (): array => Concurrency::describe(
        $this->actingAs($this->admin)->post(route('production-orders.line-adjustments.store', $this->order), [
            'raw_material_id' => $this->material->id,
            'quantity' => '1',
            'reason' => 'Ajuste simultáneo',
        ]),
    );

    // La señal: completar ya leyó los ajustes que va a consumir. Uno que entre después quedaría fuera.
    $results = Concurrency::run([
        raceCompleteSignalling($this, 'select * from "production_order_line_adjustments"'),
        Concurrency::after('complete', $adjust),
        Concurrency::after('complete', $adjust),
    ]);

    expect($results)->each(fn ($result) => $result->exception->toBeNull());

    $state = raceOrderState($this);
    $adjusted = (string) ProductionOrderLineAdjustment::query()->where('production_order_id', $this->order->id)->sum('quantity');
    $adjustments = ProductionOrderLineAdjustment::query()->where('production_order_id', $this->order->id)->count();

    if ($state['status'] === ProductionOrderStatus::Completed) {
        // Cada ajuste que quedó en la orden salió del inventario con ella: 52 de la línea más lo ajustado.
        $expected = bcadd('52', $adjusted, 4);

        expect($state['exits'])->toBe(1 + $adjustments)
            ->and($state['exited'])->toBe($expected)
            ->and($state['remaining'])->toBe(bcsub('1000', $expected, 4));
    } else {
        // Completar se rechazó porque la orden cambió mientras se enviaba: nada salió del inventario.
        expect($state['status'])->toBe(ProductionOrderStatus::PendingReview)
            ->and($state['exits'])->toBe(0)
            ->and($state['remaining'])->toBe('1000.0000');
    }
});

/** @return Closure(): array<string, mixed> */
function raceManualExit(object $test): Closure
{
    return fn (): array => Concurrency::describe($test->actingAs($test->admin)->post(route('inventory-movements.store'), [
        'raw_material_id' => $test->material->id,
        'warehouse_id' => $test->order->warehouse_id,
        'batch_id' => $test->batch->id,
        'type' => 'exit',
        'quantity' => '3',
        'movement_date' => plantToday(),
        'notes' => 'Conteo físico',
    ]));
}

it('discounts both a manual exit and the order that consumes the same lot, whichever reaches it first', function (bool $orderFirst): void {
    $complete = raceCompleteOrder($this);
    $exit = raceManualExit($this);

    // La señal de cada una: ya leyó el lote que va a descontar. Se reconoce por el filtro y no por su bloqueo, para que el
    // caso también falle si los bloqueos se pierden.
    $results = Concurrency::run($orderFirst
        ? [
            // Menos de 1 s, lo que PostgreSQL espera antes de buscar un abrazo mortal: así cancela a la salida, que
            // es la que se prueba. Con más, cancelaría a la OP.
            raceHoldingAfter(fn (string $sql): bool => str_starts_with($sql, 'select * from "inventory_batches" where "raw_material_id"'), $complete, 700_000),
            Concurrency::after('holding', $exit),
        ]
        : [
            Concurrency::after('holding', $complete),
            raceHoldingAfter(fn (string $sql): bool => str_starts_with($sql, 'select * from "inventory_batches" where "inventory_batches"."id"'), $exit),
        ]);

    // Si se traban, la cancelada se repite sola; y ninguna pisa el saldo de la otra: 1000 − 52 − 3.
    expect($results)->each(fn ($result) => $result->exception->toBeNull()->status->toBe(302)->errors->toBe([]));

    $state = raceOrderState($this);
    expect($state['status'])->toBe(ProductionOrderStatus::Completed)
        ->and($state['exited'])->toBe('52.0000')
        ->and($state['remaining'])->toBe('945.0000')
        ->and(InventoryMovement::query()->where('batch_id', $this->batch->id)->whereNull('production_order_id')->count())->toBe(1);
})->with(['primero la OP' => true, 'primero la salida manual' => false]);

it('leaves the low stock alert right when a purchase and an order move the same raw material at once', function (
    string $minimum,
    string $purchased,
    bool $orderFirst,
    string $stock,
    int $openAlerts,
): void {
    $this->material->update(['minimum_stock' => $minimum]);
    app(AlertService::class)->evaluateLowStock($this->material->id);
    $supplierId = Supplier::factory()->create()->id;
    $complete = raceCompleteOrder($this);
    $purchase = fn (): array => Concurrency::describe($this->actingAs($this->admin)->post(route('inventory-movements.store'), [
        'raw_material_id' => $this->material->id,
        'warehouse_id' => $this->order->warehouse_id,
        'type' => 'entry',
        'quantity' => $purchased,
        'cost_price' => '5',
        'movement_date' => plantToday(),
        'supplier_id' => $supplierId,
    ]));

    // La señal: la primera ya decidió sobre la alerta con el stock que ve, y todavía no confirma.
    $results = Concurrency::run($orderFirst
        ? [
            raceHoldingAfter(fn (string $sql): bool => str_contains($sql, 'from "alerts"') && str_contains($sql, '"raw_material_id"'), $complete),
            Concurrency::after('holding', $purchase),
        ]
        : [
            Concurrency::after('holding', $complete),
            raceHoldingAfter(fn (string $sql): bool => str_starts_with($sql, 'update "alerts"'), $purchase),
        ]);

    expect($results)->each(fn ($result) => $result->exception->toBeNull()->status->toBe(302)->errors->toBe([]));

    expect((string) InventoryBatch::query()->where('raw_material_id', $this->material->id)->sum('remaining_quantity'))->toBe($stock)
        ->and(Alert::query()->where('type', AlertType::LowStock)->where('raw_material_id', $this->material->id)->where('is_resolved', false)->count())->toBe($openAlerts);
})->with([
    // 1000 + 100 − 52: por encima del mínimo. Sin la compra, la OP vería 948 y avisaría.
    'no deja una alerta falsa' => ['960', '100', false, '1048.0000', 0],
    // 1000 + 20 − 52: por debajo. Sin la OP, la compra vería 1020 y cerraría la alerta que ya estaba abierta.
    'no cierra la que corresponde' => ['1010', '20', true, '968.0000', 1],
]);

it('registers both a shrink wrap and a manual exit of the same lot', function (): void {
    ProductionOrder::query()->whereKey($this->order->id)->update(['status' => ProductionOrderStatus::Completed, 'completion_date' => plantToday()]);
    $type = ShrinkWrapType::factory()->create();
    ShrinkWrapTypeItem::factory()->create(['shrink_wrap_type_id' => $type->id, 'raw_material_id' => $this->material->id, 'quantity' => '1']);
    $wrap = fn (): array => ['id' => app(RegisterShrinkWrapAction::class)->execute([
        'production_order_id' => $this->order->id,
        'shrink_wrap_type_id' => $type->id,
        'applications' => 8,
        'wrapped_at' => plantToday(),
    ], $this->admin->id)->id];

    // Más de 1 s: aquí PostgreSQL cancela al termoencogido, que es el que se prueba.
    [$wrapped, $exit] = Concurrency::run([
        raceHoldingAfter(fn (string $sql): bool => str_starts_with($sql, 'select * from "inventory_batches" where "raw_material_id"'), $wrap),
        Concurrency::after('holding', raceManualExit($this)),
    ]);

    expect($wrapped)->toHaveKey('id')
        ->and($exit['exception'])->toBeNull()
        ->and($exit['errors'])->toBe([])
        ->and(ShrinkWrap::query()->count())->toBe(1)
        ->and((string) $this->batch->fresh()->remaining_quantity)->toBe('989.0000');
});

// Guardar una fórmula aparta el producto y después sus materias primas; completar llega al producto al final, al crear el
// lote de PT. Si completar apartara la materia prima en un modo que frene a la fórmula, se trabarían.
it('saves a formula of the product while its order is being completed', function (): void {
    // Como en planta: quien revisa aprueba lo enviado sin cambiarlo. Con cambios, la OP aparta el producto desde antes.
    ProductionOrder::query()->whereKey($this->order->id)->update(['status' => ProductionOrderStatus::InProgress]);
    $this->actingAs($this->admin)->post(route('production-orders.submit-for-review', $this->order), raceCompletionPayload($this))->assertSessionHasNoErrors();
    expect($this->order->fresh()->status)->toBe(ProductionOrderStatus::PendingReview);

    $formula = fn (): array => Concurrency::describe($this->actingAs($this->admin)->post(route('formulas.store'), [
        'product_id' => $this->order->product_id,
        'name' => 'Versión nueva',
        'details' => [['raw_material_id' => $this->material->id, 'quantity' => '0.5', 'unit_of_measure_id' => $this->material->unit_of_measure_id]],
    ]));

    $results = Concurrency::run([
        raceHoldingAfter(fn (string $sql): bool => str_starts_with($sql, 'select * from "inventory_batches" where "raw_material_id"'), raceCompleteOrder($this), 700_000),
        Concurrency::after('holding', $formula),
    ]);

    expect($results)->each(fn ($result) => $result->exception->toBeNull()->status->toBe(302)->errors->toBe([]));
    expect($this->order->fresh()->status)->toBe(ProductionOrderStatus::Completed)
        ->and(Formula::query()->where('product_id', $this->order->product_id)->count())->toBe(2);
});
