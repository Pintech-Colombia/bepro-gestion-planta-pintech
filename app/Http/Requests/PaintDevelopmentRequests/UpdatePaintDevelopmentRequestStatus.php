<?php

declare(strict_types=1);

namespace App\Http\Requests\PaintDevelopmentRequests;

use App\Models\PaintDevelopmentRequest;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePaintDevelopmentRequestStatus extends FormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('paintDevelopmentRequest');

        return $request instanceof PaintDevelopmentRequest
            && $this->user()?->can('updateStatus', $request);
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
