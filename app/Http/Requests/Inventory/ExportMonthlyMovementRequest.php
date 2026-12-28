<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\RawMaterial;
use App\Services\TimezoneService;
use Illuminate\Foundation\Http\FormRequest;

class ExportMonthlyMovementRequest extends FormRequest
{
    /** La ruta ya exige `inventory_movements.view`; aquí, además, poder ver los saldos de las materias primas. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', RawMaterial::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $currentMonth = substr(app(TimezoneService::class)->todayInPlant(), 0, 7);

        return [
            // Desde 2000: Excel no tiene fechas anteriores a 1900.
            'month' => ['bail', 'nullable', 'date_format:Y-m', 'after_or_equal:2000-01', "before_or_equal:{$currentMonth}"],
        ];
    }

    /** El mes pedido (`Y-m`). Sin él, el último mes cerrado, que es el que registra contabilidad. */
    public function month(): string
    {
        return $this->validated('month')
            ?? app(TimezoneService::class)->nowInPlant()->subMonthNoOverflow()->format('Y-m');
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['month' => 'mes'];
    }
}
