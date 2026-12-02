<?php

declare(strict_types=1);

namespace App\Actions\Warehouses;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Los usuarios asignados a una bodega y cuál es su bodega por defecto. Da acceso a datos, así que queda en la auditoría:
 * es una tabla intermedia sin modelo, y Spatie no la registra sola.
 */
class AssignWarehouseUsersAction
{
    /**
     * @param  Collection<int, array{user_id: int, is_default: bool}>  $userItems
     */
    public function execute(Warehouse $warehouse, Collection $userItems): void
    {
        DB::transaction(function () use ($warehouse, $userItems): void {
            // Antes de leer: si dos personas guardan a la vez, la segunda compara contra lo que dejó la primera. Los
            // usuarios, porque su bodega por defecto también se cambia desde otra bodega.
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            User::query()->whereKey($userItems->pluck('user_id')->all())->orderBy('id')->lockForUpdate()->get(['id']);

            $before = $warehouse->users()->get(['users.id', 'users.is_active']);
            $defaultsBefore = $before->mapWithKeys(fn (User $user): array => [$user->id => (bool) $user->pivot->is_default]);

            $requested = $userItems->mapWithKeys(fn (array $item): array => [$item['user_id'] => ['is_default' => $item['is_default']]]);

            // El formulario solo lista usuarios activos: se conservan las asignaciones de los inactivos (incluida su bodega
            // por defecto), para que al reactivarlos vuelvan con sus bodegas.
            $inactiveAssignments = $before
                ->filter(fn (User $user): bool => ! $user->is_active)
                ->mapWithKeys(fn (User $user): array => [$user->id => ['is_default' => (bool) $user->pivot->is_default]]);

            $after = $requested->all() + $inactiveAssignments->all();
            $warehouse->users()->sync($after);

            $defaultUserIds = $requested->filter(fn (array $pivot): bool => $pivot['is_default'])->keys()->all();
            $losingDefault = $this->clearOtherDefaults($warehouse, $defaultUserIds);

            $defaultsAfter = collect($after)->map(fn (array $pivot): bool => $pivot['is_default']);

            $this->record(
                $warehouse,
                added: $defaultsAfter->keys()->diff($defaultsBefore->keys())->values()->all(),
                removed: $defaultsBefore->keys()->diff($defaultsAfter->keys())->values()->all(),
                default: $defaultsAfter->filter(fn (bool $isDefault, int $id): bool => $isDefault && ! $defaultsBefore->get($id, false))->keys()->all(),
                noLongerDefault: $defaultsBefore->filter(fn (bool $wasDefault, int $id): bool => $wasDefault && ! $defaultsAfter->get($id, false))->keys()->all(),
            );

            foreach (Warehouse::query()->whereKey($losingDefault->keys())->orderBy('id')->get() as $other) {
                $this->record($other, noLongerDefault: $losingDefault[$other->id]);
            }
        }, attempts: 3);
    }

    /**
     * Cada usuario tiene una sola bodega por defecto: la nueva le quita la marca a la que tenía.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, list<int>> Por bodega, los usuarios que la dejan de tener por defecto.
     */
    private function clearOtherDefaults(Warehouse $warehouse, array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        $others = fn () => DB::table('warehouse_user')
            ->whereIn('user_id', $userIds)
            ->where('warehouse_id', '!=', $warehouse->id)
            ->where('is_default', true);

        $losing = $others()->get(['warehouse_id', 'user_id'])
            ->groupBy('warehouse_id')
            ->map(fn (Collection $rows): array => $rows->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->values()->all());

        $others()->update(['is_default' => false, 'updated_at' => now()]);

        return $losing;
    }

    /**
     * @param  list<int>  $added
     * @param  list<int>  $removed
     * @param  list<int>  $default
     * @param  list<int>  $noLongerDefault
     */
    private function record(Warehouse $warehouse, array $added = [], array $removed = [], array $default = [], array $noLongerDefault = []): void
    {
        $changed = [...$added, ...$removed, ...$default, ...$noLongerDefault];

        if ($changed === []) {
            return;
        }

        // Nombre y correo, no IDs: la auditoría se lee igual aunque el usuario ya no exista, y dos personas con el mismo
        // nombre se distinguen.
        $names = User::query()->whereKey(array_unique($changed))->orderBy('name')->orderBy('id')->get(['id', 'name', 'email'])
            ->mapWithKeys(fn (User $user): array => [$user->id => "{$user->name} ({$user->email})"]);
        $list = fn (array $ids): ?string => $names->only($ids)->implode(', ') ?: null;

        activity('bodegas')
            ->performedOn($warehouse)
            ->event('users_assigned')
            ->withProperties([
                'added_users' => $list($added),
                'removed_users' => $list($removed),
                'default_users' => $list($default),
                'no_longer_default_users' => $list($noLongerDefault),
            ])
            ->log("Usuarios de la bodega \"{$warehouse->name}\" modificados");
    }
}
