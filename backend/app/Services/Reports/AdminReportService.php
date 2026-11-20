<?php

namespace App\Services\Reports;

use App\Models\Commission;
use App\Models\Order;
use App\Models\Ride;
use App\Models\VendorPenalty;
use App\Models\VendorPenaltyRule;
use App\Services\VendorPenaltyService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Admin financial and operations reports (proposal §8.1 "Reporting").
 *
 * Every figure is attributed to the day the order or ride was placed, so a
 * breakdown by service, vendor, zone or day always reconciles with the
 * transaction-level CSV export for the same filters:
 *
 * - orders / completed / cancelled: order and ride counts by status.
 * - gmv: gross merchandise value. Order totals and completed ride fares,
 *   excluding cancelled, rejected and failed orders and failed payments.
 * - commission: platform commission (vendor + driver) net of its reversal
 *   entries (refund-driven partial reversals), fully reversed rows excluded.
 * - refunds: completed refunds paid back against those orders and rides.
 * - delivery_fees: delivery fees charged on counted food/grocery orders.
 * - ride_fares: fares of completed rides (the ride part of gmv).
 * - partner_earnings / driver_earnings: what delivery partners and drivers
 *   earned on those orders and rides, reversed earnings excluded.
 */
class AdminReportService
{
    /** Breakdowns available to the summary API and the CSV export. */
    public const DIMENSIONS = ['day', 'service', 'vendor', 'zone'];

    public const EXPORT_TYPES = ['day', 'service', 'vendor', 'zone', 'transactions', 'penalties'];

    public const METRICS = [
        'orders',
        'completed',
        'cancelled',
        'gmv',
        'commission',
        'refunds',
        'delivery_fees',
        'ride_fares',
        'partner_earnings',
        'driver_earnings',
    ];

    private const COUNT_METRICS = ['orders', 'completed', 'cancelled'];

    private const SERVICE_LABELS = ['food' => 'Food', 'grocery' => 'Grocery', 'ride' => 'Ride'];

    private const CANCELLED_ORDER_SQL = "UPPER(orders.status) IN ('CANCELLED', 'REJECTED', 'FAILED')";

    private const COMPLETED_ORDER_SQL = "UPPER(orders.status) IN ('DELIVERED', 'COMPLETED')";

    private const COUNTED_ORDER_SQL = "UPPER(orders.status) NOT IN ('CANCELLED', 'REJECTED', 'FAILED') AND UPPER(COALESCE(orders.payment_status, '')) <> 'FAILED'";

    private const CANCELLED_RIDE_SQL = "UPPER(rides.status) IN ('CANCELLED', 'NO_DRIVER_FOUND')";

    private const COMPLETED_RIDE_SQL = "UPPER(rides.status) IN ('COMPLETED', 'TRIP_COMPLETED')";

    private const RIDE_FARE_SQL = 'COALESCE(rides.final_fare, rides.estimated_fare, 0)';

    /**
     * An order belongs to its vendor's zone (falling back to the pickup zone
     * for a vendor without one), so a zone filter shows exactly the vendors
     * the filter lists for that zone, and agrees with the penalty figures.
     */
    private const ORDER_ZONE_SQL = 'COALESCE(report_vendors.zone_id, orders.pickup_zone_id)';

    /**
     * Totals plus every breakdown the admin Reports screen renders.
     *
     * @return array{
     *     filters: array<string, mixed>,
     *     totals: array<string, int|float>,
     *     by_service: list<array<string, mixed>>,
     *     by_vendor: list<array<string, mixed>>,
     *     vendor_count: int,
     *     by_zone: list<array<string, mixed>>,
     *     series: list<array<string, mixed>>
     * }
     */
    public function summary(ReportFilters $filters, int $vendorLimit = 50): array
    {
        $byService = $this->breakdown($filters, 'service');
        $byVendor = $this->breakdown($filters, 'vendor');

        return [
            'filters' => $filters->toArray(),
            'totals' => $this->sumRows($byService),
            'by_service' => $byService,
            'by_vendor' => array_slice($byVendor, 0, max(1, $vendorLimit)),
            'vendor_count' => count($byVendor),
            'by_zone' => $this->breakdown($filters, 'zone'),
            'series' => $this->series($filters),
            'penalties' => $this->penalties($filters),
        ];
    }

