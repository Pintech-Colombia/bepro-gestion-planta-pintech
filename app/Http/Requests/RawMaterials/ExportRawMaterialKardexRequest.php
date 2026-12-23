<?php

declare(strict_types=1);

namespace App\Http\Requests\RawMaterials;

use App\Http\Requests\Concerns\ReadsKardexRange;
use App\Models\RawMaterial;
use Illuminate\Foundation\Http\FormRequest;

class ExportRawMaterialKardexRequest extends FormRequest
{
    use ReadsKardexRange;

    /** La ruta ya exige `inventory_movements.view`; aquí, además, poder ver la materia prima. */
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
        return $this->kardexRangeRules();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return $this->kardexRangeAttributes();
    }
}
