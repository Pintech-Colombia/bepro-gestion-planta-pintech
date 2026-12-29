<?php

declare(strict_types=1);

namespace App\Actions\Quotations;

use App\Enums\QuotationStatus;
use App\Models\ProductVariant;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Services\DecimalCalculator;
use App\Services\Quotations\QuotationLineBuilder;
use App\Support\LinePairing;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateQuotationAction
{
    public function __construct(
        private readonly QuotationLineBuilder $lineBuilder,
        private readonly DecimalCalculator $calculator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Quotation $quotation, array $data): Quotation
    {
        return DB::transaction(function () use ($quotation, $data): Quotation {
            $lockedQuotation = Quotation::query()->where('id', $quotation->id)->lockForUpdate()->first();

            if ($lockedQuotation?->status !== QuotationStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => __('Solo se pueden editar cotizaciones en borrador.'),
                ]);
            }

            $ivaPercentage = isset($data['iva_percentage']) ? (string) $data['iva_percentage'] : '19';
            ['items' => $preparedItems, 'totals' => $totals] = $this->lineBuilder->price(
                $data['items'] ?? [],
                $ivaPercentage,
                $lockedQuotation->keptRecords()['variant_ids'],
            );

            // Sobre la copia bloqueada: la del controlador se leyó antes de esperar el bloqueo, y con ella una edición
            // simultánea dejaba los totales de una y las líneas de la otra.
            $lockedQuotation->update([
                'client_id' => $data['client_id'],
                'client_business_name' => $data['client_business_name'] ?? null,
                'client_nit' => $data['client_nit'] ?? null,
                'client_contact_name' => $data['client_contact_name'] ?? null,
                'client_phone' => $data['client_phone'] ?? null,
                'technology' => $data['technology'] ?? null,
                'line' => $data['line'] ?? null,
                'thickness_mils' => $data['thickness_mils'] ?? null,
                'application_method' => $data['application_method'] ?? null,
                'quotation_date' => $data['quotation_date'] ?? $lockedQuotation->quotation_date,
                'validity_days' => $data['validity_days'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'delivery_time' => $data['delivery_time'] ?? null,
                'area' => $data['area'] ?? null,
                'notes' => $data['notes'] ?? null,
                'subtotal' => $totals['subtotal'],
                'iva_percentage' => $ivaPercentage,
                'iva_amount' => $totals['iva_amount'],
                'total' => $totals['total'],
            ]);

            $this->syncItems($lockedQuotation, $preparedItems);

            return $lockedQuotation->fresh(['client', 'creator', 'items.product', 'items.productVariant']);
        });
    }

    /**
     * Las líneas de la cotización editada, una por una por el modelo para que se auditen: las que siguen se actualizan,
     * las nuevas se crean y las que se quitaron se borran. El formulario no envía el id de cada línea, así que se
     * emparejan por presentación (`LinePairing`), desempatando por color y luego por la línea idéntica: con dos líneas de
     * la misma presentación en distinto color, la que sigue es la del mismo color. Quitar una del medio no cambia las demás.
     *
     * @param  list<array<string, mixed>>  $preparedItems
     */
    private function syncItems(Quotation $quotation, array $preparedItems): void
    {
        // Producto y presentación enteros: el identificador de la auditoría los usa al actualizar o borrar cada línea.
        $existing = $quotation->items()->with(['product', 'productVariant'])->orderBy('sort_order')->orderBy('id')->get()->values();
        $signature = fn (array $item): array => [
            (string) $item['product_variant_id'],
            (string) ($item['color'] ?? ''),
            implode('|', [
                $item['product_variant_id'],
                $item['type'] ?? '',
                $item['description'] ?? '',
                $item['color'] ?? '',
                $this->calculator->round((string) $item['quantity'], 0),
                $this->calculator->round((string) $item['price_adjustment_pct'], 2),
                $this->calculator->round((string) $item['unit_price'], 4),
            ]),
        ];

        $pairs = LinePairing::pair(
            $existing->map(fn (QuotationItem $line): array => $signature([
                'product_variant_id' => $line->product_variant_id,
                'type' => $line->type?->value,
                'description' => $line->description,
                'color' => $line->color,
                'quantity' => $line->quantity,
                'price_adjustment_pct' => $line->price_adjustment_pct,
                'unit_price' => $line->unit_price,
            ]))->all(),
            array_map($signature, $preparedItems),
        );
        $pairedExisting = array_flip($pairs);

        $existing->each(function (QuotationItem $line, int $index) use ($pairedExisting, $quotation): void {
            if (! isset($pairedExisting[$index])) {
                $line->setRelation('quotation', $quotation)->delete();
            }
        });

        // Las presentaciones de las líneas nuevas, con su producto, en una consulta: la auditoría de cada una las nombra y,
        // sin esto, las consultaría línea por línea con la cotización bloqueada.
        $newVariantIds = collect($preparedItems)->reject(fn (array $item, int $index): bool => isset($pairs[$index]))->pluck('product_variant_id');
        $newVariants = $newVariantIds->isEmpty()
            ? collect()
            : ProductVariant::query()->with('product')->whereKey($newVariantIds->unique()->all())->get()->keyBy('id');

        foreach ($preparedItems as $index => $item) {
            $line = isset($pairs[$index]) ? $existing[$pairs[$index]] : null;

            if ($line === null) {
                $variant = $newVariants->get((int) $item['product_variant_id']);
                $line = new QuotationItem(['quotation_id' => $quotation->id]);
                $line->setRelation('productVariant', $variant)->setRelation('product', $variant?->product);
            }

            $line->fill($this->lineBuilder->itemAttributes($item, $index))->setRelation('quotation', $quotation)->save();
        }
    }
}
