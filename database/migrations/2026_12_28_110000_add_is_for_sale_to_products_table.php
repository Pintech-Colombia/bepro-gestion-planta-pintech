<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Si el producto se vende. Uno que no (una pasta que solo va dentro de otros productos) se formula, se produce y tiene
     * inventario como cualquiera, pero no sale en la lista de precios ni se cotiza ni se pide.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_for_sale')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('is_for_sale');
        });
    }
};
