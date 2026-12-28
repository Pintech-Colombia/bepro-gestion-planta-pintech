<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

/*
 * Auditoría 3.6, PR 10 (INV-13, INV-16): los datos de lote que un movimiento no usa no se validan, y una salida no puede
 * fecharse antes de que su lote hubiera entrado.
 */

beforeEach(function (): void {
    Queue::fake();
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->warehouse = Warehouse::factory()->factory()->create();
    $this->rawMaterial = RawMaterial::factory()->create(['unit_of_measure_id' => UnitOfMeasure::factory()->create()->id]);
    $this->batch = InventoryBatch::factory()->create([
        'raw_material_id' => $this->rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => '100',
        'remaining_quantity' => '100',
        'unit_price' => '10',
        'entry_date' => '2026-10-10',
    ]);
});

/**
 * @param  array<string, mixed>  $override
 * @return array<string, mixed>
 */
function movementBody(object $test, array $override = []): array
{
    return array_replace([
        'raw_material_id' => $test->rawMaterial->id,
        'warehouse_id' => $test->warehouse->id,
        'batch_id' => $test->batch->id,
        'type' => 'exit',
        'quantity' => '5',
        'movement_date' => plantToday(),
        'notes' => 'Conteo físico',
    ], $override);
}

/** El movimiento quedó guardado en su lote, y el lote, con ese saldo. Sin error en un campo no basta: pudo rechazarlo otro. */
function expectMovementSaved(object $test, string $type, string $date, string $remaining): void
{
    $movement = InventoryMovement::query()->sole();

    expect($movement->type->value)->toBe($type)
        ->and($movement->batch_id)->toBe($test->batch->id)
        ->and((string) $movement->quantity)->toBe('5.0000')
        ->and($movement->movement_date->toDateString())->toBe($date)
        ->and((string) $test->batch->fresh()->remaining_quantity)->toBe($remaining);
}

it('does not validate the lot data of an exit, which it never uses (INV-13)', function (): void {
    $this->post(route('inventory-movements.store'), movementBody($this, ['expiry_date' => '2020-01-01']))
        ->assertSessionHasNoErrors();

    expectMovementSaved($this, 'exit', plantToday(), '95.0000');
});

it('does not validate the lot data of an entry into an existing lot (INV-13)', function (): void {
    $this->post(route('inventory-movements.store'), movementBody($this, [
        'type' => 'entry',
        'cost_price' => '10',
        'expiry_date' => '2020-01-01',
    ]))->assertSessionHasNoErrors();

    expectMovementSaved($this, 'entry', plantToday(), '105.0000');
});

it('still validates the expiry date of an entry that creates a new lot', function (): void {
    $this->post(route('inventory-movements.store'), movementBody($this, [
        'type' => 'entry',
        'batch_id' => null,
        'cost_price' => '10',
        'expiry_date' => '2020-01-01',
    ]))->assertSessionHasErrors(['expiry_date']);
});

it('dates a new lot with its movement, so a purchase registered late keeps its FIFO place', function (): void {
    $daysAgo = fn (int $days): string => Carbon::parse(plantToday())->subDays($days)->toDateString();
    $this->batch->update(['entry_date' => $daysAgo(2)]);

    $this->post(route('inventory-movements.store'), movementBody($this, [
        'type' => 'entry',
        'batch_id' => null,
        'cost_price' => '10',
        'supplier_id' => Supplier::factory()->create()->id,
        'movement_date' => $daysAgo(5),
    ]))->assertSessionHasNoErrors();

    $newLot = InventoryBatch::query()->whereKeyNot($this->batch->id)->sole();

    expect($newLot->entry_date->toDateString())->toBe($daysAgo(5))
        ->and(InventoryBatch::query()->fifoOrder()->pluck('id')->all())->toBe([$newLot->id, $this->batch->id]);
});

it('rejects a movement of an inactive raw material', function (array $override): void {
    $this->rawMaterial->update(['is_active' => false]);

    $this->post(route('inventory-movements.store'), movementBody($this, $override))
        ->assertSessionHasErrors(['raw_material_id']);

    expect(InventoryMovement::query()->count())->toBe(0)
        ->and((string) $this->batch->fresh()->remaining_quantity)->toBe('100.0000');
})->with([
    'salida' => [[]],
    'entrada' => [['type' => 'entry', 'cost_price' => '10']],
]);

