<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Models\InventoryBatch;
use App\Models\RawMaterial;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use App\Services\Inventory\ManualInventoryMovementService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

/*
 * Un doble clic o un reintento de la red mandan la misma entrada de materia prima dos veces. El formulario rechaza la
 * segunda si es idéntica, del mismo usuario y llega en la ventana de config('production.repeated_entry_window_seconds').
 */

beforeEach(function (): void {
    Queue::fake();
    $this->user = actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);
    $this->warehouse = Warehouse::factory()->factory()->create();
    $this->rawMaterial = RawMaterial::factory()->create(['unit_of_measure_id' => UnitOfMeasure::factory()->create()->id]);
    $this->supplier = Supplier::factory()->create();
});

/**
 * @param  array<string, mixed>  $override
 * @return array<string, mixed>
 */
function repeatedEntryBody(object $test, array $override = []): array
{
    return array_replace([
        'raw_material_id' => $test->rawMaterial->id,
        'warehouse_id' => $test->warehouse->id,
        'type' => 'entry',
        'quantity' => '25',
        'cost_price' => '1200',
        'movement_date' => plantToday(),
        'supplier_id' => $test->supplier->id,
        'notes' => 'Factura 123',
    ], $override);
}

it('rejects the same entry sent twice and names the lot the first one created', function (): void {
    $this->post(route('inventory-movements.store'), repeatedEntryBody($this))->assertSessionHasNoErrors();
    $lot = InventoryBatch::query()->sole()->lot_number;

    $this->post(route('inventory-movements.store'), repeatedEntryBody($this))
        ->assertSessionHasErrors(['quantity' => __(ManualInventoryMovementService::REPEATED_ENTRY_MESSAGE, ['lot' => $lot])]);

    expect(InventoryBatch::query()->count())->toBe(1)
        ->and((string) InventoryBatch::query()->sole()->remaining_quantity)->toBe('25.0000');
});

it('accepts a second entry that differs in any field', function (array $override): void {
    $this->post(route('inventory-movements.store'), repeatedEntryBody($this))->assertSessionHasNoErrors();

    $this->post(route('inventory-movements.store'), repeatedEntryBody($this, $override))->assertSessionHasNoErrors();

    expect(InventoryBatch::query()->count())->toBe(2);
})->with([
    'otra cantidad' => [['quantity' => '26']],
    'otro precio' => [['cost_price' => '1300']],
    'otra nota' => [['notes' => 'Factura 124']],
    'sin nota' => [['notes' => null]],
    'otro vencimiento' => [['expiry_date' => '2027-12-31']],
    'otra fecha' => [fn (): array => ['movement_date' => Carbon::parse(plantToday())->subDay()->toDateString()]],
    'otro proveedor' => [fn (): array => ['supplier_id' => Supplier::factory()->create()->id]],
    'otra bodega' => [fn (): array => ['warehouse_id' => Warehouse::factory()->factory()->create()->id]],
    'otra materia prima' => [fn (): array => ['raw_material_id' => RawMaterial::factory()->create()->id]],
]);

it('accepts the same entry once the window has passed, or from another user', function (): void {
    $this->post(route('inventory-movements.store'), repeatedEntryBody($this))->assertSessionHasNoErrors();

    $this->travel((int) config('production.repeated_entry_window_seconds') + 1)->seconds();
    $this->post(route('inventory-movements.store'), repeatedEntryBody($this))->assertSessionHasNoErrors();

    $this->actingAs(userWithRole(SystemRole::Admin, ['email_verified_at' => now()]))
        ->post(route('inventory-movements.store'), repeatedEntryBody($this))->assertSessionHasNoErrors();

    expect(InventoryBatch::query()->count())->toBe(3);
});

it('accepts a second drum added to the lot just created, and still rejects that addition sent twice', function (): void {
    $this->post(route('inventory-movements.store'), repeatedEntryBody($this))->assertSessionHasNoErrors();
    $batch = InventoryBatch::query()->sole();
    // Sumar al lote: el formulario pone el precio del lote y no manda proveedor ni vencimiento.
    $addition = repeatedEntryBody($this, ['batch_id' => $batch->id, 'supplier_id' => null]);

    $this->post(route('inventory-movements.store'), $addition)->assertSessionHasNoErrors();
    $this->post(route('inventory-movements.store'), $addition)
        ->assertSessionHasErrors(['quantity' => __(ManualInventoryMovementService::REPEATED_ENTRY_MESSAGE, ['lot' => $batch->lot_number])]);

    expect(InventoryBatch::query()->count())->toBe(1)
        ->and((string) $batch->fresh()->remaining_quantity)->toBe('50.0000');
});

it('accepts a new lot right after an identical addition to an older lot of the same supplier', function (): void {
    // El lote viejo entra por el formulario, como todos: su primera entrada es la que lo crea.
    $this->post(route('inventory-movements.store'), repeatedEntryBody($this, ['quantity' => '10']))->assertSessionHasNoErrors();
    $older = InventoryBatch::query()->sole();

    $this->post(route('inventory-movements.store'), repeatedEntryBody($this, ['batch_id' => $older->id, 'supplier_id' => null]))
        ->assertSessionHasNoErrors();
    $this->post(route('inventory-movements.store'), repeatedEntryBody($this))->assertSessionHasNoErrors();

    expect(InventoryBatch::query()->count())->toBe(2)
        ->and((string) $older->fresh()->remaining_quantity)->toBe('35.0000');
});

it('leaves repeated entries to callers that do not ask for the check, like the importer', function (): void {
    $service = app(ManualInventoryMovementService::class);
    $data = repeatedEntryBody($this);

    $service->storeMovement($data, $this->user->id);
    $service->storeMovement($data, $this->user->id);

    expect(InventoryBatch::query()->count())->toBe(2);
});
