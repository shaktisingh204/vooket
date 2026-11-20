<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Commission;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\SosIncident;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Tracking\LiveEtaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends BaseController
{
    public function index(Request $request)
    {
        $days = min(max((int) $request->query('days', 7), 1), 30);

        $counts = [
            // Customers only: vendors, drivers, partners and staff are counted separately.
            'total_users' => User::where('user_type', 'customer')->count(),
            'active_users' => User::where('user_type', 'customer')->where('is_active', true)->whereNull('banned_at')->count(),
            'total_vendors' => Vendor::count(),
            'pending_vendors' => Vendor::where('status', 'pending')->count(),
            'suspended_vendors' => Vendor::where('status', 'suspended')->count(),
            'total_restaurants' => Restaurant::count(),
            // Grocery stores only: dark stores also carry a Store row (flagged
            // is_dark_store) but are counted on their own tile below.
            'total_stores' => Schema::hasColumn('stores', 'is_dark_store')
                ? Store::where(fn ($q) => $q->where('is_dark_store', false)->orWhereNull('is_dark_store'))->count()
                : Store::count(),
            'total_dark_stores' => Vendor::where('is_dark_store', true)->count(),
            'active_dark_stores' => Vendor::where('is_dark_store', true)->where('is_active', true)->count(),
            'total_products' => Product::count(),
            'total_orders' => Order::count(),
            'total_drivers' => Driver::count(),
            'total_delivery_partners' => DeliveryPartner::count(),
            'total_rides' => Ride::count(),
            'today_rides' => Ride::whereDate('created_at', today())->count(),
            'today_orders' => Order::whereDate('created_at', today())->count(),
            // Gross order value is the money customers paid, NOT platform
            // revenue. Platform revenue is the commission the platform keeps.
            // Cancelled, rejected, failed and fully refunded orders and
            // failed payments are not counted.
            'today_gross_order_value' => (float) Order::whereDate('created_at', today())->whereRaw(self::COUNTED_ORDER_SQL)->sum('total_amount'),
            'total_gross_order_value' => (float) Order::whereRaw(self::COUNTED_ORDER_SQL)->sum('total_amount'),
            // Ride fare value: fares of completed rides not refunded.
            'today_ride_fare_value' => (float) Ride::whereDate('created_at', today())->whereRaw(self::COUNTED_RIDE_SQL)->sum(DB::raw(self::RIDE_FARE_SQL)),
            'total_ride_fare_value' => (float) Ride::whereRaw(self::COUNTED_RIDE_SQL)->sum(DB::raw(self::RIDE_FARE_SQL)),
            'today_platform_revenue' => $this->platformRevenue(today()),
            'total_platform_revenue' => $this->platformRevenue(),
            'delivered_orders' => Order::whereIn('status', ['DELIVERED', 'delivered'])->count(),
        ];
        $counts['today_gross_value'] = round($counts['today_gross_order_value'] + $counts['today_ride_fare_value'], 2);
        $counts['total_gross_value'] = round($counts['total_gross_order_value'] + $counts['total_ride_fare_value'], 2);

        // One grouped query per metric instead of 3 queries per day.
        $since = today()->subDays($days - 1);
        $ordersByDay = Order::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, count(*) as orders')
            ->selectRaw('SUM(CASE WHEN '.self::COUNTED_ORDER_SQL.' THEN total_amount ELSE 0 END) as gross')
            ->groupBy('day')
            ->get()
            ->keyBy('day');
        $ridesByDay = Ride::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, count(*) as rides')
            ->selectRaw('SUM(CASE WHEN '.self::COUNTED_RIDE_SQL.' THEN '.self::RIDE_FARE_SQL.' ELSE 0 END) as fares')
            ->groupBy('day')
            ->get()
            ->keyBy('day');
        $commissionByDay = Commission::query()
            ->where('status', '!=', 'reversed')
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, SUM('.Commission::netAmountSql().') as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = today()->subDays($i)->toDateString();
            $series[] = [
                'date' => $date,
                'orders' => (int) ($ordersByDay[$date]->orders ?? 0),
                'gross_order_value' => (float) ($ordersByDay[$date]->gross ?? 0),
                'rides' => (int) ($ridesByDay[$date]->rides ?? 0),
                'ride_fare_value' => (float) ($ridesByDay[$date]->fares ?? 0),
                'commission' => (float) ($commissionByDay[$date] ?? 0),
            ];
        }

        $statusDistribution = Order::select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->orderByDesc('total')
            ->get();

        $recentOrders = Order::with(['user:id,name,email,phone', 'vendor:id,business_name,vendor_type'])
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn ($o) => $this->orderShape($o));

        $topVendors = Vendor::withCount(['orders' => fn ($q) => $q->whereNotIn('status', ['CANCELLED', 'cancelled'])])
            ->withSum(['orders' => fn ($q) => $q->whereRaw(self::COUNTED_ORDER_SQL)], 'total_amount')
            ->orderByDesc('orders_sum_total_amount')
            ->limit(5)
            ->get();

        $commissionByVendor = Commission::whereIn('vendor_id', $topVendors->pluck('id'))
            ->where('status', '!=', 'reversed')
            ->selectRaw('vendor_id, SUM('.Commission::netAmountSql().') as total')
            ->groupBy('vendor_id')
            ->pluck('total', 'vendor_id');

        $topVendors = $topVendors->map(fn ($v) => [
            'id' => $v->id,
            'business_name' => $v->business_name,
            'vendor_type' => $v->vendor_type,
            'status' => $v->status,
            'orders_count' => (int) $v->orders_count,
            'gross_order_value' => (float) $v->orders_sum_total_amount,
            'commission' => (float) ($commissionByVendor[$v->id] ?? 0),
        ]);

        $serviceSplit = [
            'food' => Order::where('order_type', 'food')->count(),
            'grocery' => Order::where('order_type', 'grocery')->count(),
            'ride' => Ride::count(),
        ];

        $pendingIssues = [
            'pending_vendors' => $counts['pending_vendors'],
            'pending_drivers' => Driver::where('status', 'pending')->count(),
            'pending_delivery_partners' => DeliveryPartner::where('status', 'pending')->count(),
            'open_sos' => SosIncident::whereIn('status', [SosIncident::STATUS_OPEN, SosIncident::STATUS_ACKNOWLEDGED])->count(),
            'open_support_tickets' => SupportTicket::whereIn('status', ['open', 'pending', 'escalated'])->count(),
            'pending_refunds' => Refund::whereIn('status', ['REQUESTED', 'APPROVED', 'PROCESSING'])->count(),
            'failed_payments_today' => Payment::where('status', 'FAILED')->whereDate('created_at', today())->count(),
        ];

        return $this->success([
            'counts' => $counts,
            'revenue_series' => $series,
            'order_status_distribution' => $statusDistribution,
            'recent_orders' => $recentOrders,
            'top_vendors' => $topVendors,
            'service_split' => $serviceSplit,
            'pending_issues' => $pendingIssues,
        ]);
    }

    /**
     * Orders that count toward gross order value: not cancelled, rejected,
     * failed or fully refunded, and whose payment did not fail or get
     * fully refunded. Case-insensitive because legacy rows use lowercase.
     */
    private const COUNTED_ORDER_SQL = "UPPER(COALESCE(orders.status, '')) NOT IN ('CANCELLED', 'REJECTED', 'FAILED', 'REFUNDED') AND UPPER(COALESCE(orders.payment_status, '')) NOT IN ('FAILED', 'REFUNDED')";

    /** Rides that count toward ride fare value: completed and not refunded. */
    private const COUNTED_RIDE_SQL = "UPPER(COALESCE(rides.status, '')) IN ('COMPLETED', 'TRIP_COMPLETED') AND UPPER(COALESCE(rides.payment_status, '')) <> 'REFUNDED'";

    /** The fare a ride is worth: the final fare, else the estimate. */
    private const RIDE_FARE_SQL = 'COALESCE(rides.final_fare, rides.estimated_fare, 0)';

    /** Order statuses that are finished and no longer on the live board. */
    private const TERMINAL_ORDER_STATUSES = ['DELIVERED', 'CANCELLED', 'REFUNDED', 'FAILED', 'REJECTED', 'COMPLETED'];

    /**
     * Live operations snapshot polled by the admin dashboard when the
     * realtime (Reverb) connection is unavailable.
     */
    public function live(LiveEtaService $eta): JsonResponse
    {
        $activeOrders = Order::query()->whereNotIn(DB::raw('UPPER(status)'), self::TERMINAL_ORDER_STATUSES);
        $activeRides = Ride::query()->whereIn('status', RideManagementController::ACTIVE_STATUSES);

        $orders = (clone $activeOrders)
            ->with(['user:id,name,phone', 'vendor:id,business_name,vendor_type', 'deliveryPartner'])
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (Order $o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                'order_type' => $o->order_type,
                'status' => strtoupper((string) $o->status),
                'total_amount' => (float) $o->total_amount,
                'created_at' => $o->created_at?->toISOString(),
                'updated_at' => $o->updated_at?->toISOString(),
                'user' => $o->user ? ['id' => $o->user->id, 'name' => $o->user->name] : null,
                'vendor' => $o->vendor ? ['id' => $o->vendor->id, 'business_name' => $o->vendor->business_name] : null,
                // Same server ETA the customer's tracking screen shows.
                'live_eta' => $eta->forOrder($o),
            ]);

        $rides = (clone $activeRides)
            ->with(['user:id,name,phone', 'driver.user:id,name,phone', 'vehicleType:id,name'])
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (Ride $r) => [
                'id' => $r->id,
                'ride_number' => $r->ride_number,
                'status' => $r->status,
                'estimated_fare' => (float) $r->estimated_fare,
                'pickup_address' => $r->pickup_address,
                'destination_address' => $r->destination_address,
                'vehicle_type' => $r->vehicleType?->name,
                'created_at' => $r->created_at?->toISOString(),
                'updated_at' => $r->updated_at?->toISOString(),
                'user' => $r->user ? ['id' => $r->user->id, 'name' => $r->user->name] : null,
                'driver' => $r->driver ? ['id' => $r->driver->id, 'name' => $r->driver->user?->name] : null,
                'live_eta' => $eta->forRide($r),
            ]);

        return $this->success([
            'active_orders' => (clone $activeOrders)->count(),
            'active_rides' => (clone $activeRides)->count(),
            'online_partners' => DeliveryPartner::where('is_online', true)->count(),
            'online_drivers' => Driver::where('is_online', true)->count(),
            'orders' => $orders,
            'rides' => $rides,
            'generated_at' => now()->toISOString(),
        ]);
    }

    /**
     * Platform revenue = commission the platform actually earns from vendor
     * and driver commissions, net of the reversal entries refunds booked
     * against them (fully reversed commissions contribute nothing).
     * This is the figure that may legitimately be labelled "revenue".
     */
    private function platformRevenue(?\DateTimeInterface $onDate = null): float
    {
        $query = Commission::where('status', '!=', 'reversed');

        if ($onDate !== null) {
            $query->whereDate('created_at', $onDate);
        }

        return (float) $query->sum(DB::raw(Commission::netAmountSql()));
    }

    protected function orderShape(Order $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'order_type' => $o->order_type,
            'status' => $o->status,
            'payment_status' => $o->payment_status,
            'total_amount' => (float) $o->total_amount,
            'created_at' => $o->created_at,
            'user' => $o->user ? ['id' => $o->user->id, 'name' => $o->user->name, 'email' => $o->user->email, 'phone' => $o->user->phone] : null,
            'vendor' => $o->vendor ? ['id' => $o->vendor->id, 'business_name' => $o->vendor->business_name, 'vendor_type' => $o->vendor->vendor_type] : null,
        ];
    }
}
