<?php

declare(strict_types=1);

use App\Actions\ShrinkWraps\RegisterShrinkWrapAction;
use App\Enums\AlertType;
use App\Enums\InventoryMovementType;
use App\Enums\Permission;
use App\Enums\ProductionOrderStatus;
use App\Enums\SystemRole;
use App\Models\Alert;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\ProductionOrder;
use App\Models\RawMaterial;
use App\Models\ShrinkWrap;
use App\Models\ShrinkWrapType;
use App\Models\ShrinkWrapTypeItem;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use App\Services\Alerts\AlertService;
use App\Services\Inventory\FifoStockAllocatorService;
use App\Services\Inventory\InventoryConsumptionRecorder;
use App\Services\Inventory\ManualInventoryMovementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

// Aviso «Registrar en SICOQ» (#389): uno por documento que mueve una sustancia controlada, con la cantidad y el saldo.

beforeEach(function (): void {
    Queue::fake();
    $this->user = actingAsRole(SystemRole::Production);

    $this->warehouse = Warehouse::factory()->factory()->create();
    $this->material = RawMaterial::factory()->create([
        'code' => 'S - 12',
        'unit_of_measure_id' => UnitOfMeasure::factory()->create(['symbol' => 'kg'])->id,
        'minimum_stock' => 0,
        'is_controlled_substance' => true,
    ]);
    $this->batch = sicoqBatch($this->material, '1250.5', 'L-01');
});

function sicoqBatch(RawMaterial $material, string $quantity, string $lotNumber): InventoryBatch
{
    return InventoryBatch::factory()->create([
        'raw_material_id' => $material->id,
        'warehouse_id' => test()->warehouse->id,
        'initial_quantity' => $quantity,
        'remaining_quantity' => $quantity,
        'unit_price' => '10',
        'entry_date' => '2026-01-01',
        'lot_number' => $lotNumber,
    ]);
}

function sicoqManualMovement(InventoryMovementType $type, string $quantity): InventoryMovement
{
    return app(ManualInventoryMovementService::class)->storeMovement([
        'raw_material_id' => test()->material->id,
        'warehouse_id' => test()->warehouse->id,
        'batch_id' => test()->batch->id,
        'type' => $type->value,
        'quantity' => $quantity,
        'movement_date' => plantToday(),
    ], (int) test()->user->id);
}

/** Consumo de una OP por el FIFO real, en una transacción como al completarla. */
function sicoqConsumeForOrder(ProductionOrder $order, string $quantity): void
{
    DB::transaction(fn (): string => app(FifoStockAllocatorService::class)->consumeRawMaterialForProduction(
        order: $order,
        rawMaterialId: (int) test()->material->id,
        requiredQuantity: $quantity,
        userId: (int) test()->user->id,
        errorKey: 'ingredients',
    ));
}

it('avisa cada movimiento manual con su cantidad, su lote y el saldo', function (InventoryMovementType $type, string $message): void {
    $movement = sicoqManualMovement($type, '250.25');

    $alert = Alert::query()->where('type', AlertType::Sicoq)->sole();

    expect($alert->message)->toBe($message)
        ->and($alert->raw_material_id)->toBe($this->material->id)
        ->and($alert->batch_id)->toBe($this->batch->id)
        ->and($alert->source_key)->toBe("sicoq:inventory_movement:{$movement->id}")
        ->and($alert->is_resolved)->toBeFalse();
})->with([
    'entrada' => [InventoryMovementType::Entry, 'S - 12: entrada de 250,25 kg · movimiento manual, lote L-01 · quedan 1.500,75 kg'],
    'salida' => [InventoryMovementType::Exit, 'S - 12: salida de 250,25 kg · movimiento manual, lote L-01 · quedan 1.000,25 kg'],
]);

it('dos movimientos manuales son dos avisos', function (): void {
    sicoqManualMovement(InventoryMovementType::Exit, '1');
    sicoqManualMovement(InventoryMovementType::Exit, '1');

    expect(Alert::query()->where('type', AlertType::Sicoq)->count())->toBe(2);
});

it('una OP que consume varios lotes es un solo aviso con el total y el saldo final', function (): void {
    sicoqBatch($this->material, '100', 'L-02');
    $order = ProductionOrder::factory()->create(['order_number' => 'OP-2026-0042', 'warehouse_id' => $this->warehouse->id]);

    sicoqConsumeForOrder($order, '1300');

    $alert = Alert::query()->where('type', AlertType::Sicoq)->sole();

    expect(InventoryMovement::query()->where('production_order_id', $order->id)->count())->toBe(2)
        ->and($alert->message)->toBe('S - 12: salida de 1.300 kg · OP-2026-0042 · quedan 50,5 kg')
        ->and($alert->production_order_id)->toBe($order->id)
        ->and($alert->batch_id)->toBeNull();
});

