<?php

declare(strict_types=1);

namespace App\Actions\Quotations;

use App\Enums\QuotationStatus;
use App\Models\Quotation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateQuotationStatusAction
{
    public function execute(Quotation $quotation, QuotationStatus $status): Quotation
    {
        return DB::transaction(function () use ($quotation, $status): Quotation {
            $lockedQuotation = Quotation::query()->where('id', $quotation->id)->lockForUpdate()->first();

            if ($lockedQuotation === null) {
                throw ValidationException::withMessages([
                    'status' => __('La cotización ya no existe.'),
                ]);
            }

            if ($lockedQuotation->convert_to_order_id !== null) {
                throw ValidationException::withMessages([
                    'status' => __('No se puede cambiar el estado de una cotización convertida en pedido.'),
                ]);
            }

            if (! $lockedQuotation->status->canTransitionTo($status)) {
                throw ValidationException::withMessages([
                    'status' => __('La transición de estado no es válida.'),
                ]);
            }

            $lockedQuotation->update(['status' => $status]);

            return $lockedQuotation->fresh();
        });
    }
}
