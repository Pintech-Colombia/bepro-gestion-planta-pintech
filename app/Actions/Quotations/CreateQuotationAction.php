<?php

declare(strict_types=1);

namespace App\Actions\Quotations;

use App\Enums\QuotationStatus;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Quotations\QuotationLineBuilder;
use App\Services\TimezoneService;
use Illuminate\Support\Facades\DB;

/**
 * Crea la cotización en borrador, con sus líneas. Los precios van antes que el número: pedirlo hace esperar a las demás
 * cotizaciones, y un error de precio no debe llegar a bloquearlas.
 */
class CreateQuotationAction
{
    public function __construct(
        private readonly QuotationLineBuilder $lineBuilder,
        private readonly TimezoneService $timezone,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, User $user): Quotation
    {
        return DB::transaction(function () use ($data, $user): Quotation {
            $ivaPercentage = isset($data['iva_percentage']) ? (string) $data['iva_percentage'] : '19';
            ['items' => $preparedItems, 'totals' => $totals] = $this->lineBuilder->price($data['items'] ?? [], $ivaPercentage);

            $quotation = Quotation::create([
                'client_id' => $data['client_id'],
                'client_business_name' => $data['client_business_name'] ?? null,
                'client_nit' => $data['client_nit'] ?? null,
                'client_contact_name' => $data['client_contact_name'] ?? null,
                'client_phone' => $data['client_phone'] ?? null,
                'quotation_number' => $this->generateQuotationNumber(),
                'technology' => $data['technology'] ?? null,
                'line' => $data['line'] ?? null,
                'thickness_mils' => $data['thickness_mils'] ?? null,
                'application_method' => $data['application_method'] ?? null,
                'quotation_date' => $data['quotation_date'] ?? $this->timezone->todayInPlant(),
                'validity_days' => $data['validity_days'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'delivery_time' => $data['delivery_time'] ?? null,
                'area' => $data['area'] ?? null,
                'notes' => $data['notes'] ?? null,
                'subtotal' => $totals['subtotal'],
                'iva_percentage' => $ivaPercentage,
                'iva_amount' => $totals['iva_amount'],
                'total' => $totals['total'],
                'status' => QuotationStatus::Draft,
                'created_by' => $user->id,
            ]);

            // La cotización ya deja su entrada al crearse: sus líneas solo se auditan cuando cambian después.
            foreach ($preparedItems as $index => $item) {
                $quotation->items()->make($this->lineBuilder->itemAttributes($item, $index))->disableLogging()->save();
            }

            return $quotation->load(['client', 'creator', 'items.product', 'items.productVariant']);
        });
    }

    private function generateQuotationNumber(): int
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(801339)');
        }

        $startNumber = (int) config('quotation.start_number', 1);
        $lastNumber = Quotation::query()->max('quotation_number');

        // Igual que el lote de la OP: subir el número inicial surte efecto aunque ya existan cotizaciones (por ejemplo,
        // de prueba), y bajarlo nunca repite un número.
        return $lastNumber === null ? $startNumber : max((int) $lastNumber + 1, $startNumber);
    }
}
