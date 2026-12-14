<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommitsTestData;
use Tests\Support\Concurrency;

/*
 * Movimientos de materia prima enviados a la vez. Lo que se comprueba es el resultado en la base (saldos, movimientos,
 * números de lote), no cuántas respuestas llegaron.
 */

uses(CommitsTestData::class);

beforeEach(function (): void {
    if (($reason = Concurrency::unsupportedReason()) !== null) {
        $this->markTestSkipped($reason);
    }

    Queue::fake();
    $this->admin = userWithRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $this->warehouse = Warehouse::factory()->factory()->create();
    $this->rawMaterial = RawMaterial::factory()->create(['unit_of_measure_id' => UnitOfMeasure::factory()->create()->id]);
});

/**
 * @param  array<string, mixed>  $payload
 * @return Closure(): array<string, mixed>
 */
function raceMovementPost(object $test, array $payload): Closure
{
    return fn (): array => Concurrency::describe(
        $test->actingAs($test->admin)->post(route('inventory-movements.store'), $payload),
    );
}

it('never takes more from a lot than it holds when exits arrive at the same time', function (): void {
    $batch = InventoryBatch::factory()->create([
        'raw_material_id' => $this->rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'initial_quantity' => '10',
        'remaining_quantity' => '10',
        'unit_price' => '1000',
        'entry_date' => '2026-10-10',
    ]);
    $exit = [
        'raw_material_id' => $this->rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'batch_id' => $batch->id,
        'type' => 'exit',
        'quantity' => '3',
        'movement_date' => plantToday(),
    ];

    $results = Concurrency::run(array_fill(0, 5, raceMovementPost($this, $exit)));

    $accepted = array_filter($results, fn (array $result): bool => $result['status'] === 302 && $result['errors'] === []);
    $rejected = array_filter($results, fn (array $result): bool => array_key_exists('quantity', $result['errors']));

    // Cinco salidas de 3 desde 10: caben tres (9), las otras dos se rechazan por saldo. Ninguna revienta.
    expect($results)->each(fn ($result) => $result->exception->toBeNull())
        ->and($accepted)->toHaveCount(3)
        ->and($rejected)->toHaveCount(2)
        ->and((string) $batch->fresh()->remaining_quantity)->toBe('1.0000')
        ->and(InventoryMovement::query()->where('batch_id', $batch->id)->count())->toBe(3)
        ->and((string) InventoryMovement::query()->where('batch_id', $batch->id)->sum('quantity'))->toBe('9.0000');
});

it('keeps every lot equal to its entries when the same new-lot entry is sent twice at once', function (): void {
    $entry = [
        'raw_material_id' => $this->rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'type' => 'entry',
        'quantity' => '25',
        'cost_price' => '1200',
        'movement_date' => plantToday(),
        'supplier_id' => Supplier::factory()->create()->id,
    ];

    $results = Concurrency::run([raceMovementPost($this, $entry), raceMovementPost($this, $entry)]);

    // La regla del doble envío está pendiente: hoy se aceptan las dos; con ella, la segunda se rechazará. En los dos casos
    // ninguna revienta y cada entrada aceptada deja exactamente un lote y un movimiento, con el saldo de lo que entró.
    // Una entrada que se pierde sin aviso (302 sin error, pero sin lote) lo pone en rojo.
    expect($results)->each(fn ($result) => $result->exception->toBeNull()->status->toBe(302));

    $accepted = count(array_filter($results, fn (array $result): bool => $result['errors'] === [] && $result['flash_error'] === null));
    $batches = InventoryBatch::query()->where('raw_material_id', $this->rawMaterial->id)->get();

    expect($accepted)->toBeGreaterThanOrEqual(1)
        ->and($batches)->toHaveCount($accepted)
        ->and($batches->pluck('lot_number')->unique())->toHaveCount($accepted)
        ->and(InventoryMovement::query()->where('raw_material_id', $this->rawMaterial->id)->count())->toBe($accepted);

    foreach ($batches as $batch) {
        $entered = (string) InventoryMovement::query()->where('batch_id', $batch->id)->where('type', 'entry')->sum('quantity');

        expect($entered)->toBe('25.0000')
            ->and((string) $batch->initial_quantity)->toBe($entered)
            ->and((string) $batch->remaining_quantity)->toBe($entered);
    }
});

it('gives consecutive lot numbers to new lots of different raw materials created at once', function (): void {
    // Materias primas distintas: las entradas de una misma materia prima ya se ordenan por el bloqueo de su fila, así
    // que lo único que reparte el consecutivo MP-AAAA-NNNN entre estas es el bloqueo del número.
    $supplierId = Supplier::factory()->create()->id;
    $unitId = $this->rawMaterial->unit_of_measure_id;
    $tasks = array_map(fn (RawMaterial $rawMaterial): Closure => raceMovementPost($this, [
        'raw_material_id' => $rawMaterial->id,
        'warehouse_id' => $this->warehouse->id,
        'type' => 'entry',
        'quantity' => '10',
        'cost_price' => '500',
        'movement_date' => plantToday(),
        'supplier_id' => $supplierId,
    ]), [$this->rawMaterial, ...RawMaterial::factory()->count(4)->create(['unit_of_measure_id' => $unitId])->all()]);

    $results = Concurrency::run($tasks);

    expect($results)->each(fn ($result) => $result->exception->toBeNull()->status->toBe(302)->errors->toBe([]));

    $suffixes = InventoryBatch::query()->pluck('lot_number')
        ->map(fn (string $lotNumber): int => (int) substr($lotNumber, strrpos($lotNumber, '-') + 1))
        ->sort()->values()->all();

    expect($suffixes)->toBe(range($suffixes[0], $suffixes[0] + 4));
});
