<?php

declare(strict_types=1);

namespace App\Http\Requests\RawMaterials;

use App\Http\Requests\Concerns\ReadsKardexRange;
use App\Models\RawMaterial;
use Illuminate\Foundation\Http\FormRequest;

class ShowRawMaterialRequest extends FormRequest
{
    use ReadsKardexRange;

    public function authorize(): bool
    {
        $rawMaterial = $this->route('raw_material');

        return $rawMaterial instanceof RawMaterial
            && ($this->user()?->can('view', $rawMaterial) ?? false);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // Lotes con existencia, historial, precios de los lotes, consumo y Kardex: una sola barra de pestañas.
            'batches' => ['nullable', 'string', 'in:active,exhausted,prices,consumption,kardex'],
            'batches_page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'kardex_page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            ...$this->kardexRangeRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'batches' => 'pestaña de lotes y consumo',
            'batches_page' => 'página del historial de lotes',
            'kardex_page' => 'página del Kardex',
            ...$this->kardexRangeAttributes(),
        ];
    }

    /**
     * Pestaña activa de la sección de lotes y consumo en la ficha.
     */
    public function batchesTab(): string
    {
        $tab = $this->validated('batches');

        return is_string($tab) && $tab !== '' ? $tab : 'active';
    }
}