    /**
     * Choices for the Reports filters, in the order the screen asks for them:
     * service first, then zone, then (food and grocery only) a vendor of that
     * service in that zone. Every zone carries its vendor count per service,
     * and each vendor names its service and zone so the client can list "the
     * vendors of this service in this zone". Removed or suspended vendors stay
     * listed because their past orders are still reportable; vendors without a
     * zone only appear under "All zones".
     *
     * @return array{
     *     services: list<array{key: string, label: string, has_vendors: bool}>,
     *     zones: list<array{id: int, name: string, vendor_counts: array<string, int>}>,
     *     vendors: list<array{id: int, name: string, vendor_type: string|null, service: string|null, zone_id: int|null}>,
     *     vendor_counts: array<string, int>
     * }
     */
    public function filterOptions(): array
    {
        $serviceByVendorType = array_flip(ReportFilters::SERVICE_VENDOR_TYPES);
        $vendorServices = array_keys(ReportFilters::SERVICE_VENDOR_TYPES);

        $vendors = DB::table('vendors')
            ->orderBy('business_name')
            ->orderBy('id')
            ->get(['id', 'business_name', 'vendor_type', 'zone_id'])
            ->map(fn (object $vendor) => [
                'id' => (int) $vendor->id,
                'name' => (string) $vendor->business_name,
                'vendor_type' => $vendor->vendor_type,
                'service' => $serviceByVendorType[$vendor->vendor_type] ?? null,
                'zone_id' => $vendor->zone_id !== null ? (int) $vendor->zone_id : null,
            ])
            ->all();

        $emptyCounts = array_fill_keys($vendorServices, 0);
        $totals = $emptyCounts;
        $byZone = [];
        foreach ($vendors as $vendor) {
            if ($vendor['service'] === null) {
                continue;
            }
            $totals[$vendor['service']]++;
            if ($vendor['zone_id'] !== null) {
                $byZone[$vendor['zone_id']] ??= $emptyCounts;
                $byZone[$vendor['zone_id']][$vendor['service']]++;
            }
        }

        return [
            'services' => array_map(fn (string $service) => [
                'key' => $service,
                'label' => self::SERVICE_LABELS[$service],
                'has_vendors' => isset(ReportFilters::SERVICE_VENDOR_TYPES[$service]),
            ], ReportFilters::SERVICES),
            'zones' => DB::table('zones')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (object $zone) => [
                    'id' => (int) $zone->id,
                    'name' => (string) $zone->name,
                    'vendor_counts' => $byZone[(int) $zone->id] ?? $emptyCounts,
                ])
                ->all(),
            'vendors' => $vendors,
            'vendor_counts' => $totals,
        ];
    }

    /**
     * Vendor penalties charged in the range (by the day they were charged):
     * applied count and amount net of waivers, waived figures, by reason.
     *
     * @return array{total_count: int, total_amount: float, waived_count: int, waived_amount: float, by_reason: list<array<string, mixed>>}
     */
    public function penalties(ReportFilters $filters): array
    {
        return app(VendorPenaltyService::class)->summarize($this->filteredPenalties($filters));
    }

    /**
     * One row per service, vendor, zone or day, each carrying every metric.
     *
     * @return list<array<string, mixed>>
     */
    public function breakdown(ReportFilters $filters, string $dimension): array
    {
        return match ($dimension) {
            'service' => $this->serviceRows($filters),
            'vendor' => $this->vendorRows($filters),
            'zone' => $this->zoneRows($filters),
            'day' => array_map(
                fn (array $row) => array_diff_key($row, ['gmv_by_service' => true]),
                $this->series($filters),
            ),
            default => throw new \InvalidArgumentException("Unknown report dimension [{$dimension}]."),
        };
    }

    /**
     * Daily rows for the whole range (days without activity are zero), with
     * GMV split by service for the stacked chart.
     *
     * @return list<array<string, mixed>>
     */
    public function series(ReportFilters $filters): array
    {
        $aggregates = $this->aggregate(
            $filters,
            orderKeys: ['DATE(orders.created_at)', 'orders.order_type'],
            rideKeys: ['DATE(rides.created_at)'],
            rideSuffix: 'ride',
        );

        $days = [];
        foreach ($aggregates as $key => $metrics) {
            [$day, $service] = array_pad(explode('|', $key), 2, '');
            $day = substr($day, 0, 10);
            $days[$day] ??= ['metrics' => $this->emptyMetrics(), 'gmv_by_service' => []];
            $days[$day]['metrics'] = $this->addMetrics($days[$day]['metrics'], $metrics);
            $days[$day]['gmv_by_service'][$service] = round(($days[$day]['gmv_by_service'][$service] ?? 0) + $metrics['gmv'], 2);
        }

        $rows = [];
        for ($day = $filters->from->startOfDay(); $day->lte($filters->to); $day = $day->addDay()) {
            $date = $day->toDateString();
            $entry = $days[$date] ?? ['metrics' => $this->emptyMetrics(), 'gmv_by_service' => []];
            $rows[] = ['key' => $date, 'label' => $date, 'date' => $date]
                + $this->roundMetrics($entry['metrics'])
                + ['gmv_by_service' => [
                    'food' => (float) ($entry['gmv_by_service']['food'] ?? 0),
                    'grocery' => (float) ($entry['gmv_by_service']['grocery'] ?? 0),
                    'ride' => (float) ($entry['gmv_by_service']['ride'] ?? 0),
                ]];
        }

        return $rows;
    }

    /**
     * CSV rows (header first, then data, then a totals row for aggregate
     * reports). Transaction rows are read in id-ordered chunks so an export of
     * any size streams with constant memory.
     *
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function exportRows(ReportFilters $filters, string $type): \Generator
    {
        if ($type === 'transactions') {
            yield from $this->transactionRows($filters);

            return;
        }

        if ($type === 'penalties') {
            yield from $this->penaltyRows($filters);

            return;
        }

        $metricHeaders = ['Orders/Rides', 'Completed', 'Cancelled', 'GMV', 'Commission', 'Refunds', 'Delivery fees', 'Ride fares', 'Partner earnings', 'Driver earnings'];
        $leading = match ($type) {
            'day' => ['Date'],
            'service' => ['Service'],
            'vendor' => ['Vendor ID', 'Vendor', 'Vendor type'],
            'zone' => ['Zone ID', 'Zone'],
            default => throw new \InvalidArgumentException("Unknown report export [{$type}]."),
        };

        yield array_merge($leading, $metricHeaders);

        $rows = $this->breakdown($filters, $type);
        foreach ($rows as $row) {
            $first = match ($type) {
                'day' => [$row['date']],
                'service' => [$row['label']],
                'vendor' => [$row['vendor_id'], $row['label'], $row['vendor_type']],
                'zone' => [$row['zone_id'], $row['label']],
            };

            yield array_merge($first, $this->metricCells($row));
        }

        $totals = $this->sumRows($rows);
        yield array_merge(['TOTAL'], array_fill(0, count($leading) - 1, ''), $this->metricCells($totals));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serviceRows(ReportFilters $filters): array
    {
        $aggregates = $this->aggregate($filters, orderKeys: ['orders.order_type'], rideKeys: [], rideSuffix: 'ride');

        $services = $filters->service !== null ? [$filters->service] : ReportFilters::SERVICES;
        if ($filters->vendorId !== null) {
            $services = array_values(array_diff($services, ['ride']));
        }

        return array_map(fn (string $service) => [
            'key' => $service,
            'label' => self::SERVICE_LABELS[$service],
            'service' => $service,
        ] + $this->roundMetrics($aggregates[$service] ?? $this->emptyMetrics()), $services);
    }

    /**
     * Vendors that had at least one order in range, highest GMV first.
     * Rides have no vendor, so they never appear here.
     *
     * @return list<array<string, mixed>>
     */
    private function vendorRows(ReportFilters $filters): array
    {
        $aggregates = $this->aggregate($filters, orderKeys: ['orders.vendor_id'], rideKeys: null);

        $ids = array_filter(array_map('intval', array_keys($aggregates)));
        $vendors = DB::table('vendors')->whereIn('id', $ids)->get(['id', 'business_name', 'vendor_type'])->keyBy('id');

        $rows = [];
        foreach ($aggregates as $key => $metrics) {
            $vendor = $key !== '' ? $vendors->get((int) $key) : null;
            $rows[] = [
                'key' => $key === '' ? 'none' : (string) $key,
                'label' => $vendor->business_name ?? ($key === '' ? 'No vendor' : "Vendor #{$key}"),
                'vendor_id' => $key === '' ? null : (int) $key,
                'vendor_type' => $vendor->vendor_type ?? null,
            ] + $this->roundMetrics($metrics);
        }

        return $this->sortByGmv($rows);
    }

    /**
     * Orders are placed in their vendor's zone (falling back to the pickup
     * zone); rides in their pickup zone. Unzoned activity is grouped under
     * "Unassigned".
     *
     * @return list<array<string, mixed>>
     */
    private function zoneRows(ReportFilters $filters): array
    {
        $aggregates = $this->aggregate($filters, orderKeys: [self::ORDER_ZONE_SQL], rideKeys: ['rides.pickup_zone_id']);

        $ids = array_filter(array_map('intval', array_keys($aggregates)));
        $zones = DB::table('zones')->whereIn('id', $ids)->pluck('name', 'id');

        $rows = [];
        foreach ($aggregates as $key => $metrics) {
            $rows[] = [
                'key' => $key === '' ? 'unassigned' : (string) $key,
                'label' => $key === '' ? 'Unassigned' : (string) ($zones[(int) $key] ?? "Zone #{$key}"),
                'zone_id' => $key === '' ? null : (int) $key,
            ] + $this->roundMetrics($metrics);
        }

        return $this->sortByGmv($rows);
    }

    /**
     * Run the grouped order and ride queries and merge them by key.
     *
     * @param  list<string>  $orderKeys  SQL expressions orders are grouped by
     * @param  list<string>|null  $rideKeys  SQL expressions rides are grouped by; null leaves rides out
     * @param  string|null  $rideSuffix  constant key part appended to every ride group (e.g. "ride")
     * @return array<string, array<string, float>>
     */
    private function aggregate(ReportFilters $filters, array $orderKeys, ?array $rideKeys, ?string $rideSuffix = null): array
    {
        $result = [];

        if ($filters->includesOrders()) {
            foreach ($this->orderAggregateQuery($filters, $orderKeys)->get() as $row) {
                $key = $this->rowKey($row, count($orderKeys));
                $result[$key] = $this->addMetrics($result[$key] ?? $this->emptyMetrics(), $this->rowMetrics($row));
            }
        }

        if ($rideKeys !== null && $filters->includesRides()) {
            foreach ($this->rideAggregateQuery($filters, $rideKeys)->get() as $row) {
                $parts = $rideKeys === [] ? [] : [$this->rowKey($row, count($rideKeys))];
                if ($rideSuffix !== null) {
                    $parts[] = $rideSuffix;
                }
                $key = implode('|', $parts);
                $result[$key] = $this->addMetrics($result[$key] ?? $this->emptyMetrics(), $this->rowMetrics($row));
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $keys
     */
    private function orderAggregateQuery(ReportFilters $filters, array $keys): Builder
    {
        $query = $this->ordersWithMoney($filters);

        foreach ($keys as $index => $expression) {
            $query->selectRaw("{$expression} as k{$index}")->groupByRaw($expression);
        }

        $counted = self::COUNTED_ORDER_SQL;

        return $query
            ->selectRaw('COUNT(*) as orders')
            ->selectRaw('SUM(CASE WHEN '.self::COMPLETED_ORDER_SQL.' THEN 1 ELSE 0 END) as completed')
            ->selectRaw('SUM(CASE WHEN '.self::CANCELLED_ORDER_SQL.' THEN 1 ELSE 0 END) as cancelled')
            ->selectRaw("SUM(CASE WHEN {$counted} THEN orders.total_amount ELSE 0 END) as gmv")
            ->selectRaw('SUM(COALESCE(report_commissions.amount, 0)) as commission')
            ->selectRaw('SUM(COALESCE(report_refunds.amount, 0)) as refunds')
            ->selectRaw("SUM(CASE WHEN {$counted} THEN orders.delivery_fee ELSE 0 END) as delivery_fees")
            ->selectRaw('0 as ride_fares')
            ->selectRaw('SUM(COALESCE(report_earnings.amount, 0)) as partner_earnings')
            ->selectRaw('0 as driver_earnings');
    }

    /**
     * @param  list<string>  $keys
     */
    private function rideAggregateQuery(ReportFilters $filters, array $keys): Builder
    {
        $query = $this->ridesWithMoney($filters);

        foreach ($keys as $index => $expression) {
            $query->selectRaw("{$expression} as k{$index}")->groupByRaw($expression);
        }

        $fare = 'SUM(CASE WHEN '.self::COMPLETED_RIDE_SQL.' THEN '.self::RIDE_FARE_SQL.' ELSE 0 END)';

        return $query
            ->selectRaw('COUNT(*) as orders')
            ->selectRaw('SUM(CASE WHEN '.self::COMPLETED_RIDE_SQL.' THEN 1 ELSE 0 END) as completed')
            ->selectRaw('SUM(CASE WHEN '.self::CANCELLED_RIDE_SQL.' THEN 1 ELSE 0 END) as cancelled')
            ->selectRaw("{$fare} as gmv")
            ->selectRaw('SUM(COALESCE(report_commissions.amount, 0)) as commission')
            ->selectRaw('SUM(COALESCE(report_refunds.amount, 0)) as refunds')
            ->selectRaw('0 as delivery_fees')
            ->selectRaw("{$fare} as ride_fares")
            ->selectRaw('0 as partner_earnings')
            ->selectRaw('SUM(COALESCE(report_earnings.amount, 0)) as driver_earnings');
    }

    /**
     * Filtered orders joined (one row per order) to their commission, refund
     * and partner-earning totals.
     */
    private function ordersWithMoney(ReportFilters $filters): Builder
    {
        $orderIds = $this->filteredOrders($filters)->select('orders.id');

        $commissions = DB::table('commissions')
            ->selectRaw('source_id, SUM('.Commission::netAmountSql().') as amount')
            ->where('source_type', 'order')
            ->whereRaw("LOWER(status) <> 'reversed'")
            ->whereIn('source_id', $orderIds)
            ->groupBy('source_id');

        $refunds = DB::table('refunds')
            ->selectRaw('refundable_id, SUM(amount) as amount')
            ->whereIn('refundable_type', $this->morphTypes(new Order))
            ->whereRaw("UPPER(status) = 'COMPLETED'")
            ->whereIn('refundable_id', $this->filteredOrders($filters)->select('orders.id'))
            ->groupBy('refundable_id');

        $earnings = DB::table('delivery_partner_earnings')
            ->selectRaw('order_id, SUM(amount) as amount')
            ->whereRaw("LOWER(status) <> 'reversed'")
            ->whereIn('order_id', $this->filteredOrders($filters)->select('orders.id'))
            ->groupBy('order_id');

        return $this->filteredOrders($filters)
            ->leftJoinSub($commissions, 'report_commissions', 'report_commissions.source_id', '=', 'orders.id')
            ->leftJoinSub($refunds, 'report_refunds', 'report_refunds.refundable_id', '=', 'orders.id')
            ->leftJoinSub($earnings, 'report_earnings', 'report_earnings.order_id', '=', 'orders.id');
    }

    /**
     * Filtered rides joined (one row per ride) to their commission, refund
     * and driver-earning totals.
     */
    private function ridesWithMoney(ReportFilters $filters): Builder
    {
        $commissions = DB::table('commissions')
            ->selectRaw('source_id, SUM('.Commission::netAmountSql().') as amount')
            ->where('source_type', 'ride')
            ->whereRaw("LOWER(status) <> 'reversed'")
            ->whereIn('source_id', $this->filteredRides($filters)->select('rides.id'))
            ->groupBy('source_id');

        $refunds = DB::table('refunds')
            ->selectRaw('refundable_id, SUM(amount) as amount')
            ->whereIn('refundable_type', $this->morphTypes(new Ride))
            ->whereRaw("UPPER(status) = 'COMPLETED'")
            ->whereIn('refundable_id', $this->filteredRides($filters)->select('rides.id'))
            ->groupBy('refundable_id');

        $earnings = DB::table('driver_earnings')
            ->selectRaw('ride_id, SUM(earning_amount) as amount')
            ->whereRaw("LOWER(status) <> 'reversed'")
            ->whereIn('ride_id', $this->filteredRides($filters)->select('rides.id'))
            ->groupBy('ride_id');

        return $this->filteredRides($filters)
            ->leftJoinSub($commissions, 'report_commissions', 'report_commissions.source_id', '=', 'rides.id')
            ->leftJoinSub($refunds, 'report_refunds', 'report_refunds.refundable_id', '=', 'rides.id')
            ->leftJoinSub($earnings, 'report_earnings', 'report_earnings.ride_id', '=', 'rides.id');
    }

    private function filteredOrders(ReportFilters $filters): Builder
    {
        return DB::table('orders')
            ->leftJoin('vendors as report_vendors', 'report_vendors.id', '=', 'orders.vendor_id')
            ->whereNull('orders.deleted_at')
            ->whereBetween('orders.created_at', [$filters->from, $filters->to])
            ->when($filters->service === 'food' || $filters->service === 'grocery', fn (Builder $q) => $q->where('orders.order_type', $filters->service))
            ->when($filters->vendorId !== null, fn (Builder $q) => $q->where('orders.vendor_id', $filters->vendorId))
            ->when($filters->zoneId !== null, fn (Builder $q) => $q->whereRaw(self::ORDER_ZONE_SQL.' = ?', [$filters->zoneId]));
    }

    private function filteredRides(ReportFilters $filters): Builder
    {
        return DB::table('rides')
            ->whereBetween('rides.created_at', [$filters->from, $filters->to])
            ->when($filters->zoneId !== null, fn (Builder $q) => $q->where('rides.pickup_zone_id', $filters->zoneId));
    }

    /**
     * Per-order and per-ride CSV rows.
     *
     * @return \Generator<int, list<string|int|float|null>>
     */
    private function transactionRows(ReportFilters $filters): \Generator
    {
        yield [
            'Service', 'Reference', 'Placed at', 'Status', 'Payment status', 'Payment method', 'Vendor', 'Zone',
            'Order value', 'GMV', 'Delivery fee', 'Ride fare', 'Commission', 'Refunds', 'Partner earning', 'Driver earning',
        ];

        if ($filters->includesOrders()) {
            $counted = self::COUNTED_ORDER_SQL;
            $orders = $this->ordersWithMoney($filters)
                ->leftJoin('zones as report_zones', fn (JoinClause $join) => $join->on(DB::raw(self::ORDER_ZONE_SQL), '=', 'report_zones.id'))
                ->select([
                    'orders.id', 'orders.order_number', 'orders.order_type', 'orders.created_at', 'orders.status',
                    'orders.payment_status', 'orders.payment_method', 'orders.total_amount', 'orders.delivery_fee',
                    'report_vendors.business_name as vendor_name', 'report_zones.name as zone_name',
                    'report_commissions.amount as commission', 'report_refunds.amount as refunds',
                    'report_earnings.amount as partner_earning',
                ])
                ->selectRaw("CASE WHEN {$counted} THEN 1 ELSE 0 END as is_counted");

            foreach ($orders->lazyById(1000, 'orders.id', 'id') as $order) {
                $counts = (int) $order->is_counted === 1;
                yield [
                    self::SERVICE_LABELS[$order->order_type] ?? (string) $order->order_type,
                    $order->order_number,
                    (string) $order->created_at,
                    $order->status,
                    $order->payment_status,
                    $order->payment_method,
                    $order->vendor_name,
                    $order->zone_name ?? 'Unassigned',
                    $this->money($order->total_amount),
                    $this->money($counts ? $order->total_amount : 0),
                    $this->money($counts ? $order->delivery_fee : 0),
                    $this->money(0),
                    $this->money($order->commission),
                    $this->money($order->refunds),
                    $this->money($order->partner_earning),
                    $this->money(0),
                ];
            }
        }

        if ($filters->includesRides()) {
            $completed = self::COMPLETED_RIDE_SQL;
            $rides = $this->ridesWithMoney($filters)
                ->leftJoin('zones as report_zones', 'report_zones.id', '=', 'rides.pickup_zone_id')
                ->select([
                    'rides.id', 'rides.ride_number', 'rides.created_at', 'rides.status', 'rides.payment_status',
                    'rides.payment_method', 'report_zones.name as zone_name',
                    'report_commissions.amount as commission', 'report_refunds.amount as refunds',
                    'report_earnings.amount as driver_earning',
                ])
                ->selectRaw(self::RIDE_FARE_SQL.' as fare')
                ->selectRaw("CASE WHEN {$completed} THEN 1 ELSE 0 END as is_completed");

            foreach ($rides->lazyById(1000, 'rides.id', 'id') as $ride) {
                $fare = (int) $ride->is_completed === 1 ? $ride->fare : 0;
                yield [
                    self::SERVICE_LABELS['ride'],
                    $ride->ride_number,
                    (string) $ride->created_at,
                    $ride->status,
                    $ride->payment_status,
                    $ride->payment_method,
                    null,
                    $ride->zone_name ?? 'Unassigned',
                    $this->money($ride->fare),
                    $this->money($fare),
                    $this->money(0),
                    $this->money($fare),
                    $this->money($ride->commission),
                    $this->money($ride->refunds),
                    $this->money(0),
                    $this->money($ride->driver_earning),
                ];
            }
        }
    }

    /**
     * Class names a refund row may use for this model (the morph alias when
     * one is registered, and the full class name written by older code).
     *
     * @return list<string>
     */
    private function morphTypes(Order|Ride $model): array
    {
        return array_values(array_unique([$model->getMorphClass(), $model::class]));
    }

    private function rowKey(object $row, int $parts): string
    {
        $values = [];
        for ($index = 0; $index < $parts; $index++) {
            $value = $row->{"k{$index}"} ?? null;
            $values[] = $value === null ? '' : (string) $value;
        }

        return implode('|', $values);
    }

    /**
     * @return array<string, float>
     */
    private function rowMetrics(object $row): array
    {
        $metrics = [];
        foreach (self::METRICS as $metric) {
            $metrics[$metric] = (float) ($row->{$metric} ?? 0);
        }

        return $metrics;
    }

    /**
     * @return array<string, float>
     */
    private function emptyMetrics(): array
    {
        return array_fill_keys(self::METRICS, 0.0);
    }

    /**
     * @param  array<string, float>  $left
     * @param  array<string, float>  $right
     * @return array<string, float>
     */
    private function addMetrics(array $left, array $right): array
    {
        foreach (self::METRICS as $metric) {
            $left[$metric] = ($left[$metric] ?? 0) + ($right[$metric] ?? 0);
        }

        return $left;
    }

    /**
     * @param  array<string, float>  $metrics
     * @return array<string, int|float>
     */
    private function roundMetrics(array $metrics): array
    {
        $rounded = [];
        foreach (self::METRICS as $metric) {
            $value = (float) ($metrics[$metric] ?? 0);
            $rounded[$metric] = in_array($metric, self::COUNT_METRICS, true) ? (int) round($value) : round($value, 2);
        }

        return $rounded;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int|float>
     */
    private function sumRows(array $rows): array
    {
        $totals = $this->emptyMetrics();
        foreach ($rows as $row) {
            $totals = $this->addMetrics($totals, array_map('floatval', array_intersect_key($row, $totals)));
        }

        return $this->roundMetrics($totals);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortByGmv(array $rows): array
    {
        usort($rows, function (array $a, array $b): int {
            $aUnassigned = in_array($a['key'], ['none', 'unassigned'], true);
            $bUnassigned = in_array($b['key'], ['none', 'unassigned'], true);

            return [$aUnassigned, -$a['gmv'], -$a['orders'], $a['label']] <=> [$bUnassigned, -$b['gmv'], -$b['orders'], $b['label']];
        });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<int|string>
     */
    private function metricCells(array $row): array
    {
        return array_map(
            fn (string $metric) => in_array($metric, self::COUNT_METRICS, true) ? (int) $row[$metric] : $this->money($row[$metric]),
            self::METRICS,
        );
    }

    private function money(mixed $value): string
    {
        return number_format((float) ($value ?? 0), 2, '.', '');
    }

    /**
     * Penalties in range, honouring the vendor, service and zone filters.
     * Rides carry no penalties, so a ride-only report has none.
     *
     * @return EloquentBuilder<VendorPenalty>
     */
    private function filteredPenalties(ReportFilters $filters): EloquentBuilder
    {
        return VendorPenalty::query()
            ->whereBetween('vendor_penalties.created_at', [$filters->from, $filters->to])
            ->when($filters->vendorId !== null, fn ($q) => $q->where('vendor_penalties.vendor_id', $filters->vendorId))
            ->when($filters->service === 'ride', fn ($q) => $q->whereRaw('1 = 0'))
            ->when(in_array($filters->service, ['food', 'grocery'], true), fn ($q) => $q->where('vendor_penalties.service', $filters->service))
            ->when($filters->zoneId !== null, fn ($q) => $q->whereHas('vendor', fn ($v) => $v->where('zone_id', $filters->zoneId)));
    }

    /**
     * Penalty CSV: one row per penalty, then the totals by reason.
     *
     * @return \Generator<int, list<string|int|float|null>>
     */
    private function penaltyRows(ReportFilters $filters): \Generator
    {
        yield ['Penalty', 'Charged at', 'Vendor ID', 'Vendor', 'Order', 'Service', 'Reason', 'Source', 'Status', 'Amount', 'Waived reason'];

        $penalties = $this->filteredPenalties($filters)->with(['vendor:id,business_name', 'order:id,order_number']);

        foreach ($penalties->lazyById(1000) as $penalty) {
            yield [
                $penalty->penalty_number,
                (string) $penalty->created_at,
                $penalty->vendor_id,
                $penalty->vendor?->business_name,
                $penalty->order?->order_number,
                $penalty->service,
                VendorPenaltyRule::REASON_LABELS[$penalty->reason] ?? $penalty->reason,
                $penalty->source,
                $penalty->status,
                $this->money($penalty->amount),
                $penalty->waived_reason,
            ];
        }

        $summary = $this->penalties($filters);

        yield [];
        yield ['Reason', 'Applied count', 'Applied amount', 'Waived count', 'Waived amount'];

        foreach ($summary['by_reason'] as $row) {
            yield [$row['label'], $row['count'], $this->money($row['amount']), $row['waived_count'], $this->money($row['waived_amount'])];
        }

        yield ['TOTAL', $summary['total_count'], $this->money($summary['total_amount']), $summary['waived_count'], $this->money($summary['waived_amount'])];
    }
}
