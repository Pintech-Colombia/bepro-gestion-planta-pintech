<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El contenido de la presentación (galones) pasa a ser obligatorio. Antes, vacío contaba como 1 galón.
 *
 * Nunca llena las vacías: si era un cuñete, el 1 sería falso y movería costos e inventario. Si queda alguna, se detiene y
 * dice cuáles son para escribirlas a mano.
 *
 * El índice de expresión de la presentación se quita antes del `->change()` y se vuelve a crear después: en SQLite el
 * cambio reconstruye la tabla y no lo conserva bien (queda único por `product_id`).
 */
return new class extends Migration
{
    private const PRESENTATION_INDEX = 'product_variants_product_presentation_lower_unique';

    public function up(): void
    {
        $empty = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereNull('product_variants.presentation_value')
            ->orderBy('product_variants.id')
            ->get(['product_variants.id', 'product_variants.presentation_label', 'products.name as product_name'])
            ->map(fn (object $variant): string => "#{$variant->id} «{$variant->product_name}» · «{$variant->presentation_label}»");

        if ($empty->isNotEmpty()) {
            throw new RuntimeException(
                'Presentaciones sin contenido en galones; escríbelo a mano y vuelve a migrar: '.$empty->implode('; ')
            );
        }

        $this->changeNullability(false);
    }

    public function down(): void
    {
        $this->changeNullability(true);
    }

    private function changeNullability(bool $nullable): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::PRESENTATION_INDEX);

        Schema::table('product_variants', function (Blueprint $table) use ($nullable) {
            $table->decimal('presentation_value', 12, 4)->nullable($nullable)->change();
        });

        DB::statement('CREATE UNIQUE INDEX '.self::PRESENTATION_INDEX.' ON product_variants (product_id, LOWER(presentation_label))');
    }
};
