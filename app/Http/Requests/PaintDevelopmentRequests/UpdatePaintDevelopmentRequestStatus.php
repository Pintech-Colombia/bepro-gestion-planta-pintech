<?php

declare(strict_types=1);

namespace App\Http\Requests\PaintDevelopmentRequests;

use App\Enums\PaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePaintDevelopmentRequestStatus extends FormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('paintDevelopmentRequest');

        if (! $request instanceof PaintDevelopmentRequest || ! $this->user()?->can('updateStatus', $request)) {
            return false;
        }

        // Pasar un borrador a «Enviada» es enviarlo: exige poder enviarlo (`submit`), no solo revisarlo. Desde otro estado
        // no hay envío posible, y de eso responde la validación.
        return $request->status !== PaintDevelopmentRequestStatus::Draft
            || $this->input('status') !== PaintDevelopmentRequestStatus::Submitted->value
            || $this->user()->can('submit', $request);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var PaintDevelopmentRequest $request */
        $request = $this->route('paintDevelopmentRequest');

        return [
            'status' => ['required', $request->status->transitionRule()],
            'review_notes' => ['nullable', 'string', 'max:5000'],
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
