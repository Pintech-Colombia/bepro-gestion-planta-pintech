<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las columnas «por galón» van en la unidad del producto (galón, kilo, litro…): sin sufijo las cantidades, como
 * `production_orders.quantity`, y `kg_per_product_unit` el peso por unidad (no `kg_per_unit`, que en
 * `production_order_batch_consumptions` son los kilos de un envase del lote).
 *
 * Excepción única a la regla de dos despliegues (decidida el 2026-12-04, antes de producción): renombra en uno solo.
 * Si el despliegue falla, la imagen anterior no encuentra estas columnas hasta el siguiente; en staging solo hay datos
 * de prueba. Después de producción, un renombre se hace en dos despliegues.
 */
return new class extends Migration
{
    /** @var array<string, array<string, string>> tabla → nombre viejo → nombre nuevo */
    private const RENAMES = [
        'products' => [
            'reference_density_kg_per_gallon' => 'reference_kg_per_product_unit',
        ],
        'production_orders' => [
            'remnant_quantity_gallons' => 'remnant_quantity',
            'density_kg_per_gallon' => 'kg_per_product_unit',
        ],
        'production_remnants' => [
            'original_quantity_gallons' => 'original_quantity',
            'available_quantity_gallons' => 'available_quantity',
            'density_kg_per_gallon' => 'kg_per_product_unit',
            'cost_per_gallon' => 'unit_cost',
        ],
        'remnant_consumptions' => [
            'quantity_gallons' => 'quantity',
        ],
    ];

    public function up(): void
    {
        $this->rename(fn (string $old, string $new): array => [$old, $new]);

        // Los comentarios de la columna decían «galones» y «kg/galón» (solo PostgreSQL los guarda).
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("COMMENT ON COLUMN production_orders.remnant_quantity IS 'Saldo sobrante, en la unidad del producto'");
            DB::statement("COMMENT ON COLUMN production_orders.kg_per_product_unit IS 'Kilos por unidad del producto'");
        }
    }

    public function down(): void
    {
        $this->rename(fn (string $old, string $new): array => [$new, $old]);

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("COMMENT ON COLUMN production_orders.remnant_quantity_gallons IS 'Saldo sobrante informado (galones)'");
            DB::statement("COMMENT ON COLUMN production_orders.density_kg_per_gallon IS 'Densidad en kg/galón'");
        }
    }

    /**
     * @param  Closure(string, string): array{string, string}  $direction  de [viejo, nuevo] a [desde, hacia]
     */
    private function rename(Closure $direction): void
    {
        foreach (self::RENAMES as $tableName => $columns) {
            Schema::table($tableName, function (Blueprint $table) use ($columns, $direction): void {
                foreach ($columns as $old => $new) {
                    [$from, $to] = $direction($old, $new);
                    $table->renameColumn($from, $to);
                }
            });
        }
    }
};
