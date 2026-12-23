<?php

declare(strict_types=1);

namespace App\Http\Requests\RawMaterials;

use App\Models\RawMaterial;
use App\Rules\PlantDate;
use App\Services\TimezoneService;
use Illuminate\Foundation\Http\FormRequest;

/** Los filtros del inventario valorizado de MP: los usan la pantalla y su descarga a Excel. */
class IndexRawMaterialValuationRequest extends FormRequest
{
    /** La ruta ya exige `costs.view`; aquí, además, poder ver las materias primas. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', RawMaterial::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'family' => ['nullable', 'integer'],
            // El mismo mínimo del Kardex (`ReadsKardexRange`): Excel no tiene fechas anteriores a 1900.
            'date' => ['bail', 'nullable', PlantDate::make()->notFuture()->notBefore('2000-01-01', __('la fecha mínima'))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['date' => 'fecha de corte'];
    }

    /** El día que se valoriza (`Y-m-d`), contado completo. Sin fecha, hoy en la planta. */
    public function cutoffDate(): string
    {
        return $this->validated('date') ?? app(TimezoneService::class)->todayInPlant();
    }
}
