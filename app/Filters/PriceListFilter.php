<?php

declare(strict_types=1);

namespace App\Filters;

use Illuminate\Database\Eloquent\Builder;

class PriceListFilter extends QueryFilter
{
    protected array $filterable = [
        'search',
    ];

    protected function search(string $value): void
    {
        $this->builder->where(function (Builder $query) use ($value): void {
            $this->applySearchNested($query, ['name'], $value);

            // Solo presentaciones activas: la lista oculta las demás, y el producto saldría sin la que se buscó.
            $query->orWhereHas('variants', fn (Builder $variants) => $variants
                ->where('is_active', true)
                ->where(fn (Builder $match) => $this->applySearchNested($match, ['code', 'presentation_label'], $value)));
        });
    }
}
