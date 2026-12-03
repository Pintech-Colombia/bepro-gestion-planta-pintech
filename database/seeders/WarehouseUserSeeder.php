<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\SystemRole;
use App\Enums\WarehouseType;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\DeploymentEnvironment;
use Illuminate\Database\Seeder;

class WarehouseUserSeeder extends Seeder
{
    /**
     * Bodegas de los usuarios de prueba: solo donde `UserSeeder` los crea (local y testing). En staging y producción los
     * usuarios son reales y sus bodegas se asignan desde la pantalla.
     */
    public function run(): void
    {
        if (DeploymentEnvironment::isProtected()) {
            $this->command?->warn('WarehouseUserSeeder omitido: las bodegas de cada usuario se asignan desde la pantalla.');

            return;
        }

        $warehouses = Warehouse::query()->orderBy('name')->get();

        // Debe coincidir con WarehouseSeeder (antes se usaba "Planta Neiva", que no existe).
        $defaultPivotWarehouse = $warehouses->firstWhere('name', 'Bodega Neiva')
            ?? $warehouses->first();

        $factoryWarehouse = Warehouse::query()
            ->where('type', WarehouseType::Factory->value)
            ->first();

        $adminUsers = User::query()->role(SystemRole::Admin->value)->get();
        foreach ($adminUsers as $admin) {
            $sync = [];
            foreach ($warehouses as $warehouse) {
                $sync[$warehouse->id] = [
                    'is_default' => $defaultPivotWarehouse && $warehouse->id === $defaultPivotWarehouse->id,
                ];
            }

            $admin->warehouses()->syncWithoutDetaching($sync);
        }

        // Producción y Coordinación comercial trabajan en la fábrica: ahí entra el PT y desde ahí se despacha.
        foreach (User::query()->role([SystemRole::Production->value, SystemRole::CommercialCoordination->value])->get() as $plantUser) {
            if ($factoryWarehouse !== null) {
                $plantUser->warehouses()->syncWithoutDetaching([
                    $factoryWarehouse->id => ['is_default' => true],
                ]);
            }
        }

        $commercialUsers = User::query()->role(SystemRole::Commercial->value)->get();
        foreach ($commercialUsers as $commercialUser) {
            $sync = [];
            foreach ($warehouses as $warehouse) {
                $sync[$warehouse->id] = [
                    'is_default' => $defaultPivotWarehouse && $warehouse->id === $defaultPivotWarehouse->id,
                ];
            }

            $commercialUser->warehouses()->syncWithoutDetaching($sync);
        }
    }
}
