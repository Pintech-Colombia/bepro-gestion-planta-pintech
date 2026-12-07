<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProductionOrderStatus;
use App\Models\Concerns\HasAuditDescription;
use App\Services\TimezoneService;
use Carbon\CarbonInterface;
use Database\Factories\ProductionOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * @property int $id
 * @property string $order_number
 * @property int $product_id
 * @property int $formula_id
 * @property int $warehouse_id
 * @property string $quantity
 * @property string|null $actual_quantity
 * @property string|null $yield_real_quantity
 * @property string|null $yield_theoretical_quantity
 * @property string|null $yield_variance_quantity
 * @property string|null $yield_percentage
 * @property ProductionOrderStatus $status
 * @property Carbon $planned_date
 * @property Carbon|null $completion_date
 * @property string|null $notes
 * @property string|null $color
 * @property Carbon|null $agitation_start_time
 * @property Carbon|null $agitation_end_time
 * @property string|null $viscosity_ku
 * @property string|null $grinding_hg
 * @property string|null $quality_solids
 * @property string|null $responsible_name
 * @property Carbon|null $packaging_start_time
 * @property Carbon|null $packaging_end_time
 * @property string $spillage_quantity
 * @property string|null $remnant_quantity
 * @property string|null $remnant_quantity_kg
 * @property string|null $remnant_notes
 * @property string|null $kg_per_product_unit
 * @property string|null $cif_percentage CIF del producto el día en que se completó
 * @property bool $cif_percentage_estimated
 * @property string|null $consumption_tolerance_percentage Tolerancia de consumo con que se evaluó al completar
 * @property int $lot_number
 * @property int $created_by
 * @property int|null $submitted_by
 * @property CarbonInterface|null $submitted_at
 * @property int|null $reviewed_by
 * @property CarbonInterface|null $reviewed_at
 * @property string|null $rejection_reason
 * @property int|null $quality_responsible_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Product $product
 * @property-read Formula $formula
 * @property-read Warehouse $warehouse
 * @property-read User $createdBy
 * @property-read Collection|ProductionOrderDetail[] $details
 * @property-read Collection|InventoryMovement[] $inventoryMovements
 * @property-read Collection|FinishedInventoryMovement[] $finishedInventoryMovements
 * @property-read Collection|ProductionOrderPackagingPlan[] $packagingPlans
 * @property-read Collection|ProductionOrderLineAdjustment[] $lineAdjustments
 * @property-read Collection|ProductionOrderConsumptionReason[] $consumptionReasons
 * @property-read Collection|FinishedProductBatch[] $finishedProductBatches
 * @property-read QrCode|null $qrCode
 * @property-read ProductionRemnant|null $remnant
 * @property-read ProductionCost|null $productionCost
 * @property-read Collection|RemnantConsumption[] $remnantConsumptions
 * @property-read Collection|ProductionOrderProductLine[] $productLines
 * @property-read Collection|ProductionOrderBatchConsumption[] $batchConsumptions
 */
#[Fillable([
    'order_number',
    'lot_number',
    'product_id',
    'formula_id',
    'warehouse_id',
    'quantity',
    'actual_quantity',
    'yield_real_quantity',
    'yield_theoretical_quantity',
    'yield_variance_quantity',
    'yield_percentage',
    'status',
    'planned_date',
    'completion_date',
    'notes',
    'color',
    'agitation_start_time',
    'agitation_end_time',
    'viscosity_ku',
    'grinding_hg',
    'quality_solids',
    'responsible_name',
    'packaging_start_time',
    'packaging_end_time',
    'spillage_quantity',
    'remnant_quantity',
    'remnant_quantity_kg',
    'remnant_notes',
    'kg_per_product_unit',
    'cif_percentage',
    'cif_percentage_estimated',
    'consumption_tolerance_percentage',
    'created_by',
    'submitted_by',
    'submitted_at',
    'reviewed_by',
    'reviewed_at',
    'rejection_reason',
    'quality_responsible_user_id',
])]
class ProductionOrder extends Model
{
    /** @use HasFactory<ProductionOrderFactory> */
    use HasAuditDescription, HasFactory, LogsActivity;

    protected string $auditLabel = 'Orden de producción';

    protected string $auditIdentifierAttribute = 'order_number';

    protected bool $auditFeminine = true;

    /** Galones que puede producir una sola OP (auditoría 3.6, D-OP3 · P5-1): muy por encima de un tanque de planta. */
    public const MAX_QUANTITY = '10000';

