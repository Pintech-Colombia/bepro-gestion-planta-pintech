<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\ManualInventoryMovementService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
 * Guardas de saldo y cantidad de los movimientos de materia prima: una salida nunca deja el lote en negativo y la
 * cantidad de un movimiento siempre es mayor que cero. Si fallan, el movimiento no se escribe y el lote queda igual.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->user = actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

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
function stockGuardMovementBody(object $test, array $override = []): array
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

function expectBatchUntouched(InventoryBatch $batch): void
{
    $fresh = $batch->fresh();

    expect(InventoryMovement::query()->count())->toBe(0)
        ->and((string) $fresh->initial_quantity)->toBe('100.0000')
        ->and((string) $fresh->remaining_quantity)->toBe('100.0000');
}

it('rejects an exit larger than the lot balance and writes nothing', function (): void {
    $this->post(route('inventory-movements.store'), stockGuardMovementBody($this, ['quantity' => '150']))
        ->assertSessionHasErrors(['quantity' => 'La cantidad supera el stock disponible del lote seleccionado.']);

    expectBatchUntouched($this->batch);
});

it('accepts an exit equal to the lot balance and leaves the lot at zero', function (): void {
    $this->post(route('inventory-movements.store'), stockGuardMovementBody($this, ['quantity' => '100']))
        ->assertSessionHasNoErrors();

    expect((string) $this->batch->fresh()->remaining_quantity)->toBe('0.0000')
        ->and(InventoryMovement::query()->count())->toBe(1);
});

it('rejects an exit one ten-thousandth over the lot balance', function (): void {
    $this->post(route('inventory-movements.store'), stockGuardMovementBody($this, ['quantity' => '100.0001']))
        ->assertSessionHasErrors(['quantity' => 'La cantidad supera el stock disponible del lote seleccionado.']);

    expectBatchUntouched($this->batch);
});

it('rejects a quantity that is not greater than zero and writes nothing', function (string $type, string $quantity): void {
    $this->post(route('inventory-movements.store'), stockGuardMovementBody($this, [
        'type' => $type,
        'quantity' => $quantity,
        'cost_price' => '10',
    ]))->assertSessionHasErrors(['quantity']);

    expectBatchUntouched($this->batch);
})->with(['entry', 'exit'])->with(['0', '-5', '-0.0001']);

it('rejects in the service an exit larger than the lot balance, even without the form request', function (): void {
    /** @var User $user */
    $user = $this->user;

    try {
        app(ManualInventoryMovementService::class)->storeMovement(stockGuardMovementBody($this, ['quantity' => '150']), $user->id);
        $this->fail('El servicio aceptó una salida mayor que el saldo del lote.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('quantity');
    }

    expectBatchUntouched($this->batch);
});

it('asks for the reason of a correction, an exit or an entry to a lot that already exists, and writes nothing', function (array $override): void {
    $this->post(route('inventory-movements.store'), stockGuardMovementBody($this, ['notes' => '   ', ...$override]))
        ->assertSessionHasErrors(['notes' => ManualInventoryMovementService::REASON_REQUIRED_MESSAGE]);

    expectBatchUntouched($this->batch);
})->with([
    'salida' => [[]],
    'entrada a un lote existente' => [['type' => 'entry', 'cost_price' => '10']],
]);
