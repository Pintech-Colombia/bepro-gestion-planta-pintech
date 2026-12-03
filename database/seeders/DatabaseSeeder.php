<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Base: en todos los entornos.
        $this->call([
            UnitsOfMeasureSeeder::class,
            WarehouseSeeder::class,
            RolePermissionSeeder::class,
        ]);

        // Usuarios de prueba y sus bodegas: solo en local y testing.
        $this->call([
            UserSeeder::class,
            WarehouseUserSeeder::class,
        ]);

        // Datos de prueba (`DemoDataSeeder`): local, testing y staging; nunca producción.
        $this->call([
            RawMaterialCategorySeeder::class,
            RawMaterialSeeder::class,
            ProductCategorySeeder::class,
            ProductSeeder::class,
            InventoryBatchSeeder::class,
            ProductVariantSeeder::class,
            FormulaSeeder::class,
            SalesOrderSeeder::class,
        ]);
    }
}
