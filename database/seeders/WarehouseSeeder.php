<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\WarehouseType;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

class WarehouseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Solo la primera vez, con la tabla vacía: después las bodegas se editan desde la aplicación (o con una migración de
        // datos), y buscarlas otra vez volvería a crear una renombrada con su nombre viejo.
        if (Warehouse::query()->exists()) {
            $this->command?->info('Warehouse: ya hay registros, se omite.');

            return;
        }

        $warehouses = [
            [
                'name' => 'Planta Cali',
                'city' => 'Cali',
                'address' => 'Sede Principal Cali',
                'type' => WarehouseType::Factory,
                'is_active' => true,
            ],
            [
                'name' => 'Bodega Neiva',
                'city' => 'Neiva',
                'address' => 'Sede Neiva',
                'type' => WarehouseType::Storage,
                'is_active' => true,
            ],
        ];

        foreach ($warehouses as $warehouse) {
            Warehouse::firstOrCreate(
                ['name' => $warehouse['name']],
                $warehouse
            );
        }
    }
}
