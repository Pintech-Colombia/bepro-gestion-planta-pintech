<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Rules\PlantDate;
use App\Services\TimezoneService;
use Carbon\CarbonImmutable;

/**
 * El rango de fechas del Kardex de una MP. Sin fechas, los últimos 3 meses. Acepta días futuros y los recorta a hoy: los
 * atajos «Esta semana», «Este mes» y «Este año» de `DateRangePicker` terminan después de hoy.
 */
trait ReadsKardexRange
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function kardexRangeRules(): array
    {
        // Sin un mínimo, una fecha anterior a 1900 rompía la descarga: Excel no las tiene.
        $date = PlantDate::make()->notBefore('2000-01-01', __('la fecha mínima'));

        return [
            'kardex_from' => ['bail', 'nullable', $date],
            'kardex_to' => ['bail', 'nullable', $date, 'after_or_equal:kardex_from'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function kardexRangeAttributes(): array
    {
        return [
            'kardex_from' => 'fecha inicial del Kardex',
            'kardex_to' => 'fecha final del Kardex',
        ];
    }

    /**
     * El primer y el último día del rango (`Y-m-d`), los dos incluidos.
     *
     * @return array{0: string, 1: string}
     */
    public function kardexRange(): array
    {
        $today = app(TimezoneService::class)->todayInPlant();
        $to = min($this->validated('kardex_to') ?? $today, $today);
        // Contados desde el final del rango, no desde hoy: con solo una fecha final vieja, el rango quedaría al revés.
        $from = $this->validated('kardex_from')
            ?? CarbonImmutable::parse($to)->subMonthsNoOverflow(3)->toDateString();

        return [min($from, $to), $to];
    }
}
