<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Permission;
use App\Enums\ProductionOrderStatus;
use App\Enums\QuotationStatus;
use App\Enums\SalesOrderStatus;
use App\Models\ProductionOrder;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * El dashboard por bloques: cada bloque llega solo si el usuario tiene su permiso, así un rol nuevo o con permisos de
 * varias áreas ve todo lo suyo sin tocar código. La pantalla los pinta en orden de prioridad: primero lo que pide una
 * acción (OP por revisar, pedidos por aprobar, alertas), después el estado y al final las cifras del mes.
 */
class DashboardService
{
    /** Filas de cada lista del dashboard: el resto está en el listado al que enlaza. */
    private const LIST_LIMIT = 5;

    /** Cotizaciones enviadas que vencen dentro de estos días. */
    private const EXPIRING_QUOTE_DAYS = 7;

    public function __construct(
        private readonly AlertService $alertService,
        private readonly TimezoneService $timezone,
        private readonly DecimalCalculator $calculator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
        $canViewQuotes = $user->canAny([Permission::QuotationsViewOwn->value, Permission::QuotationsViewAll->value]);
        $canViewSalesOrders = $user->canAny([Permission::SalesOrdersViewOwn->value, Permission::SalesOrdersViewAll->value]);
        $canViewProduction = $user->can(Permission::ProductionOrdersView->value);

        return [
            ...($user->can(Permission::ProductionOrdersComplete->value) ? ['production_review' => $this->productionReview()] : []),
            ...($user->can(Permission::SalesOrdersApprove->value) ? ['sales_approval' => $this->salesApproval($user)] : []),
            ...($user->can(Permission::AlertsView->value) ? ['alerts' => $this->alertService->unresolvedBreakdown($user)] : []),
            ...($canViewProduction ? ['production_open' => $this->productionOpen()] : []),
            ...($canViewQuotes ? ['quotes' => $this->quotes($user)] : []),
            ...($canViewSalesOrders ? ['sales_orders' => $this->salesOrders($user)] : []),
            ...($canViewProduction ? ['production_month' => $this->productionMonth()] : []),
        ];
    }

    /**
     * OP que esperan la revisión de producción para completarse.
     *
     * @return array{count: int, orders: list<array<string, mixed>>}
     */
    private function productionReview(): array
    {
        $query = ProductionOrder::query()->where('status', ProductionOrderStatus::PendingReview);

        return [
            'count' => (clone $query)->count(),
            'orders' => $this->productionOrderRows($query->oldest('submitted_at')->oldest('id')),
        ];
    }

    /**
     * OP abiertas en planta: pendientes y en curso, con las devueltas por revisión marcadas con su motivo. Las OP no se
     * asignan a un operador: son todas las abiertas.
     *
     * @return array{pending: int, in_progress: int, returned: int, orders: list<array<string, mixed>>}
     */
    private function productionOpen(): array
    {
        $open = ProductionOrder::query()->whereIn('status', [ProductionOrderStatus::Pending, ProductionOrderStatus::InProgress]);

        return [
            'pending' => (clone $open)->where('status', ProductionOrderStatus::Pending)->count(),
            'in_progress' => (clone $open)->where('status', ProductionOrderStatus::InProgress)->count(),
            'returned' => (clone $open)->where('status', ProductionOrderStatus::InProgress)->whereNotNull('rejection_reason')->count(),
            // Primero las devueltas (piden corregir algo), luego por fecha planeada.
            'orders' => $this->productionOrderRows($open
                ->orderByRaw('CASE WHEN rejection_reason IS NULL THEN 1 ELSE 0 END')
                ->orderBy('planned_date')
                ->oldest('id')),
        ];
    }

    /**
     * Lo producido en el mes de planta: OP completadas, las de hoy y el rendimiento promedio.
     *
     * @return array{completed: int, completed_today: int, average_yield: string|null}
     */
    private function productionMonth(): array
    {
        $today = $this->timezone->todayInPlant();
        $monthStart = CarbonImmutable::parse($today)->startOfMonth()->toDateString();

        $completed = ProductionOrder::query()
            ->where('status', ProductionOrderStatus::Completed)
            ->whereDate('completion_date', '>=', $monthStart)
            ->whereDate('completion_date', '<=', $today)
            ->get(['id', 'completion_date', 'yield_percentage']);

        $yields = $completed->pluck('yield_percentage')->filter(fn ($value): bool => $value !== null)->map(fn ($value): string => (string) $value)->values()->all();

        return [
            'completed' => $completed->count(),
            'completed_today' => $completed->filter(fn (ProductionOrder $order): bool => $order->completion_date?->toDateString() === $today)->count(),
            'average_yield' => $yields === []
                ? null
                : $this->calculator->round($this->calculator->div($this->calculator->sum($yields), (string) count($yields)), 1),
        ];
    }