it('un termoencogido que consume varios lotes es un solo aviso con el total', function (): void {
    sicoqBatch($this->material, '100', 'L-02');
    $order = ProductionOrder::factory()->create([
        'warehouse_id' => $this->warehouse->id, 'status' => ProductionOrderStatus::Completed, 'completion_date' => plantToday(),
    ]);
    $type = ShrinkWrapType::factory()->create();
    ShrinkWrapTypeItem::factory()->create(['shrink_wrap_type_id' => $type->id, 'raw_material_id' => $this->material->id, 'quantity' => '1']);

    app(RegisterShrinkWrapAction::class)->execute([
        'production_order_id' => $order->id, 'shrink_wrap_type_id' => $type->id, 'applications' => 1300, 'wrapped_at' => plantToday(),
    ], (int) $this->user->id);

    $shrinkWrap = ShrinkWrap::query()->sole();

    expect(InventoryMovement::query()->where('shrink_wrap_id', $shrinkWrap->id)->count())->toBe(2)
        ->and(Alert::query()->where('type', AlertType::Sicoq)->sole()->message)
        ->toBe("S - 12: salida de 1.300 kg · termoencogido N.º {$shrinkWrap->id} · quedan 50,5 kg");
});

it('no avisa de una materia prima que no es controlada', function (): void {
    $this->material->update(['is_controlled_substance' => false]);

    sicoqManualMovement(InventoryMovementType::Exit, '1');

    expect(Alert::query()->where('type', AlertType::Sicoq)->exists())->toBeFalse();
});

it('una materia prima sin control de inventario avisa sin saldo', function (): void {
    $this->material->update(['tracks_inventory' => false]);
    $order = ProductionOrder::factory()->create(['order_number' => 'OP-2026-0043', 'warehouse_id' => $this->warehouse->id]);

    sicoqConsumeForOrder($order, '2.5');

    expect(Alert::query()->where('type', AlertType::Sicoq)->sole()->message)->toBe('S - 12: salida de 2,5 kg · OP-2026-0043');
});

it('si el aviso falla, el movimiento queda guardado y el fallo se reporta', function (): void {
    Exceptions::fake();
    $this->mock(AlertService::class)
        ->shouldReceive('raiseControlledSubstanceMovement')
        ->andThrow(new RuntimeException('aviso caído'));

    $movement = DB::transaction(fn (): InventoryMovement => app(InventoryConsumptionRecorder::class)->recordConsumption(
        (int) $this->material->id, (int) $this->warehouse->id, (int) $this->batch->id, '1', '10', (int) $this->user->id, 'Consumo',
        ['production_order_id' => ProductionOrder::factory()->create()->id],
    ));

    expect(InventoryMovement::query()->whereKey($movement->id)->exists())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'aviso caído');
});

it('lo ven y lo resuelven quienes reciben avisos de SICOQ', function (SystemRole $role): void {
    sicoqManualMovement(InventoryMovementType::Exit, '1');
    $alert = Alert::query()->where('type', AlertType::Sicoq)->sole();
    $user = actingAsRole($role);

    $this->get(route('alerts.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('alerts.data', fn ($alerts): bool => collect($alerts)->contains('id', $alert->id)));

    $this->patch(route('alerts.resolve', $alert))->assertRedirect();

    expect($alert->fresh()->is_resolved)->toBeTrue()
        ->and($alert->fresh()->resolved_by)->toBe($user->id);
})->with([SystemRole::Production, SystemRole::Admin]);

it('quien ve y resuelve otras alertas, pero no recibe las de SICOQ, ni lo ve ni lo resuelve', function (): void {
    sicoqManualMovement(InventoryMovementType::Exit, '1');
    $alert = Alert::query()->where('type', AlertType::Sicoq)->sole();
    $this->actingAs(userWithPermissions([Permission::AlertsView, Permission::AlertsResolve, Permission::RawMaterialsView]));

    $this->get(route('alerts.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('alerts.data', fn ($alerts): bool => ! collect($alerts)->contains('id', $alert->id)));

    $this->patch(route('alerts.resolve', $alert))->assertForbidden();

    expect($alert->fresh()->is_resolved)->toBeFalse();
});
