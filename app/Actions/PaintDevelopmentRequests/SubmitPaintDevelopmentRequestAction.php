<?php

declare(strict_types=1);

namespace App\Actions\PaintDevelopmentRequests;

use App\Enums\PaintDevelopmentRequestStatus;
use App\Models\PaintDevelopmentRequest;
use App\Services\PaintDevelopmentRequests\PaintDevelopmentRequestSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubmitPaintDevelopmentRequestAction
{
    public function __construct(
        private readonly PaintDevelopmentRequestSender $sender,
    ) {}

    public function execute(PaintDevelopmentRequest $paintRequest): PaintDevelopmentRequest
    {
        return DB::transaction(function () use ($paintRequest): PaintDevelopmentRequest {
            $locked = PaintDevelopmentRequest::query()
                ->where('id', $paintRequest->id)
                ->lockForUpdate()
                ->first();

            if ($locked?->status !== PaintDevelopmentRequestStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => __('Solo se pueden enviar solicitudes en borrador.'),
                ]);
            }

            $this->sender->send($locked);

            return $locked->fresh();
        });
    }
}