    protected static function booted(): void
    {
        static::saving(static function (ProductionOrder $order): void {
            $warehouse = $order->loadMissing('warehouse')->warehouse;

            if ($warehouse && ! $warehouse->isFactory()) {
                throw new \InvalidArgumentException('Solo se pueden asociar órdenes de producción a bodegas tipo Fábrica.');
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('ordenes_produccion')
            ->setDescriptionForEvent(fn (string $eventName) => $this->getAuditDescription($eventName))
            // Lo que se registra en pantalla, incluidos los datos de planta y calidad. Fuera lo que calcula el sistema
            // (rendimientos derivados, galones del sobrante, CIF, tolerancia) y quién la creó, envió o revisó (ya está en la fila).
            ->logOnly([
                'order_number',
                'lot_number',
                // Cambian al editar la orden pendiente.
                'formula_id',
                'warehouse_id',
                'color',
                'quantity',
                'planned_date',
                'notes',
                'actual_quantity',
                'yield_percentage',
                'status',
                'completion_date',
                'rejection_reason',
                'agitation_start_time',
                'agitation_end_time',
                'viscosity_ku',
                'grinding_hg',
                'quality_solids',
                'quality_responsible_user_id',
                'responsible_name',
                'packaging_start_time',
                'packaging_end_time',
                'spillage_quantity',
                'remnant_quantity_kg',
                'remnant_notes',
                'kg_per_product_unit',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected function casts(): array
    {
        return [
            'status' => ProductionOrderStatus::class,
            'lot_number' => 'integer',
            'quantity' => 'decimal:4',
            'actual_quantity' => 'decimal:4',
            'yield_real_quantity' => 'decimal:4',
            'yield_theoretical_quantity' => 'decimal:4',
            'yield_variance_quantity' => 'decimal:4',
            'yield_percentage' => 'decimal:2',
            'planned_date' => 'date:Y-m-d',
            'completion_date' => 'date:Y-m-d',
            'agitation_start_time' => 'datetime',
            'agitation_end_time' => 'datetime',
            'viscosity_ku' => 'decimal:1',
            'grinding_hg' => 'decimal:1',
            'quality_solids' => 'decimal:1',
            'packaging_start_time' => 'datetime',
            'packaging_end_time' => 'datetime',
            'spillage_quantity' => 'decimal:4',
            'remnant_quantity' => 'decimal:4',
            'remnant_quantity_kg' => 'decimal:4',
            'kg_per_product_unit' => 'decimal:4',
            'cif_percentage' => 'decimal:2',
            'cif_percentage_estimated' => 'boolean',
            'consumption_tolerance_percentage' => 'decimal:2',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * OP a las que se puede registrar un termoencogido (3.8): completadas, y hace a lo sumo
     * ShrinkWrap::ORDER_WINDOW_MONTHS meses (fecha de planta). Lo usan el selector y la validación del registro.
     */
    public function scopeShrinkWrappable(Builder $query): void
    {
        $since = app(TimezoneService::class)
            ->nowInPlant()
            ->subMonthsNoOverflow(ShrinkWrap::ORDER_WINDOW_MONTHS)
            ->toDateString();

        $query->where($this->qualifyColumn('status'), ProductionOrderStatus::Completed->value)
            ->where($this->qualifyColumn('completion_date'), '>=', $since);
    }

    /**
     * El nombre del producto con el color que pidió el cliente: «Esmalte rojo RAL 3020», o solo el nombre si la orden no
     * tiene color (3.4). Es el único sitio que los une: listados, documentos, certificado, QR y estampita lo usan.
     * Donde el producto llega por otra relación que la orden (QR, saldos), se llama con ese nombre para no consultar el
     * producto de la orden fila por fila.
     */
    public static function nameWithColor(string $productName, ?string $color): string
    {
        return filled($color) ? "{$productName} {$color}" : $productName;
    }

    /**
     * {@see self::nameWithColor()} con el producto de esta orden.
     */
    public function productDisplayName(): string
    {
        return self::nameWithColor($this->product->name, $this->color);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function formula(): BelongsTo
    {
        return $this->belongsTo(Formula::class, 'formula_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function qualityResponsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'quality_responsible_user_id');
    }

    public function details(): HasMany
    {
        return $this->hasMany(ProductionOrderDetail::class, 'production_order_id')
            ->orderBy('step_order')
            ->orderBy('id');
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'production_order_id');
    }

    public function finishedInventoryMovements(): HasMany
    {
        return $this->hasMany(FinishedInventoryMovement::class, 'production_order_id');
    }

    public function packagingPlans(): HasMany
    {
        return $this->hasMany(ProductionOrderPackagingPlan::class, 'production_order_id');
    }

    public function lineAdjustments(): HasMany
    {
        return $this->hasMany(ProductionOrderLineAdjustment::class, 'production_order_id');
    }

    /** Motivos de las materias primas que se pasaron de lo planeado (uno por materia prima). */
    public function consumptionReasons(): HasMany
    {
        return $this->hasMany(ProductionOrderConsumptionReason::class, 'production_order_id');
    }

    public function finishedProductBatches(): HasMany
    {
        return $this->hasMany(FinishedProductBatch::class, 'production_order_id');
    }

    public function qrCode(): HasOne
    {
        return $this->hasOne(QrCode::class, 'production_order_id');
    }

    /**
     * Saldo de PT generado por esta orden al cierre.
     */
    public function remnant(): HasOne
    {
        return $this->hasOne(ProductionRemnant::class, 'source_order_id');
    }

    /**
     * El costo granel guardado al completar la orden (uno por orden, índice único).
     */
    public function productionCost(): HasOne
    {
        return $this->hasOne(ProductionCost::class, 'production_order_id');
    }

    /**
     * Consumos de saldo realizados EN esta orden (como destino).
     */
    public function remnantConsumptions(): HasMany
    {
        return $this->hasMany(RemnantConsumption::class, 'target_order_id');
    }

    /**
     * «Productos a usar»: el producto terminado que la orden lleva como ingrediente, de la fórmula o agregado.
     */
    public function productLines(): HasMany
    {
        return $this->hasMany(ProductionOrderProductLine::class, 'production_order_id')
            ->orderByRaw('step_order IS NULL')
            ->orderBy('step_order')
            ->orderBy('id');
    }

    /**
     * Lotes de PT que usa esta orden (fuentes de sus líneas de producto).
     */
    public function batchConsumptions(): HasMany
    {
        return $this->hasMany(ProductionOrderBatchConsumption::class, 'production_order_id');
    }

    public function getManufacturingDate(): ?CarbonInterface
    {
        return $this->created_at;
    }

    public function getVerificationDate(): ?CarbonInterface
    {
        return $this->created_at?->copy()->addYear()->subDay();
    }
}
