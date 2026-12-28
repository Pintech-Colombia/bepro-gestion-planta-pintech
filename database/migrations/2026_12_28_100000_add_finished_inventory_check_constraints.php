<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La última barrera del inventario de producto terminado, como la de materia prima
 * (2026_04_30_200118_add_inventory_integrity_constraints): si un servicio falla, la base rechaza una existencia negativa
 * o un movimiento sin cantidad. Solo PostgreSQL: SQLite no admite agregar un CHECK a una tabla creada.
 */
return new class extends Migration
{
    /** @var array<string, array{string, string}> nombre => [tabla, condición] */
    private const CONSTRAINTS = [
        'finished_product_batch_stocks_quantity_non_negative' => ['finished_product_batch_stocks', 'quantity >= 0'],
        'finished_inventories_quantity_non_negative' => ['finished_inventories', 'quantity >= 0'],
        'finished_inventory_movements_quantity_positive' => ['finished_inventory_movements', 'quantity > 0'],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::CONSTRAINTS as $name => [$table, $condition]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$condition})");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::CONSTRAINTS as $name => [$table]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
        }
    }
};
