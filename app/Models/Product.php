<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\NumberType;
use App\Enums\TextFormat;
use App\Models\Concerns\HasAuditDescription;
use Database\Factories\ProductFactory;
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
 * @property string $name
 * @property string|null $description
 * @property int $category_id
 * @property int $unit_of_measure_id
 * @property string|null $current_cost
 * @property string|null $cif_percentage
 * @property string|null $sales_margin
 * @property string|null $current_price
 * @property string $price_threshold
 * @property string|null $reference_kg_per_product_unit
 * @property string|null $quality_viscosity_lower
 * @property string|null $quality_viscosity_upper
 * @property string|null $quality_fineness_lower
 * @property string|null $quality_fineness_upper
 * @property string|null $quality_solids_lower
 * @property string|null $quality_solids_upper
 * @property bool $is_active
 * @property bool $is_for_sale
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ProductCategory $category
 * @property-read UnitOfMeasure $unitOfMeasure
 * @property-read Collection|FinishedInventory[] $finishedInventories
 * @property-read Collection|FinishedInventoryMovement[] $finishedInventoryMovements
 * @property-read Collection|FinishedProductBatch[] $finishedProductBatches
 * @property-read Collection|Formula[] $formulas
 * @property-read Collection|ProductionOrder[] $productionOrders
 * @property-read Collection|ProductionCost[] $productionCosts
 * @property-read Collection|QrCode[] $qrCodes
 * @property-read Collection|ProductDocument[] $productDocuments
 * @property-read Collection|ProductVariant[] $variants
 */
#[Fillable([
    'name',
    'description',
    'category_id',
    'unit_of_measure_id',
    'current_cost',
    'cif_percentage',
    'sales_margin',
    'current_price',
    'price_threshold',
    'reference_kg_per_product_unit',
    'quality_viscosity_lower',
    'quality_viscosity_upper',
    'quality_fineness_lower',
    'quality_fineness_upper',
    'quality_solids_lower',
    'quality_solids_upper',
    'is_active',
    'is_for_sale',
])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasAuditDescription, HasFactory, LogsActivity;

    public const UNIT_LOCKED_MESSAGE = 'No se puede cambiar la unidad: el producto ya tiene fórmulas, órdenes de producción o presentaciones con historial, y todo eso está en la unidad actual.';

    protected string $auditLabel = 'Producto';

    protected string $auditIdentifierAttribute = 'name';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('productos')
            ->setDescriptionForEvent(fn (string $eventName) => $this->getAuditDescription($eventName))
            // El peso de referencia mueve el costo cuando el producto va dentro de la fórmula de otro; el margen mueve la lista de precios.
            // Lo que se edita en pantalla. Fuera `current_cost` y `current_price`: los recalcula el sistema y solo harían ruido.
            ->logOnly([
                'name',
                'description',
                'category_id',
                'unit_of_measure_id',
                'cif_percentage',
                'price_threshold',
                'reference_kg_per_product_unit',
                'sales_margin',
                'quality_viscosity_lower',
                'quality_viscosity_upper',
                'quality_fineness_lower',
                'quality_fineness_upper',
                'quality_solids_lower',
                'quality_solids_upper',
                'is_active',
                'is_for_sale',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected function casts(): array
    {
        return [
            'name' => TextFormat::ProductName->cast(),
            'current_cost' => 'decimal:4',
            'cif_percentage' => 'decimal:2',
            'sales_margin' => 'decimal:2',
            'current_price' => 'decimal:4',
            'price_threshold' => 'decimal:2',
            'reference_kg_per_product_unit' => NumberType::Density->cast(),
            'quality_viscosity_lower' => 'decimal:1',
            'quality_viscosity_upper' => 'decimal:1',
            'quality_fineness_lower' => 'decimal:1',
            'quality_fineness_upper' => 'decimal:1',
            'quality_solids_lower' => 'decimal:1',
            'quality_solids_upper' => 'decimal:1',
            'is_active' => 'boolean',
            'is_for_sale' => 'boolean',
        ];
    }

    /**
     * Scope a query to only include active products.
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Lo que se le ofrece a un cliente (lista de precios, cotizaciones y pedidos): activo y marcado «Se vende». Uno que no
     * se vende sigue en fórmulas, órdenes de producción, inventario y costos.
     */
    public function scopeSellable(Builder $query): void
    {
        $query->where('is_active', true)->where('is_for_sale', true);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function unitOfMeasure(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_of_measure_id');
    }

    public function finishedInventories(): HasMany
    {
        return $this->hasMany(FinishedInventory::class, 'product_id');
    }

    public function finishedInventoryMovements(): HasMany
    {
        return $this->hasMany(FinishedInventoryMovement::class, 'product_id');
    }

    public function finishedProductBatches(): HasMany
    {
        return $this->hasMany(FinishedProductBatch::class, 'product_id');
    }

    public function formulas(): HasMany
    {
        return $this->hasMany(Formula::class, 'product_id');
    }

    /**
     * La fórmula con la que se costea el producto (D-FOR1). Puede tener otras activas para producir.
     */
    public function priceReferenceFormula(): HasOne
    {
        return $this->hasOne(Formula::class, 'product_id')
            ->where('is_price_reference', true);
    }

    public function productionOrders(): HasMany
    {
        return $this->hasMany(ProductionOrder::class, 'product_id');
    }

    public function productionCosts(): HasMany
    {
        return $this->hasMany(ProductionCost::class, 'product_id');
    }

    public function qrCodes(): HasMany
    {
        return $this->hasMany(QrCode::class, 'product_id');
    }

    public function productDocuments(): HasMany
    {
        return $this->hasMany(ProductDocument::class, 'product_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id')->chaperone();
    }

    /**
     * Los kilos de una unidad del producto cuando su unidad es de peso (1 en kg): la OP y el costo como insumo los toman
     * de aquí y nadie los digita. `null` en las demás unidades (galón, litro, unidad), donde el peso por unidad se digita
     * en la OP y, como referencia, en el producto. Las cantidades sin sufijo de la OP y del saldo, `kg_per_product_unit` y
     * `unit_cost` van en la unidad del producto.
     */
    public function fixedKgPerUnit(): ?string
    {
        return $this->unitOfMeasure?->kgPerUnit();
    }

    /** El nombre de su unidad para los mensajes («galón», «kilogramo», «litro»). */
    public function unitName(): string
    {
        $name = $this->unitOfMeasure?->name;

        return $name !== null && $name !== '' ? mb_strtolower($name) : __('unidad');
    }

    /**
     * Si la unidad ya no se puede cambiar: sus fórmulas son por una unidad, sus OP y saldos están en ella y el contenido de
     * sus presentaciones también. Cambiarla reinterpretaría todo eso.
     */
    public function unitLocked(): bool
    {
        return $this->formulas()->exists()
            || $this->productionOrders()->exists()
            || $this->variants()->withExists(ProductVariant::HISTORY_RELATIONS)->get()->contains(
                fn (ProductVariant $variant): bool => $variant->hasHistory()
            );
    }
}
