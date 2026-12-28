<?php

declare(strict_types=1);

namespace App\Filters;

use App\Models\RawMaterialFamily;

class RawMaterialFilter extends QueryFilter
{
    protected array $filterable = ['search', 'status', 'family'];

    /**
     * Qué MP incluye una descarga: con un filtro puesto, la hoja no es de todo el inventario y tiene que decirlo.
     *
     * @param  array<string, mixed>  $filters  Los filtros validados de la pantalla.
     */
    public static function describe(array $filters): string
    {
        $family = $filters['family'] ?? null;
        $search = $filters['search'] ?? null;

        return implode(' · ', array_filter([
            $family === null ? null : 'Familia '.RawMaterialFamily::query()->whereKey($family)->value('name'),
            match ($filters['status'] ?? null) {
                'active' => 'Activas',
                'inactive' => 'Inactivas',
                default => null,
            },
            $search === null ? null : "Búsqueda «{$search}»",
        ])) ?: 'Todas';
    }

    protected function search(string $value): void
    {
        // También por categoría: «aditivo» trae los aditivos, «base agua» los de base agua.
        $this->applySearch(['code', 'category.name'], $value);
    }

    protected function status(string $value): void
    {
        $this->applyActiveStatus($value);
    }

    protected function family(string $value): void
    {
        $this->builder->whereHas('category', fn ($category) => $category->where('family_id', $value));
    }
}
