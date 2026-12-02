<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TextFormat;
use App\Models\Concerns\HasAuditDescription;
use App\Services\DecimalCalculator;
use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * @property int $id
 * @property int $product_id
 * @property string $code
 * @property int $unit_of_measure_id
 * @property string|null $presentation_value
 * @property string $presentation_label
 * @property string|null $current_cost
 * @property string|null $current_price
 * @property int|null $package_raw_material_id
 * @property int|null $label_raw_material_id
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read string $display_name
 * @property-read Product $product
 * @property-read UnitOfMeasure $unitOfMeasure
 * @property-read Collection|FinishedInventory[] $finishedInventories
 * @property-read Collection|FinishedInventoryMovement[] $finishedInventoryMovements
 * @property-read Collection|FinishedProductBatch[] $finishedProductBatches
 * @property-read Collection|ProductionOrderPackagingPlan[] $packagingPlans
 * @property-read Collection|QuotationItem[] $quotationItems
 * @property-read Collection|SalesOrderItem[] $salesOrderItems
 */
#[Fillable([
    'product_id',
    'code',
    'unit_of_measure_id',
    'presentation_value',
    'presentation_label',
    'current_cost',
    'current_price',
    'package_raw_material_id',
    'label_raw_material_id',
    'is_active',
])]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasAuditDescription, HasFactory, LogsActivity;

    protected string $auditLabel = 'Variante de producto';

    /**
     * Contenido máximo de una presentación, en la unidad del producto (galones), no en la de la presentación: sus
     * unidades × este valor se comparan con los galones de la OP (auditoría 3.6, PRD-02 · P5-2). Cubre de sobra un IBC de
     * 1.000 L (264 gal) y una caneca de 55 gal.
     */
    public const MAX_PRESENTATION_VALUE = '1000';

    /**
     * Relaciones que fijan su contenido: los kilos de sus lotes, las cuentas de sus OP y lo que se cotizó o se pidió salen de
     * él. Costear una línea de fórmula no cuenta: ese costo se recalcula.
     *
     * @var list<string>
     */
    public const HISTORY_RELATIONS = [
        'finishedInventories',
        'finishedInventoryMovements',
        'finishedProductBatches',
        'packagingPlans',
        'quotationItems',
        'salesOrderItems',
    ];

    protected string $auditIdentifierAttribute = 'display_name';

    protected bool $auditFeminine = true;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('variantes_producto')
            ->setDescriptionForEvent(fn (string $eventName) => $this->getAuditDescription($eventName))
            ->logOnly([
                'product_id',
                'code',
                'unit_of_measure_id',
                'presentation_value',
                'presentation_label',
                'current_cost',
                'current_price',
                'package_raw_material_id',
                'label_raw_material_id',
                'is_active',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected function casts(): array
    {
        return [
            'code' => TextFormat::Code->cast(),
            'presentation_label' => TextFormat::Name->cast(),
            'presentation_value' => 'decimal:4',
            'current_cost' => 'decimal:4',
            'current_price' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    /**
     * «BP AJUSTADOR IA-500 · Galón»: la variante donde no se ve su producto (auditoría, mensajes del servidor). En
     * pantalla basta la presentación, porque el producto siempre está al lado.
     */
    protected function displayName(): Attribute
    {
        return Attribute::get(function (): string {
            $this->loadMissing('product');

            return collect([$this->product?->name, $this->presentation_label])
                ->filter(fn (?string $part) => $part !== null && $part !== '')
                ->implode(' · ');
        });
    }

    /**
     * Scope a query to only include active variants.
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Orden en que se ofrecen las presentaciones de un producto: por contenido (galones) y, a igual contenido, por la
     * presentación, que es única dentro del producto.
     */
    public function scopeOrderedByPresentation(Builder $query): void
    {
        $query->orderBy('presentation_value')->orderBy('presentation_label');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function unitOfMeasure(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_of_measure_id');
    }

    public function finishedInventories(): HasMany
    {
        return $this->hasMany(FinishedInventory::class, 'product_variant_id');
    }

    public function finishedInventoryMovements(): HasMany
    {
        return $this->hasMany(FinishedInventoryMovement::class, 'product_variant_id');
    }

    public function finishedProductBatches(): HasMany
    {
        return $this->hasMany(FinishedProductBatch::class, 'product_variant_id');
    }

    public function packagingPlans(): HasMany
    {
        return $this->hasMany(ProductionOrderPackagingPlan::class, 'product_variant_id');
    }

    public function quotationItems(): HasMany
    {
        return $this->hasMany(QuotationItem::class, 'product_variant_id');
    }

    public function salesOrderItems(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class, 'product_variant_id');
    }

    public function packageRawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'package_raw_material_id');
    }

    public function labelRawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'label_raw_material_id');
    }

    /**
     * Si ya se fabricó, se guardó, se planeó o se ofreció. Con `withExists(self::HISTORY_RELATIONS)` no consulta por cada una.
     */
    public function hasHistory(): bool
    {
        return collect(self::HISTORY_RELATIONS)->contains(function (string $relation): bool {
            $flag = Str::snake($relation).'_exists';

            return array_key_exists($flag, $this->attributes) ? (bool) $this->attributes[$flag] : $this->{$relation}()->exists();
        });
    }

    /**
     * Si la pantalla no deja tocar el contenido. Vacío sí: escribir el 1 galón que ya cuenta no lo cambia.
     */
    public function contentLocked(): bool
    {
        return $this->presentation_value !== null && $this->hasHistory();
    }

    /**
     * Si ese contenido cambia el actual y la presentación ya tiene historial.
     */
    public function contentChangeBlocked(string|int|float|null $presentationValue): bool
    {
        return $this->contentDiffers($presentationValue, $this->presentation_value) && $this->hasHistory();
    }

    /**
     * Si el último guardado cambió el contenido.
     */
    public function contentChanged(): bool
    {
        return $this->wasChanged('presentation_value')
            && $this->contentDiffers($this->getPrevious()['presentation_value'] ?? null, $this->presentation_value);
    }

    /**
     * Sin valor cuenta 1 galón (la regla de `VariantPricingService`): vacío y 1 son el mismo contenido.
     */
    private function contentDiffers(string|int|float|null $a, string|int|float|null $b): bool
    {
        return app(DecimalCalculator::class)->cmp($a ?? '1', $b ?? '1') !== 0;
    }

    /**
     * Códigos de su envase y su etiqueta sin precio: con alguno, su costo no se recalcula.
     *
     * @return list<string>
     */
    public function unpricedMaterialCodes(): array
    {
        return collect([$this->packageRawMaterial, $this->labelRawMaterial])
            ->filter(fn (?RawMaterial $material): bool => $material !== null && $material->current_price === null)
            ->map(fn (RawMaterial $material): string => (string) $material->code)
            ->unique()
            ->values()
            ->all();
    }
}
