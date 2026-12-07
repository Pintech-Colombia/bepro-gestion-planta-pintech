<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\NumberType;
use App\Enums\TextFormat;
use App\Models\Concerns\HasAuditDescription;
use App\Models\Concerns\SelectableWhenActive;
use App\Services\DecimalCalculator;
use Database\Factories\UnitOfMeasureFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $symbol
 * @property string|null $description
 * @property string|null $to_kg_conversion
 * @property string|null $to_liter_conversion
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read int|null $raw_materials_count
 * @property-read int|null $products_count
 * @property-read int|null $product_variants_count
 * @property-read int|null $formula_details_count
 * @property-read Collection|RawMaterial[] $rawMaterials
 * @property-read Collection|Product[] $products
 * @property-read Collection|FormulaDetail[] $formulaDetails
 * @property-read Collection|ProductVariant[] $productVariants
 */
#[Fillable([
    'code',
    'name',
    'symbol',
    'description',
    'to_kg_conversion',
    'to_liter_conversion',
    'is_active',
])]
class UnitOfMeasure extends Model
{
    /** @use HasFactory<UnitOfMeasureFactory> */
    use HasAuditDescription, HasFactory, LogsActivity, SelectableWhenActive;

    /**
     * Registros que pueden apuntar a una unidad (todas las claves foráneas son RESTRICT).
     */
    public const USAGE_RELATIONS = ['rawMaterials', 'products', 'productVariants', 'formulaDetails'];

    protected string $auditLabel = 'Unidad de medida';

    protected string $auditIdentifierAttribute = 'code';

    protected bool $auditFeminine = true;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('unidades_medida')
            ->setDescriptionForEvent(fn (string $eventName) => $this->getAuditDescription($eventName))
            // Los factores entran en la conversión de las fórmulas: su valor anterior y el nuevo quedan auditados.
            ->logOnly(['code', 'name', 'symbol', 'description', 'to_kg_conversion', 'to_liter_conversion', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected function casts(): array
    {
        return [
            'code' => TextFormat::UnitCode->cast(),
            'name' => TextFormat::Name->cast(),
            'to_kg_conversion' => 'decimal:6',
            'to_liter_conversion' => 'decimal:6',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Cuenta, por relación, cuántos registros usan la unidad (`raw_materials_count`, `products_count`...).
     */
    public function scopeWithUsageCounts(Builder $query): void
    {
        $query->withCount(self::USAGE_RELATIONS);
    }

    /**
     * Si la unidad entra en alguna conversión: la de una línea de fórmula, la de una materia prima o la de un producto
     * (en una de peso, su equivalencia son los kilos por unidad del producto). Cambiar su factor altera lo que pedirán
     * y pesarán las OP que se creen o se completen después (las ya creadas guardan el suyo). La de una presentación es
     * siempre la de su producto, así que no cuenta aparte.
     */
    public function affectsConversions(): bool
    {
        return $this->formulaDetails()->exists() || $this->rawMaterials()->exists() || $this->products()->exists();
    }

    /** Si es una unidad de peso (kg, g): tiene equivalencia a kilos. */
    public function isMass(): bool
    {
        return $this->to_kg_conversion !== null;
    }

    /**
     * La unidad como la ve la pantalla de un producto en ella: su nombre y símbolo para los textos («peso por galón
     * (kg/gal)») y sus kilos por unidad fijos si es de peso (`kgPerUnit`; nulo si el peso por unidad se digita).
     *
     * @return array{id: int, name: string, symbol: string, kg_per_unit: string|null}
     */
    public function asProductUnit(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'symbol' => $this->symbol,
            'kg_per_unit' => $this->kgPerUnit(),
        ];
    }

    /**
     * Cómo se nombra el peso por unidad de un producto en esta unidad, en los mensajes y en la hoja de la OP: «peso por
     * galón (kg/gal)»; sin unidad, «peso por unidad (kg)». La pantalla lo arma igual (`kgPerUnitLabel`, product-unit.ts).
     */
    public static function kgPerUnitLabel(?self $unit): string
    {
        return self::kgPerUnitName($unit).' ('.self::kgPerUnitMeasure($unit).')';
    }

    /** «peso por galón»; «peso por unidad» sin unidad. */
    public static function kgPerUnitName(?self $unit): string
    {
        return __('peso por :unit', ['unit' => $unit !== null ? mb_strtolower($unit->name) : __('unidad')]);
    }

    /** «kg/gal», lo que va después de un peso por unidad; «kg» sin unidad. */
    public static function kgPerUnitMeasure(?self $unit): string
    {
        return $unit !== null ? "kg/{$unit->symbol}" : 'kg';
    }

    /**
     * Los kilos de una unidad, con la escala del peso por unidad de la OP y del saldo (`NumberType::Density`): es el peso
     * por unidad fijo de un producto en esta unidad. `null` si no es de peso o si su equivalencia no cabe en esa escala
     * (un miligramo daría 0): esa unidad no sirve para un producto.
     */
    public function kgPerUnit(): ?string
    {
        if (! $this->isMass()) {
            return null;
        }

        return self::fitsDensityScale($this->to_kg_conversion)
            ? app(DecimalCalculator::class)->round((string) $this->to_kg_conversion, NumberType::Density->scale())
            : null;
    }

    /** Si una equivalencia a kilos se guarda sin perder nada con la escala del peso por unidad. */
    public static function fitsDensityScale(mixed $toKg): bool
    {
        if (! is_numeric($toKg)) {
            return false;
        }

        $calculator = app(DecimalCalculator::class);
        $rounded = $calculator->round((string) $toKg, NumberType::Density->scale());

        return $calculator->isPositive($rounded) && $calculator->cmp($rounded, (string) $toKg, NumberType::Factor->scale()) === 0;
    }

    public function rawMaterials(): HasMany
    {
        return $this->hasMany(RawMaterial::class, 'unit_of_measure_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'unit_of_measure_id');
    }

    public function formulaDetails(): HasMany
    {
        return $this->hasMany(FormulaDetail::class, 'unit_of_measure_id');
    }

    public function productVariants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'unit_of_measure_id');
    }
}
