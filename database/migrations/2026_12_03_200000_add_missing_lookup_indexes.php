<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices de las consultas que la aplicación hace en cada pantalla (auditoría preproducción, tanda 2). PostgreSQL no indexa
 * las claves foráneas solo: sin estos, el listado de pedidos, la ficha de producto y de MP, el historial de movimientos y el
 * detalle de la OP recorren tablas que crecen todos los días.
 *
 * Quita dos índices que repiten el comienzo de otro: cada escritura los actualizaba sin que ninguna consulta los necesite.
 * Solo agrega y quita índices: la imagen anterior funciona igual con o sin ellos.
 */
return new class extends Migration
{
    /** @var array<string, list<list<string>>> */
    private const INDEXES = [
        'sales_order_items' => [['sales_order_id'], ['product_variant_id']],
        'quotation_items' => [['product_variant_id']],
        'sales_orders' => [['status', 'created_by'], ['created_by']],
        'finished_product_batches' => [['product_variant_id']],
        'production_order_details' => [['raw_material_id']],
        'production_order_line_adjustments' => [['raw_material_id']],
        'inventory_movements' => [['movement_date', 'id'], ['batch_id']],
        'finished_inventory_movements' => [['production_order_id'], ['finished_product_batch_id']],
    ];

    /** @var array<string, list<string>> Repiten el comienzo de `(raw_material_id, entry_date, id)` y `(production_order_id, step_order)`. */
    private const REDUNDANT = [
        'inventory_batches' => ['raw_material_id', 'entry_date'],
        'production_order_details' => ['production_order_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach ($indexes as $columns) {
                    $blueprint->index($columns);
                }
            });
        }

        foreach (self::REDUNDANT as $table => $columns) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($columns));
        }
    }

    public function down(): void
    {
        foreach (self::REDUNDANT as $table => $columns) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns));
        }

        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach ($indexes as $columns) {
                    $blueprint->dropIndex($columns);
                }
            });
        }
    }
};
