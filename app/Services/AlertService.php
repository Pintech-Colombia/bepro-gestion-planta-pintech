<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\RecalculationKind;
use App\Models\Alert;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\RawMaterial;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class AlertService
{
    public function __construct(
        private readonly DecimalCalculator $calculator,
        private readonly TimezoneService $timezone,
    ) {}

    public function unresolvedCount(?User $user): int
    {
        return Alert::query()
            ->visibleTo($user)
            ->where('is_resolved', false)
            ->count();
    }

    /**
     * @return array{stock_bajo: int, vencimiento_proximo: int, variacion_precio: int, paint_development_request: int, sobreconsumo: int, fallo_recalculo: int, sicoq: int}
     */
    public function unresolvedBreakdown(?User $user): array
    {
        $counts = Alert::query()
            ->visibleTo($user)
            ->selectRaw('type, COUNT(*) as total')
            ->where('is_resolved', false)
            ->groupBy('type')
            ->pluck('total', 'type');

        return [
            'stock_bajo' => (int) ($counts[AlertType::StockBajo->value] ?? 0),
            'vencimiento_proximo' => (int) ($counts[AlertType::VencimientoProximo->value] ?? 0),
            'variacion_precio' => (int) ($counts[AlertType::VariacionPrecio->value] ?? 0),
            'paint_development_request' => (int) ($counts[AlertType::PaintDevelopmentRequest->value] ?? 0),
            'sobreconsumo' => (int) ($counts[AlertType::Sobreconsumo->value] ?? 0),
            'fallo_recalculo' => (int) ($counts[AlertType::FalloRecalculo->value] ?? 0),
            'sicoq' => (int) ($counts[AlertType::Sicoq->value] ?? 0),
        ];
    }

    /**
     * @return list<array{
     *     id: int,
     *     type: string,
     *     type_label: string,
     *     severity: string,
     *     severity_label: string,
     *     message: string,
     *     created_at: string|null,
     *     raw_material_code: string|null
     * }>
     */
    public function recentUnresolved(?User $user, int $limit = 5): array
    {
        return Alert::query()
            ->visibleTo($user)
            ->with(['rawMaterial:id,code'])
            ->where('is_resolved', false)
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (Alert $alert): array => [
                'id' => $alert->id,
                'type' => $alert->type->value,
                'type_label' => $alert->type->label(),
                'severity' => $alert->severity->value,
                'severity_label' => $alert->severity->label(),
                'message' => $alert->message,
                'created_at' => $alert->created_at?->toIso8601String(),
                'raw_material_code' => $alert->rawMaterial?->code,
            ])
            ->values()
            ->all();
    }

    public function evaluateLowStock(int $rawMaterialId): void
    {
        $rawMaterial = RawMaterial::query()
            ->select(['id', 'code', 'minimum_stock', 'tracks_inventory', 'is_active'])
            ->withSum('inventoryBatches as available_stock', 'remaining_quantity')
            ->find($rawMaterialId);

        if ($rawMaterial === null || ! $rawMaterial->is_active || ! $rawMaterial->tracks_inventory) {
            $this->autoResolveActive(AlertType::StockBajo, $rawMaterialId, null);

            return;
        }

        $minimumStock = (string) $rawMaterial->minimum_stock;
        $availableStock = (string) ($rawMaterial->available_stock ?? '0');

        if (
            ! $this->calculator->isPositive($minimumStock)
            || $this->calculator->cmp($availableStock, $minimumStock) > 0
        ) {
            $this->autoResolveActive(AlertType::StockBajo, $rawMaterialId, null);

            return;
        }

        $severity = $this->calculator->cmp($availableStock, '0') <= 0
            ? AlertSeverity::Alta
            : AlertSeverity::Media;

        $message = sprintf(
            '%s: stock bajo (%s / mínimo %s)',
            $rawMaterial->code,
            $this->formatQuantity($availableStock),
            $this->formatQuantity($minimumStock),
        );

        $this->createOrRefresh(
            type: AlertType::StockBajo,
            rawMaterialId: $rawMaterialId,
            batchId: null,
            severity: $severity,
            message: $message,
        );
    }

    public function evaluateBatchExpiry(int $batchId): void
    {
        $batch = InventoryBatch::query()
            ->select(['id', 'raw_material_id', 'lot_number', 'remaining_quantity', 'expiry_date'])
            ->with(['rawMaterial:id,code,alert_days_before_expiry,is_active'])
            ->find($batchId);

        if ($batch === null) {
            return;
        }

        $rawMaterial = $batch->rawMaterial;

        if (
            $rawMaterial === null
            || ! $rawMaterial->is_active
            || $batch->expiry_date === null
            || ! $this->calculator->isPositive((string) $batch->remaining_quantity)
        ) {
            $this->autoResolveActive(AlertType::VencimientoProximo, (int) $batch->raw_material_id, (int) $batch->id);

            return;
        }

        // Día de la planta, a medianoche como `expiry_date`: se comparan días de calendario, no instantes. Con
        // `Carbon::today()` en UTC, de 7 p. m. a medianoche un lote que vence hoy salía vencido.
        $today = Carbon::parse($this->timezone->todayInPlant());
        $expiryDate = $batch->expiry_date->startOfDay();
        $alertDays = max(0, (int) $rawMaterial->alert_days_before_expiry);
        $thresholdDate = $today->copy()->addDays($alertDays);

        if ($expiryDate->greaterThan($thresholdDate)) {
            $this->autoResolveActive(AlertType::VencimientoProximo, (int) $batch->raw_material_id, (int) $batch->id);

            return;
        }

        $lotLabel = $batch->lot_number !== null && $batch->lot_number !== ''
            ? $batch->lot_number
            : '#'.$batch->id;

        if ($expiryDate->lessThan($today)) {
            $message = sprintf(
                '%s lote %s vencido desde %s',
                $rawMaterial->code,
                $lotLabel,
                $expiryDate->format('Y-m-d'),
            );
            $severity = AlertSeverity::Alta;
        } else {
            $message = sprintf(
                '%s lote %s vence el %s',
                $rawMaterial->code,
                $lotLabel,
                $expiryDate->format('Y-m-d'),
            );
            $severity = AlertSeverity::Media;
        }

        $this->createOrRefresh(
            type: AlertType::VencimientoProximo,
            rawMaterialId: (int) $batch->raw_material_id,
            batchId: (int) $batch->id,
            severity: $severity,
            message: $message,
        );
    }

    public function scanExpiringBatches(): int
    {
        $processed = 0;

        InventoryBatch::query()
            ->select(['id'])
            ->whereNotNull('expiry_date')
            ->where('remaining_quantity', '>', 0)
            ->orderBy('id')
            ->chunkById(100, function ($batches) use (&$processed): void {
                foreach ($batches as $batch) {
                    $this->evaluateBatchExpiry((int) $batch->id);
                    $processed++;
                }
            });

        return $processed;
    }

    public function evaluatePriceVariation(RawMaterial $rawMaterial, ?string $previousPrice, ?string $newPrice): void
    {
        if ($rawMaterial->price_variation_threshold === null) {
            return;
        }

        if (
            $previousPrice === null
            || $newPrice === null
            || ! $this->calculator->isPositive($previousPrice)
        ) {
            return;
        }

        if ($this->calculator->cmp($previousPrice, $newPrice) === 0) {
            return;
        }

        $threshold = (string) $rawMaterial->price_variation_threshold;
        $variationPercentage = $this->calculateVariationPercentage($previousPrice, $newPrice);

        if ($this->calculator->cmp($variationPercentage, $threshold) <= 0) {
            return;
        }

        $signedVariation = $this->calculateSignedVariationPercentage($previousPrice, $newPrice);
        $sign = $this->calculator->cmp($signedVariation, '0') >= 0 ? '+' : '';

        $message = sprintf(
            '%s: %s%s%% ($%s → $%s)',
            $rawMaterial->code,
            $sign,
            $this->formatQuantity($variationPercentage),
            $this->formatPrice($previousPrice),
            $this->formatPrice($newPrice),
        );

        $severity = $this->calculator->cmp($variationPercentage, $this->calculator->mul($threshold, '2', 4)) >= 0
            ? AlertSeverity::Alta
            : AlertSeverity::Media;

        $this->createOrRefresh(
            type: AlertType::VariacionPrecio,
            rawMaterialId: (int) $rawMaterial->id,
            batchId: null,
            severity: $severity,
            message: $message,
        );
    }

    /**
     * La alerta de una OP (hoy, el sobreconsumo): una sola sin resolver por OP y tipo. Si ya hay una, se actualiza; si no,
     * se crea y sale en el aviso en pantalla. El mensaje lo arma el módulo de la OP: este servicio no depende de costos.
     */
    public function raiseForProductionOrder(AlertType $type, int $productionOrderId, AlertSeverity $severity, string $message): void
    {
        $alert = Alert::query()
            ->where('type', $type)
            ->where('production_order_id', $productionOrderId)
            ->where('is_resolved', false)
            ->first();

        if ($alert !== null) {
            $alert->update(['severity' => $severity, 'message' => $message]);

            return;
        }

        $this->announce(Alert::create([
            'type' => $type,
            'production_order_id' => $productionOrderId,
            'severity' => $severity,
            'message' => $message,
            'is_resolved' => false,
        ]));
    }

    /**
     * Un recálculo de costo que agotó sus intentos (`ReportsRecalculationFailure`): una sola alerta sin resolver por
     * recálculo y elemento (`source_key`), aunque falle varias veces. Si el elemento es una materia prima, la alerta
     * enlaza a ella.
     */
    public function raiseRecalculationFailure(string $sourceKey, ?int $rawMaterialId, string $message): void
    {
        $alert = $this->activeRecalculationFailures()->where('source_key', $sourceKey)->first();

        if ($alert !== null) {
            $alert->update(['message' => $message]);

            return;
        }

        // Solo se borra una materia prima sin uso, pero pudo pasar entre el fallo y este aviso: con su id, la llave
        // foránea rechazaría la alerta y el fallo volvería a quedar en silencio.
        if ($rawMaterialId !== null && ! RawMaterial::query()->whereKey($rawMaterialId)->exists()) {
            $rawMaterialId = null;
        }

        $this->announce(Alert::create([
            'type' => AlertType::FalloRecalculo,
            'raw_material_id' => $rawMaterialId,
            'source_key' => $sourceKey,
            'severity' => AlertSeverity::Media,
            'message' => $message,
            'is_resolved' => false,
        ]));
    }

    /** El mismo recálculo del mismo elemento terminó bien: su alerta de fallo, si la hay, queda resuelta. */
    public function resolveRecalculationFailure(string $sourceKey): void
    {
        $this->activeRecalculationFailures()
            ->where('source_key', $sourceKey)
            ->update(['is_resolved' => true, 'resolved_at' => now()]);
    }

    /**
     * Resuelve las alertas de fallo de estos recálculos, de cualquier elemento: para cuando se recalcula todo lo que
     * cubren (`costs:recalculate-product`).
     */
    public function resolveRecalculationFailures(RecalculationKind ...$kinds): int
    {
        return $this->activeRecalculationFailures()
            ->where(function (Builder $query) use ($kinds): void {
                foreach ($kinds as $kind) {
                    $query->orWhere('source_key', 'like', $kind->keyPrefix().'%');
                }
            })
            ->update(['is_resolved' => true, 'resolved_at' => now()]);
    }

    public function resolve(Alert $alert, int $userId): void
    {
        if ($alert->is_resolved) {
            return;
        }

        $alert->update([
            'is_resolved' => true,
            'resolved_by' => $userId,
            'resolved_at' => now(),
            'updated_by' => $userId,
        ]);
    }

    /**
     * Qué solicitud generó una alerta de desarrollo de pintura (`alerts.source_key`): sin esto, la alerta no se podía
     * cerrar cuando la solicitud se atendía y quedaba abierta para siempre (#126).
     */
    public static function paintDevelopmentSourceKey(int $requestId): string
    {
        return "paint_development_request:{$requestId}";
    }

    /**
     * El tipo va fijo y la solicitud es obligatoria: una alerta sin su solicitud no se podría cerrar nunca.
     */
    public function createPaintDevelopmentAlert(
        int $requestId,
        AlertSeverity $severity,
        string $message,
    ): void {
        $this->announce(Alert::create([
            'type' => AlertType::PaintDevelopmentRequest,
            'severity' => $severity,
            'message' => $message,
            'source_key' => self::paintDevelopmentSourceKey($requestId),
            'is_resolved' => false,
        ]));
    }

    /**
     * Cierra las alertas abiertas de una solicitud de desarrollo: ya alguien la atendió (pasó a revisión o se decidió).
     */
    public function resolvePaintDevelopmentAlerts(int $requestId, ?int $userId): int
    {
        return Alert::query()
            ->where('type', AlertType::PaintDevelopmentRequest)
            ->where('source_key', self::paintDevelopmentSourceKey($requestId))
            ->where('is_resolved', false)
            ->get()
            ->each(fn (Alert $alert) => $alert->update([
                'is_resolved' => true,
                'resolved_by' => $userId,
                'resolved_at' => now(),
                'updated_by' => $userId,
            ]))
            ->count();
    }

    /**
     * Aviso «Registrar en SICOQ» por cada documento que mueve una sustancia controlada: lleva la cantidad y el saldo que
     * queda, y se marca como resuelto cuando quien reporta lo registró. Un documento es una OP o un termoencogido (que
     * sacan la misma materia prima de varios lotes: un solo aviso con el total) o un movimiento manual. Nunca se resuelve
     * solo. Lo llama InventoryMovement al crearse, después del commit.
     */
    public function raiseControlledSubstanceMovement(InventoryMovement $movement): void
    {
        // Corre con cada movimiento: la consulta barata primero; saldo y unidad solo si es una sustancia controlada.
        $rawMaterial = RawMaterial::query()
            ->select(['id', 'code', 'unit_of_measure_id', 'tracks_inventory'])
            ->where('is_controlled_substance', true)
            ->find($movement->raw_material_id);

        if ($rawMaterial === null) {
            return;
        }

        $rawMaterial->load('unitOfMeasure:id,symbol')
            ->loadSum('inventoryBatches as available_stock', 'remaining_quantity');

        [$sourceKey, $document, $quantity] = $this->controlledMovementDocument($movement);
        $unit = $rawMaterial->unitOfMeasure?->symbol ?? '';

        $message = sprintf(
            '%s: %s de %s %s · %s',
            $rawMaterial->code,
            mb_strtolower($movement->type->label()),
            $this->formatQuantity($quantity),
            $unit,
            $document,
        );

        if ($rawMaterial->tracks_inventory) {
            $message .= sprintf(' · quedan %s %s', $this->formatQuantity((string) ($rawMaterial->available_stock ?? '0')), $unit);
        }

        $alert = Alert::query()
            ->where('type', AlertType::Sicoq)
            ->where('source_key', $sourceKey)
            ->where('is_resolved', false)
            ->first();

        if ($alert !== null) {
            $alert->update(['message' => $message]);

            return;
        }

        $this->announce(Alert::create([
            'type' => AlertType::Sicoq,
            'raw_material_id' => $rawMaterial->id,
            'batch_id' => $movement->production_order_id === null && $movement->shrink_wrap_id === null ? $movement->batch_id : null,
            'production_order_id' => $movement->production_order_id,
            'source_key' => $sourceKey,
            'severity' => AlertSeverity::Media,
            'message' => $message,
            'is_resolved' => false,
        ]));
    }

    /**
     * @return array{0: string, 1: string, 2: string} Clave del aviso, documento y cantidad total que movió.
     */
    private function controlledMovementDocument(InventoryMovement $movement): array
    {
        $sameDocument = fn (string $column, int $id): string => (string) InventoryMovement::query()
            ->where($column, $id)
            ->where('raw_material_id', $movement->raw_material_id)
            ->where('type', $movement->type)
            ->sum('quantity');

        if ($movement->production_order_id !== null) {
            $orderNumber = $movement->productionOrder()->value('order_number');

            return [
                sprintf('sicoq:production_order:%d:raw_material:%d', $movement->production_order_id, $movement->raw_material_id),
                (string) $orderNumber,
                $sameDocument('production_order_id', $movement->production_order_id),
            ];
        }

        if ($movement->shrink_wrap_id !== null) {
            return [
                sprintf('sicoq:shrink_wrap:%d:raw_material:%d', $movement->shrink_wrap_id, $movement->raw_material_id),
                sprintf('termoencogido N.º %d', $movement->shrink_wrap_id),
                $sameDocument('shrink_wrap_id', $movement->shrink_wrap_id),
            ];
        }

        $lotNumber = $movement->batch_id !== null ? $movement->batch()->value('lot_number') : null;

        return [
            sprintf('sicoq:inventory_movement:%d', $movement->id),
            $lotNumber !== null ? sprintf('movimiento manual, lote %s', $lotNumber) : 'movimiento manual',
            (string) $movement->quantity,
        ];
    }

    private function createOrRefresh(
        AlertType $type,
        int $rawMaterialId,
        ?int $batchId,
        AlertSeverity $severity,
        string $message,
    ): void {
        $alert = Alert::query()
            ->where('type', $type)
            ->where('raw_material_id', $rawMaterialId)
            ->when(
                $batchId === null,
                fn ($query) => $query->whereNull('batch_id'),
                fn ($query) => $query->where('batch_id', $batchId),
            )
            ->where('is_resolved', false)
            ->first();

        if ($alert !== null) {
            $alert->update([
                'severity' => $severity,
                'message' => $message,
            ]);

            return;
        }

        $this->announce(Alert::create([
            'type' => $type,
            'raw_material_id' => $rawMaterialId,
            'batch_id' => $batchId,
            'severity' => $severity,
            'message' => $message,
            'is_resolved' => false,
        ]));
    }

    /** Una alerta nueva sale en el aviso en pantalla de esta petición (`new_alerts`). */
    private function announce(Alert $alert): void
    {
        $payload = [
            'id' => $alert->id,
            'message' => $alert->message,
            'severity' => $alert->severity->value,
            'type' => $alert->type->value,
            'type_label' => $alert->type->label(),
        ];

        // Solo si hay a quién mostrarlo: en el worker de la cola no hay petición ni sesión, y lo guardado se acumularía en
        // memoria sin que nadie lo lea. La alerta igual queda en la campana.
        if (request()->hasSession()) {
            request()->session()->push('new_alerts', $payload);
        }
    }

    /**
     * @return Builder<Alert>
     */
    private function activeRecalculationFailures(): Builder
    {
        return Alert::query()
            ->where('type', AlertType::FalloRecalculo)
            ->where('is_resolved', false);
    }

    private function autoResolveActive(AlertType $type, int $rawMaterialId, ?int $batchId): void
    {
        Alert::query()
            ->where('type', $type)
            ->where('raw_material_id', $rawMaterialId)
            ->when(
                $batchId === null,
                fn ($query) => $query->whereNull('batch_id'),
                fn ($query) => $query->where('batch_id', $batchId),
            )
            ->where('is_resolved', false)
            ->update([
                'is_resolved' => true,
                'resolved_at' => now(),
            ]);
    }

    private function calculateVariationPercentage(string $previousPrice, string $newPrice): string
    {
        $diff = $this->calculator->sub($newPrice, $previousPrice, 10);
        $ratio = $this->calculator->div($diff, $previousPrice, 10);

        return $this->calculator->abs($this->calculator->mul($ratio, '100', 4), 4);
    }

    private function calculateSignedVariationPercentage(string $previousPrice, string $newPrice): string
    {
        $diff = $this->calculator->sub($newPrice, $previousPrice, 10);
        $ratio = $this->calculator->div($diff, $previousPrice, 10);

        return $this->calculator->mul($ratio, '100', 4);
    }

    /** Quita los ceros decimales de sobra: «200.5000» → «200.5». Un entero («200», como suma SQLite) queda igual. */
    private function formatQuantity(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    private function formatPrice(string $value): string
    {
        return number_format((float) $value, 2, '.', ',');
    }
}
