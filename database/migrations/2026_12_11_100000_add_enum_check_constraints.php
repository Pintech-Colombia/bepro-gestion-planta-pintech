<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CHECK para las columnas de enum que se crearon como `string` sin restricción (auditoría de enums, PR 1). Cada uno se
 * llama `{tabla}_{columna}_check`, el mismo nombre que PostgreSQL le da al CHECK de `->enum()`, y lista los valores
 * literales: la migración es historia y no lee el enum PHP. `EnumCheckConstraintsTest` comprueba que coincidan.
 *
 * Solo en PostgreSQL, como los demás CHECK del proyecto (SQLite no admite agregarlos después de crear la tabla). Un
 * valor nulo pasa el CHECK, así que las columnas nulas siguen igual. Compatible con volver a la imagen anterior: esa
 * imagen solo escribe estos valores. Antes de crearla se consultó staging: ningún valor fuera de estas listas.
 */
return new class extends Migration
{
    /**
     * @var array<string, array<string, list<string|int>>>
     */
    private const VALUES = [
        'quotations' => [
            'status' => ['draft', 'sent', 'accepted', 'rejected'],
            'payment_method' => ['cash', 'credit'],
            'validity_days' => [30, 45, 60],
        ],
        'quotation_items' => [
            'type' => ['primer', 'self_priming', 'topcoat', 'intermediate_coat', 'reducer'],
        ],
        'paint_development_requests' => [
            'status' => ['draft', 'submitted', 'in_review', 'approved', 'rejected'],
        ],
        'finished_inventory_movements' => [
            'reason' => ['production', 'return', 'adjustment', 'sale', 'sample', 'transfer', 'transformation', 'deterioration'],
        ],
        'production_remnant_movements' => [
            'type' => ['birth', 'consumption', 'write_off', 'correction', 'opened_unit'],
        ],
        'production_order_product_lines' => [
            'origin' => ['formula', 'added'],
        ],
        'formula_details' => [
            'costing_basis' => ['bulk', 'presentation'],
        ],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::VALUES as $table => $columns) {
            foreach ($columns as $column => $values) {
                $allowed = implode(', ', array_map(
                    fn (string|int $value): string => is_int($value) ? (string) $value : "'{$value}'",
                    $values,
                ));

                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_check CHECK ({$column} IN ({$allowed}))");
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::VALUES as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_{$column}_check");
            }
        }
    }
};
