<?php

declare(strict_types=1);

namespace App\Http\Requests\Quotations;

use App\Models\Quotation;
use Illuminate\Foundation\Http\FormRequest;

class UpdateQuotationStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $quotation = $this->route('quotation');

        return $quotation instanceof Quotation
            && ($this->user()?->can('updateStatus', $quotation) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Quotation $quotation */
        $quotation = $this->route('quotation');

        return [
            'status' => ['required', $quotation->status->transitionRule()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['status.enum' => __('La transición de estado no es válida.')];
    }
}
