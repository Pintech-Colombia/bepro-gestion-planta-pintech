<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Permission;
use App\Enums\SalesOrderPriority;
use App\Enums\SalesOrderStatus;
use App\Models\Concerns\HasAuditDescription;
use App\Services\TimezoneService;
use Database\Factories\SalesOrderFactory;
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
 * @property int $client_id
 * @property SalesOrderPriority $priority
 * @property SalesOrderStatus $status
 * @property Carbon|null $required_date
 * @property Carbon|null $estimated_delivery_date
 * @property string|null $notes
 * @property string|null $shipping_address
 * @property string|null $client_business_name
 * @property string|null $client_nit
 * @property string|null $client_contact_name
 * @property string|null $client_phone
 * @property int|null $quotation_id
 * @property int $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $approval_note
 * @property bool $is_partial_approval
 * @property int|null $held_by
 * @property Carbon|null $held_at
 * @property string|null $hold_reason
 * @property int|null $parent_sales_order_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Client $client
 * @property-read Quotation|null $quotation
 * @property-read User $creator
 * @property-read User|null $approver
 * @property-read User|null $holder
 * @property-read Collection|SalesOrderItem[] $items
 * @property-read SalesOrder|null $parent
 * @property-read SalesOrder|null $remainder
 */
#[Fillable([
    'client_id',
    'status',
    'required_date',
    'estimated_delivery_date',
    'notes',
    'shipping_address',
    'client_business_name',
    'client_nit',
    'client_contact_name',
    'client_phone',
    'priority',
    'quotation_id',
    'created_by',
    'approved_by',
    'approved_at',
    'approval_note',
    'is_partial_approval',
    'held_by',
    'held_at',
    'hold_reason',
    'parent_sales_order_id',
])]
class SalesOrder extends Model
{
    /** @use HasFactory<SalesOrderFactory> */
    use HasAuditDescription, HasFactory, LogsActivity;

    protected string $auditLabel = 'Pedido';

    protected string $auditIdentifierAttribute = 'id';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('pedidos')
            ->setDescriptionForEvent(fn (string $eventName) => $this->getAuditDescription($eventName))
            ->logOnly(['client_id', 'status', 'required_date', 'estimated_delivery_date', 'notes', 'shipping_address', 'client_business_name', 'client_nit', 'client_contact_name', 'client_phone', 'priority', 'quotation_id', 'approved_by', 'approved_at', 'approval_note', 'is_partial_approval', 'held_by', 'held_at', 'hold_reason', 'parent_sales_order_id'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected function casts(): array
    {
        return [
            'status' => SalesOrderStatus::class,
            'priority' => SalesOrderPriority::class,
            'required_date' => 'date:Y-m-d',
            'estimated_delivery_date' => 'date:Y-m-d',
            'approved_at' => 'datetime',
            'held_at' => 'datetime',
            'is_partial_approval' => 'boolean',
        ];
    }

    public function scopeByStatus(Builder $query, string $status): void
    {
        $query->where('status', $status);
    }

    public function scopePending(Builder $query): void
    {
        $query->whereIn('status', [SalesOrderStatus::Pending->value, SalesOrderStatus::InProgress->value]);
    }

    /**
     * Lo que espera la decisión de quien aprueba (contador del menú y tarjeta del dashboard). Los retenidos esperan al
     * cliente, no a ella: no cuentan.
     */
    public function scopeAwaitingApproval(Builder $query): void
    {
        $query->where('status', SalesOrderStatus::PendingApproval->value);
    }

    /**
     * Registros con dueño (docs/MATRIZ_RBAC.md §1): view_all ve todos; view_own solo los propios.
     * Sin usuario autenticado no se ve nada (fail-safe): este scope solo se llama detrás de 'auth',
     * pero no debe asumir eso silenciosamente si algún día se reutiliza desde un job o comando.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            // Fail-safe: sin usuario, no se devuelve ningún registro (nunca "todo").
            return $query->whereRaw('1 = 0');
        }

        if ($user->can(Permission::SalesOrdersViewAll->value)) {
            return $query;
        }

        return $query->where('created_by', $user->id);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'held_by');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class, 'quotation_id');
    }

    /**
     * Ordenadas por id: sin orden, PostgreSQL puede devolverlas distinto en cada carga.
     */
    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class, 'sales_order_id')->orderBy('id');
    }

