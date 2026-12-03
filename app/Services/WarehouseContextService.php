<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WarehouseType;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;

class WarehouseContextService
{
    /**
     * Las bodegas activas en las que trabaja: donde puede registrar movimientos de PT y las de su selector.
     *
     * @return Collection<int, Warehouse>
     */
    public function availableWarehouses(User $user): Collection
    {
        return Warehouse::query()
            ->visibleTo($user)
            ->active()
            ->select('id', 'name', 'city', 'type', 'is_active')
            ->orderBy('name')
            ->get();
    }

    public function resolveCurrentWarehouse(User $user, ?int $sessionWarehouseId = null): ?Warehouse
    {
        $available = $this->availableWarehouses($user);

        if ($available->isEmpty()) {
            return null;
        }

        if ($sessionWarehouseId !== null) {
            $currentFromSession = $available->firstWhere('id', $sessionWarehouseId);

            if ($currentFromSession) {
                return $currentFromSession;
            }
        }

        $defaultWarehouse = $user->defaultWarehouse();
        if ($defaultWarehouse) {
            $currentFromDefault = $available->firstWhere('id', $defaultWarehouse->id);
            if ($currentFromDefault) {
                return $currentFromDefault;
            }
        }

        return $available->first();
    }

    /**
     * Resolves the most appropriate warehouse for raw material movements: only the factory receives them.
     */
    public function resolveMovementWarehouse(?Warehouse $currentWarehouse): ?Warehouse
    {
        if ($currentWarehouse !== null && $currentWarehouse->isFactory()) {
            return $currentWarehouse;
        }

        // Con más de una fábrica, siempre la misma: sin `orderBy`, PostgreSQL devuelve la que encuentre primero.
        $factoryWarehouse = Warehouse::query()->where('type', WarehouseType::Factory->value)->where('is_active', true)->orderBy('id')->first();

        return $factoryWarehouse ?? $currentWarehouse;
    }
}
