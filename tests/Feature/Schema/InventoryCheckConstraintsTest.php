<?php

declare(strict_types=1);

use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Los CHECK de inventario son la última barrera: si un servicio deja pasar un saldo negativo, mayor que lo que entró o
 * una cantidad en cero, la base lo rechaza. Solo existen en PostgreSQL (SQLite no aplica los CHECK que se agregan con
 * ALTER TABLE).
 */

/**
 * Cada CHECK con una actualización que viola solo ese CHECK, o el primero por orden alfabético (PostgreSQL los evalúa
 * así): un saldo inicial negativo obliga a romper también otro.
 *
 * @return array<string, array{string, string}>
 */
function inventoryCheckViolations(): array
{
    return [
        'inventory_batches_initial_quantity_non_negative' => [
            'inventory_batches',
            'UPDATE inventory_batches SET initial_quantity = -1, remaining_quantity = -1 WHERE id = ?',
        ],
        'inventory_batches_remaining_quantity_non_negative' => [
            'inventory_batches',
            'UPDATE inventory_batches SET remaining_quantity = -1 WHERE id = ?',
        ],
        'inventory_batches_remaining_lte_initial' => [
            'inventory_batches',
            'UPDATE inventory_batches SET remaining_quantity = 100.0001 WHERE id = ?',
        ],
        'inventory_batches_unit_price_non_negative' => [
            'inventory_batches',
            'UPDATE inventory_batches SET unit_price = -1 WHERE id = ?',
        ],
        'inventory_movements_quantity_positive' => [
            'inventory_movements',
            'UPDATE inventory_movements SET quantity = 0 WHERE id = ?',
        ],
        'inventory_movements_cost_price_non_negative' => [
            'inventory_movements',
            'UPDATE inventory_movements SET cost_price = -1 WHERE id = ?',
        ],
    ];
}

$onlyOnPostgres = fn (): bool => DB::connection()->getDriverName() !== 'pgsql';

test('every inventory CHECK exists on its table', function (): void {
    foreach (inventoryCheckViolations() as $name => [$table]) {
        $exists = DB::scalar(
            'SELECT COUNT(*) FROM pg_constraint WHERE contype = ? AND conrelid = ?::regclass AND conname = ?',
            ['c', $table, $name],
        );

        expect((int) $exists)->toBe(1, "Falta el CHECK {$name} en {$table}");
    }
})->skip($onlyOnPostgres, 'Los CHECK de inventario solo existen en PostgreSQL');

test('each inventory CHECK rejects the value it forbids', function (string $name): void {
    [$table, $sql] = inventoryCheckViolations()[$name];

    $batch = InventoryBatch::factory()->create([
        'initial_quantity' => '100',
        'remaining_quantity' => '100',
        'unit_price' => '10',
    ]);
    $movement = InventoryMovement::factory()->create([
        'raw_material_id' => $batch->raw_material_id,
        'warehouse_id' => $batch->warehouse_id,
        'batch_id' => $batch->id,
        'quantity' => '5',
        'cost_price' => '10',
    ]);
    $id = $table === 'inventory_batches' ? $batch->id : $movement->id;

    try {
        // La transacción anidada deja un punto de guardado: el error no aborta la transacción del test.
        DB::transaction(fn () => DB::update($sql, [$id]));
        $this->fail("La base aceptó un valor que {$name} prohíbe.");
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23514')
            ->and($exception->getMessage())->toContain($name);
    }
})->with(fn (): array => array_keys(inventoryCheckViolations()))
    ->skip($onlyOnPostgres, 'Los CHECK de inventario solo existen en PostgreSQL');