it('rejects an exit dated before its lot entered (INV-16)', function (): void {
    $this->post(route('inventory-movements.store'), movementBody($this, ['movement_date' => '2026-10-09']))
        ->assertSessionHasErrors(['movement_date' => 'La fecha de movimiento no puede ser anterior a la entrada del lote (10/10/2026).']);

    expect(InventoryMovement::query()->count())->toBe(0)
        ->and((string) $this->batch->fresh()->remaining_quantity)->toBe('100.0000');
});

it('rejects an entry into an existing lot dated before that lot entered, and accepts it from that day on', function (): void {
    $daysAgo = fn (int $days): string => Carbon::parse(plantToday())->subDays($days)->toDateString();
    $this->batch->update(['entry_date' => $daysAgo(5)]);
    $entry = fn (string $date) => $this->post(route('inventory-movements.store'), movementBody($this, [
        'type' => 'entry',
        'cost_price' => '10',
        'movement_date' => $date,
    ]));

    $entry($daysAgo(6))->assertSessionHasErrors(['movement_date']);
    expect(InventoryMovement::query()->count())->toBe(0);

    $entry($daysAgo(5))->assertSessionHasNoErrors();
    expectMovementSaved($this, 'entry', $daysAgo(5), '105.0000');
});

it('accepts an exit on the day the lot entered and after it', function (string $date): void {
    $this->post(route('inventory-movements.store'), movementBody($this, ['movement_date' => $date]))
        ->assertSessionHasNoErrors();

    expectMovementSaved($this, 'exit', $date, '95.0000');
})->with(['2026-10-10', '2026-10-11', 'today' => fn () => plantToday()]);

it('does not run the lot date check when the date itself is invalid', function (): void {
    $this->post(route('inventory-movements.store'), movementBody($this, ['movement_date' => 'abc']))
        ->assertSessionHasErrors(['movement_date'])
        ->assertSessionDoesntHaveErrors(['batch_id']);
});

// Auditoría 3.6, PR 10 (INV-06, D6): solo la fábrica recibe materia prima. Los almacenes reciben producto terminado.

it('rejects a raw material movement in a warehouse that is not a factory (D6)', function (string $type): void {
    $storage = Warehouse::factory()->storage()->create();

    $this->post(route('inventory-movements.store'), movementBody($this, [
        'type' => $type,
        'batch_id' => null,
        'warehouse_id' => $storage->id,
        'cost_price' => '10',
        'supplier_id' => Supplier::factory()->create()->id,
    ]))->assertSessionHasErrors(['warehouse_id' => 'La materia prima solo se registra en la fábrica. Los almacenes reciben producto terminado.']);

    expect(InventoryMovement::query()->count())->toBe(0);
})->with(['entry', 'exit']);

it('still accepts a movement in an active factory', function (): void {
    $this->post(route('inventory-movements.store'), movementBody($this))
        ->assertSessionHasNoErrors();

    expectMovementSaved($this, 'exit', plantToday(), '95.0000');
});

it('offers only the factories in the movement form and lists the lots from the oldest entry first (INV-04)', function (): void {
    $storage = Warehouse::factory()->storage()->create(['name' => 'Almacén Norte']);
    // Entradas en orden inverso al de creación: el id más alto es el lote más antiguo.
    $newest = InventoryBatch::factory()->create([
        'raw_material_id' => $this->rawMaterial->id, 'warehouse_id' => $this->warehouse->id, 'remaining_quantity' => '5',
        'entry_date' => '2026-10-15', 'lot_number' => 'NUEVO',
    ]);
    $oldest = InventoryBatch::factory()->create([
        'raw_material_id' => $this->rawMaterial->id, 'warehouse_id' => $this->warehouse->id, 'remaining_quantity' => '5',
        'entry_date' => '2026-09-01', 'lot_number' => 'VIEJO',
    ]);

    $response = $this->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'Inventory/Movements/Index',
        'X-Inertia-Partial-Data' => 'warehouses,batches',
    ])->get(route('inventory-movements.index'));

    $response->assertOk();
    expect(collect($response->json('props.warehouses'))->pluck('id')->all())->toBe([$this->warehouse->id])
        ->and(collect($response->json('props.warehouses'))->pluck('id')->all())->not->toContain($storage->id)
        ->and(collect($response->json('props.batches'))->pluck('lot_number')->all())->toBe(['VIEJO', $this->batch->lot_number, 'NUEVO'])
        ->and($response->json('props.batches.0'))->toHaveKeys(['entry_date', 'expiry_date']);
});
