<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertType;
use App\Enums\Permission;
use App\Enums\ProductionOrderStatus;
use App\Enums\QuotationStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Alert;
use App\Models\InventoryBatch;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderConsumptionReason;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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
            ...($canViewProduction ? ['production_open' => $this->productionOpen($user)] : []),
            ...($canViewQuotes ? ['quotes' => $this->quotes($user)] : []),
            ...($canViewSalesOrders ? ['sales_orders' => $this->salesOrders($user)] : []),
            ...($canViewProduction ? ['production_month' => $this->productionMonth()] : []),
            ...($canViewProduction ? ['production_trend' => $this->productionTrend()] : []),
            ...($canViewQuotes ? ['quotes_trend' => $this->quotesTrend($user)] : []),
            ...($user->can(Permission::CostsView->value) ? ['costs' => $this->costs($user)] : []),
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
     * OP abiertas en planta: pendientes, en curso y en revisión, con las devueltas por revisión marcadas con su motivo.
     * Las OP no se asignan a un operador: son todas las abiertas. Las en revisión solo entran a la lista de quien no tiene
     * el bloque «OP por revisar» (el operador sigue viendo lo que envió); a quien revisa ya le salen allí.
     *
     * @return array{pending: int, in_progress: int, in_review: int, returned: int, orders: list<array<string, mixed>>}
     */
    private function productionOpen(User $user): array
    {
        $statuses = [ProductionOrderStatus::Pending, ProductionOrderStatus::InProgress];

        if (! $user->can(Permission::ProductionOrdersComplete->value)) {
            $statuses[] = ProductionOrderStatus::PendingReview;
        }

        $count = fn (ProductionOrderStatus $status): int => ProductionOrder::query()->where('status', $status)->count();

        return [
            'pending' => $count(ProductionOrderStatus::Pending),
            'in_progress' => $count(ProductionOrderStatus::InProgress),
            'in_review' => $count(ProductionOrderStatus::PendingReview),
            'returned' => ProductionOrder::query()
                ->where('status', ProductionOrderStatus::InProgress)
                ->whereNotNull('rejection_reason')
                ->count(),
            // Primero las devueltas (piden corregir algo), luego por fecha planeada.
            'orders' => $this->productionOrderRows(ProductionOrder::query()
                ->whereIn('status', $statuses)
                ->orderByRaw('CASE WHEN rejection_reason IS NULL THEN 1 ELSE 0 END')
                ->orderBy('planned_date')
                ->oldest('id')),
        ];
    }

    /**
     * Las cifras de producción del mes de planta contra el mes anterior: kilos producidos (lo envasado más el sobrante,
     * `yield_real_quantity`), OP completadas, rendimiento promedio y OP con sobreconsumo (con motivo registrado).
     *
     * @return array<string, array{value: string|null, previous: string|null, change: string|null}>
     */
    private function productionMonth(): array
    {
        [$monthStart, $today, $previousStart, $previousEnd] = $this->monthRanges();
        $current = $this->completedOrdersBetween($monthStart, $today);
        $previous = $this->completedOrdersBetween($previousStart, $previousEnd);

        $overconsumption = fn (string $from, string $to): string => (string) ProductionOrderConsumptionReason::query()
            ->whereHas('productionOrder', fn (Builder $query) => $query
                ->where('status', ProductionOrderStatus::Completed)
                ->whereDate('completion_date', '>=', $from)
                ->whereDate('completion_date', '<=', $to))
            ->distinct('production_order_id')
            ->count('production_order_id');

        return [
            'kilograms' => $this->kpi($this->sumOf($current, 'yield_real_quantity'), $this->sumOf($previous, 'yield_real_quantity')),
            'completed' => $this->kpi((string) $current->count(), (string) $previous->count()),
            'average_yield' => $this->kpi($this->averageOf($current, 'yield_percentage'), $this->averageOf($previous, 'yield_percentage'), points: true),
            'overconsumption' => $this->kpi($overconsumption($monthStart, $today), $overconsumption($previousStart, $previousEnd)),
        ];
    }

    /**
     * Kilos producidos por día (últimos 30), por semana (últimas 12, de lunes a domingo) y por mes (últimos 12).
     *
     * @return array<string, list<array{period: string, kilograms: string}>>
     */
    private function productionTrend(): array
    {
        $today = CarbonImmutable::parse($this->timezone->todayInPlant());
        // Del día 1 hacia atrás: restar meses a un 31 desborda al mes siguiente (31 de enero − 11 meses = 3 de marzo) y la
        // barra más vieja quedaría sin OP. Es el mismo inicio de la serie mensual.
        $firstMonth = $today->startOfMonth()->subMonths(11);
        $orders = $this->completedOrdersBetween($firstMonth->toDateString(), $today->toDateString());

        $series = function (int $count, string $unit, string $format) use ($today, $orders, $firstMonth): array {
            $start = match ($unit) {
                'day' => $today->subDays($count - 1),
                'week' => $today->startOfWeek(CarbonInterface::MONDAY)->subWeeks($count - 1),
                default => $firstMonth,
            };
            $buckets = [];

            for ($i = 0; $i < $count; $i++) {
                $buckets[$start->add($unit, $i)->format($format)] = '0';
            }

            foreach ($orders as $order) {
                $date = CarbonImmutable::parse($order->completion_date);
                $key = ($unit === 'week' ? $date->startOfWeek(CarbonInterface::MONDAY) : $date)->format($format);

                if (isset($buckets[$key])) {
                    $buckets[$key] = $this->calculator->add($buckets[$key], (string) ($order->yield_real_quantity ?? '0'));
                }
            }

            // Como las tarjetas: se suma con 4 decimales y se redondea solo el total de cada barra.
            return array_map(
                fn (string $period, string $kilograms): array => ['period' => $period, 'kilograms' => $this->calculator->round($kilograms, 1)],
                array_keys($buckets),
                array_values($buckets),
            );
        };

        return [
            'days' => $series(30, 'day', 'Y-m-d'),
            'weeks' => $series(12, 'week', 'Y-m-d'),
            'months' => $series(12, 'month', 'Y-m'),
        ];
    }

    /**
     * Valor cotizado contra aceptado de los últimos 6 meses, por la fecha de la cotización (la fecha en que se aceptó
     * no se guarda). Cotizado: todas menos los borradores. Respeta view_own / view_all.
     *
     * @return list<array{period: string, quoted: string, accepted: string}>
     */
    private function quotesTrend(User $user): array
    {
        $today = CarbonImmutable::parse($this->timezone->todayInPlant());
        $start = $today->startOfMonth()->subMonths(5);
        $months = [];

        for ($i = 0; $i < 6; $i++) {
            $months[$start->addMonths($i)->format('Y-m')] = ['quoted' => '0', 'accepted' => '0'];
        }

        $quotes = Quotation::query()
            ->visibleTo($user)
            ->where('status', '!=', QuotationStatus::Draft)
            ->whereDate('quotation_date', '>=', $start->toDateString())
            ->whereDate('quotation_date', '<=', $today->toDateString())
            ->get(['id', 'status', 'quotation_date', 'total']);

        foreach ($quotes as $quote) {
            $key = CarbonImmutable::parse($quote->quotation_date)->format('Y-m');

            if (! isset($months[$key])) {
                continue;
            }

            $months[$key]['quoted'] = $this->calculator->add($months[$key]['quoted'], (string) $quote->total);

            if ($quote->status === QuotationStatus::Accepted) {
                $months[$key]['accepted'] = $this->calculator->add($months[$key]['accepted'], (string) $quote->total);
            }
        }

        return array_map(
            fn (string $period, array $values): array => [
                'period' => $period,
                'quoted' => $this->calculator->round($values['quoted'], 0),
                'accepted' => $this->calculator->round($values['accepted'], 0),
            ],
            array_keys($months),
            array_values($months),
        );
    }

    /**
     * Valor del inventario de materia prima hoy (lo que queda de cada lote por su precio) y MP con variación de precio
     * abierta. Solo con `costs.view`.
     *
     * @return array{inventory_value: string, price_variations: int}
     */
    private function costs(User $user): array
    {
        // Sumado en la base, como el precio de referencia (`RawMaterialReferencePriceService`); `normalize` por si SQLite lo
        // devuelve como float en notación científica.
        $inventoryValue = InventoryBatch::query()
            ->available()
            ->selectRaw('SUM(remaining_quantity * unit_price) as total')
            ->value('total');

        return [
            'inventory_value' => $this->calculator->round($this->calculator->normalize($inventoryValue ?? '0'), 0),
            'price_variations' => Alert::query()
                ->visibleTo($user)
                ->where('is_resolved', false)
                ->where('type', AlertType::VariacionPrecio)
                ->count(),
        ];
    }

    /**
     * @return Collection<int, ProductionOrder>
     */
    private function completedOrdersBetween(string $from, string $to): Collection
    {
        return ProductionOrder::query()
            ->where('status', ProductionOrderStatus::Completed)
            ->whereDate('completion_date', '>=', $from)
            ->whereDate('completion_date', '<=', $to)
            ->get(['id', 'completion_date', 'yield_real_quantity', 'yield_percentage'])
            ->toBase();
    }

    /**
     * Del primer día del mes de planta a hoy, y el mes anterior completo.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function monthRanges(): array
    {
        $today = CarbonImmutable::parse($this->timezone->todayInPlant());
        $previous = $today->startOfMonth()->subMonth();

        return [
            $today->startOfMonth()->toDateString(),
            $today->toDateString(),
            $previous->toDateString(),
            $previous->endOfMonth()->toDateString(),
        ];
    }

    /**
     * Una cifra con su valor del mes anterior y el cambio: en % del anterior, o en puntos si la cifra ya es un % (`points`).
     * Sin anterior (o en 0), el cambio no se calcula.
     *
     * @return array{value: string|null, previous: string|null, change: string|null}
     */
    private function kpi(?string $value, ?string $previous, bool $points = false): array
    {
        $change = null;

        if ($value !== null && $previous !== null) {
            if ($points) {
                $change = $this->calculator->round($this->calculator->sub($value, $previous), 1);
            } elseif (! $this->calculator->isZero($previous)) {
                $change = $this->calculator->round($this->calculator->mul($this->calculator->div($this->calculator->sub($value, $previous), $previous, 6), '100'), 1);
            }
        }

        return ['value' => $value, 'previous' => $previous, 'change' => $change];
    }

    /**
     * @param  Collection<int, ProductionOrder>  $orders
     */
    private function sumOf(Collection $orders, string $column): string
    {
        return $this->calculator->round($this->calculator->sum(
            $orders->map(fn (ProductionOrder $order): string => (string) ($order->{$column} ?? '0'))->all(),
        ), 1);
    }

    /**
     * @param  Collection<int, ProductionOrder>  $orders
     */
    private function averageOf(Collection $orders, string $column): ?string
    {
        $values = $orders->pluck($column)->filter(fn ($value): bool => $value !== null)->map(fn ($value): string => (string) $value)->values()->all();

        return $values === []
            ? null
            : $this->calculator->round($this->calculator->div($this->calculator->sum($values), (string) count($values)), 1);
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
     * @return array<string, mixed>
     */
    private function quotes(User $user): array
    {
        [$monthStart, $today, $previousStart, $previousEnd] = $this->monthRanges();

        // Cotizado: todo lo que salió (no borradores), por la fecha de la cotización. Aceptadas: de esas, las aceptadas.
        $month = function (string $from, string $to) use ($user): array {
            $quotes = Quotation::query()
                ->visibleTo($user)
                ->where('status', '!=', QuotationStatus::Draft)
                ->whereDate('quotation_date', '>=', $from)
                ->whereDate('quotation_date', '<=', $to)
                ->get(['id', 'status', 'total']);
            $accepted = $quotes->filter(fn (Quotation $quote): bool => $quote->status === QuotationStatus::Accepted)->count();

            return [
                'value' => $this->calculator->round($this->calculator->sum($quotes->map(fn (Quotation $quote): string => (string) $quote->total)->all()), 0),
                'rate' => $quotes->isEmpty() ? null : $this->calculator->round($this->calculator->mul($this->calculator->div((string) $accepted, (string) $quotes->count(), 6), '100'), 1),
            ];
        };

        $current = $month($monthStart, $today);
        $previous = $month($previousStart, $previousEnd);

        return [
            'active' => Quotation::query()
                ->visibleTo($user)
                ->whereIn('status', [QuotationStatus::Draft, QuotationStatus::Sent])
                ->count(),
            'accepted' => Quotation::query()->visibleTo($user)->where('status', QuotationStatus::Accepted)->count(),
            'quoted_value' => $this->kpi($current['value'], $previous['value']),
            'acceptance_rate' => $this->kpi($current['rate'], $previous['rate'], points: true),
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