    /**
     * La huella de las líneas: cambia si alguna se agrega, se quita o cambia de producto, presentación, cantidad o color.
     * La pantalla la recibe con las líneas que muestra y la devuelve al aprobar o editar productos: así se sabe si el
     * pedido cambió mientras estaba abierta (`SalesOrderDecisionLock::lockSeen`). Se lee de la base, no de la relación
     * cargada: con el pedido bloqueado tiene que ser la de ahora.
     */
    public function linesVersion(): string
    {
        return self::linesVersionOf($this->items()->get());
    }

    /**
     * La huella de unas líneas ya cargadas: las que muestra la pantalla.
     *
     * @param  Collection<int, SalesOrderItem>  $items
     */
    public static function linesVersionOf(Collection $items): string
    {
        return hash('sha256', $items
            ->sortBy('id')
            ->map(fn (SalesOrderItem $item): string => implode('|', [
                $item->id,
                $item->product_id,
                $item->product_variant_id ?? '',
                (int) $item->quantity,
                $item->color ?? '',
            ]))
            ->implode("\n"));
    }

    /**
     * Pedido del que salió este como resto de una aprobación parcial.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'parent_sales_order_id');
    }

    /**
     * Pedido con lo que no se aprobó de este (aprobación parcial). Hay a lo sumo uno: aprobado, el pedido queda
     * «Pendiente» y no se vuelve a aprobar (índice único en `parent_sales_order_id`). El resto de un resto cuelga del
     * segundo, no del primero.
     */
    public function remainder(): HasOne
    {
        return $this->hasOne(SalesOrder::class, 'parent_sales_order_id');
    }

    /**
     * Si se puede aprobar parcial: hace falta al menos una unidad que salga y una que pase al resto. La ventana de
     * aprobar oculta la casilla si no; `SalesOrderRemainderSplitter` lo vuelve a exigir con las líneas bloqueadas.
     */
    public function canBeSplit(): bool
    {
        // Un pedido aprobado parcial que se editó vuelve a aprobación, pero ya tiene su resto: solo se aprueba completo
        // (índice único en `parent_sales_order_id`).
        return $this->remainder === null
            && $this->items->sum(fn (SalesOrderItem $item): int => (int) $item->quantity) >= 2;
    }

    /**
     * Productos y presentaciones que el pedido ya tiene: al editar sus líneas se aceptan aunque estén inactivos.
     *
     * @return array{product_ids: list<int>, variant_ids: list<int>}
     */
    public function keptItemRecords(): array
    {
        $items = $this->items()->get(['product_id', 'product_variant_id']);

        return [
            'product_ids' => $items->pluck('product_id')->map(fn ($id): int => (int) $id)->unique()->values()->all(),
            'variant_ids' => $items->pluck('product_variant_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all(),
        ];
    }

    /**
     * Si las líneas ya no son las de la cotización de origen (producto, presentación, cantidad y color), por ejemplo
     * tras editarlas. Un pedido aprobado parcial no se compara: parte de lo cotizado pasó a su resto. Usa `items`,
     * `quotation.items` y `remainder` cargados.
     */
    public function differsFromQuotation(): bool
    {
        if ($this->quotation === null || $this->remainder !== null) {
            return false;
        }

        $signature = fn (SalesOrderItem|QuotationItem $item): string => implode('|', [
            $item->product_id,
            $item->product_variant_id ?? '',
            (int) $item->quantity,
            trim((string) $item->color),
        ]);

        $orderLines = $this->items->map($signature)->sort()->values()->all();
        $quotedLines = $this->quotation->items->map($signature)->sort()->values()->all();

        return $orderLines !== $quotedLines;
    }

    /**
     * Día de planta en que se creó el pedido (`Y-m-d`): la fecha estimada de entrega no puede ser anterior (D-PV3).
     * `created_at` está en UTC, así que un pedido creado de noche en Bogotá ya diría el día siguiente.
     */
    public function createdOnPlantDay(): ?string
    {
        return app(TimezoneService::class)->plantDateOf($this->created_at);
    }
}
