<?php

declare(strict_types=1);

namespace App\Http\Requests\PaintDevelopmentRequests;

use App\Enums\Permission;
use App\Models\PaintDevelopmentRequest;
use Illuminate\Foundation\Http\FormRequest;

class StorePaintDevelopmentRequest extends FormRequest
{
    use PaintDevelopmentRequestRules;

    public function authorize(): bool
    {
        // «Guardar y enviar» también envía: exige el permiso de enviar, no solo el de crear.
        return ($this->user()?->can('create', PaintDevelopmentRequest::class) ?? false)
            && ($this->boolean('_draft', true) || $this->user()->can(Permission::PaintDevelopmentRequestsSubmit->value));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->sharedRules();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return $this->sharedAttributes();
    }
}