    /**
     * La cola de aprobación de pedidos: por aprobar y retenidos, los más viejos primero.
     *
     * @return array{awaiting: int, on_hold: int, orders: list<array<string, mixed>>}
     */
    private function salesApproval(User $user): array
    {
        $queue = SalesOrder::query()
            ->visibleTo($user)
            ->whereIn('status', [SalesOrderStatus::PendingApproval, SalesOrderStatus::OnHold]);

        return [
            'awaiting' => (clone $queue)->where('status', SalesOrderStatus::PendingApproval)->count(),
            'on_hold' => (clone $queue)->where('status', SalesOrderStatus::OnHold)->count(),
            'orders' => $this->salesOrderRows($queue->oldest()->oldest('id')),
        ];
    }

    /**
     * Pedidos en curso (pendientes, en progreso y listos), el de fecha requerida más cercana primero: a comercial le dice
     * cómo van, a producción qué toca entregar. Respeta view_own / view_all.
     *
     * @return array{open: int, orders: list<array<string, mixed>>}
     */
    private function salesOrders(User $user): array
    {
        $open = SalesOrder::query()
            ->visibleTo($user)
            ->whereIn('status', [SalesOrderStatus::Pending, SalesOrderStatus::InProgress, SalesOrderStatus::Ready]);

        return [
            'open' => (clone $open)->count(),
            // Sin fecha requerida (pedidos de antes de que fuera obligatoria), al final.
            'orders' => $this->salesOrderRows($open
                ->orderByRaw('CASE WHEN required_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('required_date')
                ->oldest('id')),
        ];
    }

    /**
     * Cotizaciones activas, aceptadas y las enviadas que vencen pronto. Respeta view_own / view_all.
     *
     * @return array{active: int, accepted: int, expiring: list<array<string, mixed>>}
     */
    private function quotes(User $user): array
    {
        return [
            'active' => Quotation::query()
                ->visibleTo($user)
                ->whereIn('status', [QuotationStatus::Draft, QuotationStatus::Sent])
                ->count(),
            'accepted' => Quotation::query()->visibleTo($user)->where('status', QuotationStatus::Accepted)->count(),
            'expiring' => $this->expiringQuotes($user),
        ];
    }

    /**
     * Enviadas cuya vigencia (fecha de la cotización + días de validez) vence entre hoy y los próximos días. La suma de
     * días se hace aquí y no en SQL (difiere entre PostgreSQL y SQLite); solo se leen las de los últimos 60 días, la
     * vigencia más larga.
     *
     * @return list<array<string, mixed>>
     */
    private function expiringQuotes(User $user): array
    {
        $today = CarbonImmutable::parse($this->timezone->todayInPlant());
        $limit = $today->addDays(self::EXPIRING_QUOTE_DAYS);

        return Quotation::query()
            ->with('client:id,business_name')
            ->visibleTo($user)
            ->where('status', QuotationStatus::Sent)
            ->whereNotNull('validity_days')
            ->whereDate('quotation_date', '>=', $today->subDays(60)->toDateString())
            ->get(['id', 'quotation_number', 'client_id', 'client_business_name', 'quotation_date', 'validity_days', 'status'])
            ->map(fn (Quotation $quotation): array => [
                'quotation' => $quotation,
                'expires_on' => CarbonImmutable::parse($quotation->quotation_date)->addDays($quotation->validity_days->value),
            ])
            ->filter(fn (array $row): bool => $row['expires_on']->betweenIncluded($today, $limit))
            ->sortBy(fn (array $row): string => $row['expires_on']->toDateString().'-'.str_pad((string) $row['quotation']->id, 10, '0', STR_PAD_LEFT))
            ->take(self::LIST_LIMIT)
            ->map(fn (array $row): array => [
                'id' => $row['quotation']->id,
                'quotation_number' => $row['quotation']->quotation_number,
                'client_name' => $row['quotation']->client_business_name ?? $row['quotation']->client?->business_name,
                'expires_on' => $row['expires_on']->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function productionOrderRows(Builder $query): array
    {
        return $query
            ->with(['product:id,name'])
            ->limit(self::LIST_LIMIT)
            ->get(['id', 'order_number', 'status', 'product_id', 'color', 'planned_date', 'rejection_reason'])
            ->map(fn (ProductionOrder $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'product_name' => $order->product !== null ? $order->productDisplayName() : null,
                'planned_date' => $order->planned_date?->format('Y-m-d'),
                // Devuelta por revisión: sigue en curso con el motivo para corregir.
                'rejection_reason' => $order->status === ProductionOrderStatus::InProgress ? $order->rejection_reason : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function salesOrderRows(Builder $query): array
    {
        return $query
            ->with('client:id,business_name')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (SalesOrder $order): array => [
                'id' => $order->id,
                'status' => $order->status->value,
                'client_name' => $order->client_business_name ?? $order->client?->business_name,
                'required_date' => $order->required_date?->format('Y-m-d'),
            ])
            ->values()
            ->all();
    }
}
