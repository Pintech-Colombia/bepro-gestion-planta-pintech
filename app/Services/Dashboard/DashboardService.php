<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\Permission;
use App\Enums\ProductionOrderStatus;
use App\Enums\QuotationStatus;
use App\Enums\QuotationValidity;
use App\Enums\SalesOrderStatus;
use App\Models\FinishedProductBatchStock;
use App\Models\InventoryBatch;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderConsumptionReason;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Alerts\AlertService;
use App\Services\DecimalCalculator;
use App\Services\TimezoneService;
use App\Support\PeriodSeries;
use Carbon\CarbonImmutable;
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
        private readonly PeriodSeries $periodSeries,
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
            ...($user->can(Permission::CostsView->value) ? ['costs' => $this->costs()] : []),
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
        $statuses = ProductionOrderStatus::inPlant();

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
     * `kilogramsOf`), rendimiento en kilos, OP a tiempo y OP con sobreconsumo (con motivo registrado). `completed` y
     * `completed_on_time` son los conteos de este mes que explican el % a tiempo.
     *
     * @return array<string, array{value: string|null, previous: string|null, change: string|null}|int>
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
            'kilograms' => $this->kpi($this->kilogramsSum($current), $this->kilogramsSum($previous)),
            'yield' => $this->kpi($this->yieldOf($current), $this->yieldOf($previous), points: true),
            'on_time' => $this->kpi(
                $this->percentageOf($this->onTimeCount($current), $current->count()),
                $this->percentageOf($this->onTimeCount($previous), $previous->count()),
                points: true,
            ),
            'completed' => $current->count(),
            'completed_on_time' => $this->onTimeCount($current),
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
        $rows = $this->completedOrdersBetween(PeriodSeries::start($today, PeriodSeries::MONTH, 12)->toDateString(), $today->toDateString())
            ->map(fn (ProductionOrder $order): array => [
                'date' => $order->completion_date->toDateString(),
                'key' => 'kilograms',
                'value' => $this->kilogramsOf($order),
            ])
            ->all();

        return [
            'days' => $this->periodSeries->build($today, PeriodSeries::DAY, 30, ['kilograms'], $rows, 1),
            'weeks' => $this->periodSeries->build($today, PeriodSeries::WEEK, 12, ['kilograms'], $rows, 1),
            'months' => $this->periodSeries->build($today, PeriodSeries::MONTH, 12, ['kilograms'], $rows, 1),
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
        $rows = [];

        $quotes = Quotation::query()
            ->visibleTo($user)
            ->where('status', '!=', QuotationStatus::Draft)
            ->whereDate('quotation_date', '>=', PeriodSeries::start($today, PeriodSeries::MONTH, 6)->toDateString())
            ->whereDate('quotation_date', '<=', $today->toDateString())
            ->get(['id', 'status', 'quotation_date', 'total']);

        foreach ($quotes as $quote) {
            $date = CarbonImmutable::parse($quote->quotation_date)->toDateString();
            $rows[] = ['date' => $date, 'key' => 'quoted', 'value' => (string) $quote->total];

            if ($quote->status === QuotationStatus::Accepted) {
                $rows[] = ['date' => $date, 'key' => 'accepted', 'value' => (string) $quote->total];
            }
        }

        return $this->periodSeries->build($today, PeriodSeries::MONTH, 6, ['quoted', 'accepted'], $rows, 0);
    }

    /**
     * Valor del inventario a hoy, solo con `costs.view`. Materia prima: lo que queda de cada lote por su precio. Producto
     * terminado: las unidades de cada lote por su costo de traslado (granel, envase, etiqueta y CIF), sin los saldos; un
     * lote sin costo no suma y se cuenta aparte.
     *
     * @return array{inventory_value: string, finished_inventory_value: string, finished_lots_without_cost: int}
     */
    private function costs(): array
    {
        $rawMaterials = InventoryBatch::query()
            ->available()
            ->selectRaw('SUM(remaining_quantity * unit_price) as total')
            ->value('total');

        $finishedStocks = FinishedProductBatchStock::query()
            ->join('finished_product_batches', 'finished_product_batches.id', '=', 'finished_product_batch_stocks.finished_product_batch_id')
            ->where('finished_product_batch_stocks.quantity', '>', 0);

        return [
            'inventory_value' => $this->inventoryValue($rawMaterials),
            'finished_inventory_value' => $this->inventoryValue((clone $finishedStocks)
                ->selectRaw('SUM(finished_product_batch_stocks.quantity * finished_product_batches.transfer_unit_cost) as total')
                ->value('total')),
            'finished_lots_without_cost' => $finishedStocks
                ->whereNull('finished_product_batches.transfer_unit_cost')
                ->distinct()
                ->count('finished_product_batches.id'),
        ];
    }

    /**
     * Un valor sumado en la base, como el precio de referencia (`RawMaterialReferencePriceService`), en pesos enteros;
     * `normalize` por si SQLite lo devuelve como float en notación científica.
     */
    private function inventoryValue(string|int|float|null $total): string
    {
        return $this->calculator->round($this->calculator->normalize($total ?? '0'), 0);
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
            ->get(['id', 'planned_date', 'submitted_at', 'completion_date', 'yield_real_quantity', 'yield_theoretical_quantity', 'kg_per_product_unit'])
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
    private function kilogramsSum(Collection $orders): string
    {
        return $this->calculator->round($this->calculator->sum(
            $orders->map(fn (ProductionOrder $order): string => $this->kilogramsOf($order))->all(),
        ), 1);
    }

    /**
     * Los kilos de una OP completada: su rendimiento real está en galones y se multiplica por su peso por galón, que es
     * obligatorio al completar.
     */
    private function kilogramsOf(ProductionOrder $order): string
    {
        return $this->calculator->mul((string) ($order->yield_real_quantity ?? '0'), (string) ($order->kg_per_product_unit ?? '0'), 4);
    }

    /**
     * El rendimiento de varias OP en kilos: lo que salió entre lo planeado de todas juntas, no el promedio de sus % (una OP
     * de 10 kg pesaría lo mismo que una de 1.000). Null si ninguna tiene cantidad planeada.
     *
     * @param  Collection<int, ProductionOrder>  $orders
     */
    private function yieldOf(Collection $orders): ?string
    {
        $measured = $orders->filter(fn (ProductionOrder $order): bool => $order->yield_theoretical_quantity !== null);
        $planned = $this->calculator->sum($measured
            ->map(fn (ProductionOrder $order): string => $this->calculator->mul((string) $order->yield_theoretical_quantity, (string) ($order->kg_per_product_unit ?? '0'), 4))
            ->all());
        $real = $this->calculator->sum($measured->map(fn (ProductionOrder $order): string => $this->kilogramsOf($order))->all());

        return $this->percentageOf($real, $planned);
    }

    /**
     * OP terminadas a tiempo: la planta las envió a revisión (la última vez, si se devolvieron) a más tardar en su fecha
     * planificada, que es el día en que se estima terminarlas. Lo que tarde la revisión no cuenta contra la planta. Una
     * completada sin pasar por revisión se mide por su fecha de cierre.
     *
     * @param  Collection<int, ProductionOrder>  $orders
     */
    private function onTimeCount(Collection $orders): int
    {
        return $orders
            ->filter(fn (ProductionOrder $order): bool => ($this->timezone->plantDateOf($order->submitted_at) ?? $order->completion_date->toDateString()) <= $order->planned_date->toDateString())
            ->count();
    }

    /** Qué % es una parte del total, con un decimal. Null si el total es 0. */
    private function percentageOf(string|int $part, string|int $total): ?string
    {
        return $this->calculator->isZero($total)
            ? null
            : $this->calculator->round($this->calculator->mul($this->calculator->div($part, $total, 6), '100'), 1);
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
            ->whereIn('status', SalesOrderStatus::approvalQueue());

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
     * Cotizaciones activas, aceptadas y las enviadas que vencen pronto, con las cifras del mes. Respeta view_own / view_all.
     *
     * @return array<string, mixed>
     */
    private function quotes(User $user): array
    {
        [$monthStart, $today, $previousStart, $previousEnd] = $this->monthRanges();

        // Cotizado: todo lo que salió (no borradores), por la fecha de la cotización.
        $quotedValue = fn (string $from, string $to): string => $this->calculator->round($this->calculator->sum(
            Quotation::query()
                ->visibleTo($user)
                ->where('status', '!=', QuotationStatus::Draft)
                ->whereDate('quotation_date', '>=', $from)
                ->whereDate('quotation_date', '<=', $to)
                ->get(['id', 'total'])
                ->map(fn (Quotation $quote): string => (string) $quote->total)
                ->all(),
        ), 0);

        $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();
        $current = $this->quotesClosedBetween($user, $monthStart, $yesterday);
        $previous = $this->quotesClosedBetween($user, $previousStart, $previousEnd);

        return [
            'active' => Quotation::query()
                ->visibleTo($user)
                ->whereIn('status', [QuotationStatus::Draft, QuotationStatus::Sent])
                ->count(),
            'accepted' => Quotation::query()->visibleTo($user)->where('status', QuotationStatus::Accepted)->count(),
            'quoted_value' => $this->kpi($quotedValue($monthStart, $today), $quotedValue($previousStart, $previousEnd)),
            'closing_rate' => $this->kpi(
                $this->percentageOf($current['accepted'], $current['total']),
                $this->percentageOf($previous['accepted'], $previous['total']),
                points: true,
            ),
            'closing_accepted' => $current['accepted'],
            'closing_total' => $current['total'],
            'expiring' => $this->expiringQuotes($user),
        ];
    }

    /**
     * Las cotizaciones (no borradores) cuya validez terminó entre dos fechas, y cuántas de ellas se aceptaron. Se agrupan
     * por el día en que vencen y no por su fecha: así todas tuvieron el mismo plazo para responderse. Por su fecha, ninguna
     * de este mes alcanza a vencer (la validez mínima es de 30 días) y la tasa ignoraría las que nadie respondió. Sin
     * validez guardada, cuenta la más larga.
     *
     * @return array{accepted: int, total: int}
     */
    private function quotesClosedBetween(User $user, string $from, string $to): array
    {
        $longest = QuotationValidity::SixtyDays;
        $quotes = Quotation::query()
            ->visibleTo($user)
            ->where('status', '!=', QuotationStatus::Draft)
            ->whereDate('quotation_date', '>=', CarbonImmutable::parse($from)->subDays($longest->value)->toDateString())
            ->whereDate('quotation_date', '<=', $to)
            ->get(['id', 'status', 'quotation_date', 'validity_days'])
            ->filter(function (Quotation $quote) use ($longest, $from, $to): bool {
                $expiresOn = $this->expiresOn($quote, $longest)?->toDateString();

                return $expiresOn >= $from && $expiresOn <= $to;
            });

        return [
            'accepted' => $quotes->where('status', QuotationStatus::Accepted)->count(),
            'total' => $quotes->count(),
        ];
    }

    /**
     * El último día en que la cotización sigue vigente: su fecha más los días de validez. Si no los tiene guardados, los
     * de `$default`; sin ellos, null.
     */
    private function expiresOn(Quotation $quotation, ?QuotationValidity $default = null): ?CarbonImmutable
    {
        $validity = $quotation->validity_days ?? $default;

        return $validity === null
            ? null
            : CarbonImmutable::parse($quotation->quotation_date)->addDays($validity->value);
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
                'expires_on' => $this->expiresOn($quotation),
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
