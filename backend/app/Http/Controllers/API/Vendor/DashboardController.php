<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends BaseController
{
    public function index(Request $request)
    {
        $vendor = $request->user()->vendor;

        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $days = min(max((int) $request->query('days', 7), 1), 30);

        $counts = [
            'vendor' => [
                'id' => $vendor->id,
                'business_name' => $vendor->business_name,
                'vendor_type' => $vendor->vendor_type,
                'status' => $vendor->status,
                'commission_rate' => (float) $vendor->commission_rate,
                'is_active' => $vendor->is_active,
                'rating' => $this->vendorRating($vendor),
            ],
            'total_orders' => Order::where('vendor_id', $vendor->id)->count(),
            'today_orders' => Order::where('vendor_id', $vendor->id)->whereDate('created_at', today())->count(),
            'pending_orders' => Order::where('vendor_id', $vendor->id)->visibleToVendor()->whereIn('status', ['PENDING', 'pending', 'PLACED', 'placed'])->count(),
            'active_orders' => $this->vendorOrders($vendor->id)->whereIn('status', self::caseless(self::ACTIVE_STATUSES))->count(),
            ...$this->preparationCounts($vendor->id),
            'low_stock' => $this->lowStockCount($vendor->id),
            'delivered_orders' => Order::where('vendor_id', $vendor->id)->whereIn('status', ['DELIVERED', 'delivered'])->count(),
            'cancelled_orders' => Order::where('vendor_id', $vendor->id)->whereIn('status', ['CANCELLED', 'cancelled'])->count(),
            'today_revenue' => $this->netEarnings($vendor->id, today()),
            'total_revenue' => $this->netEarnings($vendor->id),
            'total_products' => Product::where('vendor_id', $vendor->id)->count(),
            'active_products' => Product::where('vendor_id', $vendor->id)->where('is_active', true)->count(),
            'out_of_stock' => Product::where('vendor_id', $vendor->id)->where('is_active', true)->where('in_stock', false)->count(),
            'stores_count' => $vendor->stores()->count(),
            'restaurants_count' => $vendor->restaurants()->count(),
        ];

        $revenueSeries = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = today()->subDays($i);
            $revenueSeries[] = [
                'date' => $date->toDateString(),
                'orders' => Order::where('vendor_id', $vendor->id)->whereDate('created_at', $date)->count(),
                'revenue' => $this->netEarnings($vendor->id, $date),
            ];
        }

        $statusDistribution = Order::where('vendor_id', $vendor->id)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->orderByDesc('total')
            ->get();

        $recentOrders = Order::with(['user:id,name,phone'])
            ->where('vendor_id', $vendor->id)
            ->visibleToVendor()
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                'order_type' => $o->order_type,
                'status' => $o->status,
                'payment_status' => $o->payment_status,
                'total_amount' => (float) $o->total_amount,
                'net_vendor_payout' => (float) $o->net_vendor_payout,
                'created_at' => $o->created_at,
                'user' => $o->user ? ['id' => $o->user->id, 'name' => $o->user->name, 'phone' => $o->user->phone] : null,
            ]);

        $topProducts = OrderItemSummary::forVendor($vendor->id)->top(5);

        // Store staff run orders and stock but never see the store's money
        // (earnings, settlements and payouts are owner-only routes), so the
        // revenue figures on the shared dashboard are withheld from them.
        $canViewEarnings = (int) $vendor->user_id === (int) $request->user()->id;
        $counts['can_view_earnings'] = $canViewEarnings;

        if (! $canViewEarnings) {
            $counts['today_revenue'] = null;
            $counts['total_revenue'] = null;
            $counts['vendor']['commission_rate'] = null;
            $revenueSeries = array_map(fn (array $day): array => [...$day, 'revenue' => null], $revenueSeries);
            $recentOrders = $recentOrders->map(fn (array $order): array => [...$order, 'net_vendor_payout' => null]);
            $topProducts = $topProducts->map(function ($product) {
                $product->revenue = null;

                return $product;
            });
        }

        return $this->success([
            'counts' => $counts,
            'revenue_series' => $revenueSeries,
            'status_distribution' => $statusDistribution,
            'recent_orders' => $recentOrders,
            'top_products' => $topProducts,
        ]);
    }

    /**
     * Accepted orders that have not reached a terminal state yet.
     *
     * @var list<string>
     */
    private const ACTIVE_STATUSES = [
        'ACCEPTED', 'CONFIRMED', 'PREPARING', 'PICKING', 'PROCESSING', 'PACKING', 'PACKED', 'READY',
        'PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED',
    ];

    /**
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private static function caseless(array $statuses): array
    {
        return [...$statuses, ...array_map('strtolower', $statuses)];
    }

    private function vendorOrders(int $vendorId): Builder
    {
        return Order::where('vendor_id', $vendorId)->visibleToVendor();
    }

    /**
     * Orders still in the vendor's hands, split by stage. Once a partner is
     * assigned the order keeps PARTNER_ASSIGNED while the vendor works on it,
     * so the stage is read from the step timestamps for those orders.
     *
     * to_start_orders  accepted, no preparation step recorded yet
     * preparing_orders food in the kitchen (PREPARING)
     * picking_orders   grocery being picked (PICKING / PROCESSING)
     * packing_orders   grocery being packed (PACKING / PACKED, not ready yet)
     * in_preparation   everything above: the "in kitchen / picking & packing" tile
     * ready_orders     ready and waiting for the delivery partner to pick up
     *
     * @return array{to_start_orders: int, preparing_orders: int, picking_orders: int, packing_orders: int, in_preparation: int, ready_orders: int}
     */
    private function preparationCounts(int $vendorId): array
    {
        $held = fn (): Builder => $this->vendorOrders($vendorId)->whereIn('status', self::caseless(['PARTNER_ASSIGNED']))->whereNull('ready_at');

        $toStart = $this->vendorOrders($vendorId)->whereIn('status', self::caseless(['ACCEPTED', 'CONFIRMED']))->count()
            + $held()->whereNull('preparing_at')->whereNull('picking_at')->whereNull('packing_at')->whereNull('packed_at')->count();

        $preparing = $this->vendorOrders($vendorId)->whereIn('status', self::caseless(['PREPARING']))->count()
            + $held()->whereNotNull('preparing_at')->whereNull('picking_at')->whereNull('packing_at')->whereNull('packed_at')->count();

        $picking = $this->vendorOrders($vendorId)->whereIn('status', self::caseless(['PICKING', 'PROCESSING']))->count()
            + $held()->whereNotNull('picking_at')->whereNull('packing_at')->whereNull('packed_at')->count();

        $packing = $this->vendorOrders($vendorId)->whereIn('status', self::caseless(['PACKING', 'PACKED']))->count()
            + $held()->where(fn (Builder $query) => $query->whereNotNull('packing_at')->orWhereNotNull('packed_at'))->count();

        $ready = $this->vendorOrders($vendorId)->whereIn('status', self::caseless(['READY']))->count()
            + $this->vendorOrders($vendorId)->whereIn('status', self::caseless(['PARTNER_ASSIGNED']))->whereNotNull('ready_at')->count();

        return [
            'to_start_orders' => $toStart,
            'preparing_orders' => $preparing,
            'picking_orders' => $picking,
            'packing_orders' => $packing,
            'in_preparation' => $toStart + $preparing + $picking + $packing,
            'ready_orders' => $ready,
        ];
    }

    /**
     * Live products whose tracked, sellable stock (on hand minus reserved) has
     * fallen to the product's low-stock threshold but is not sold out yet.
     */
    private function lowStockCount(int $vendorId): int
    {
        return Product::where('vendor_id', $vendorId)
            ->where('is_active', true)
            ->where('in_stock', true)
            ->whereHas('inventory', fn ($query) => $query->lowStock())
            ->count();
    }

    protected function netEarnings(int $vendorId, $date = null): float
    {
        $query = Order::where('vendor_id', $vendorId)->where('payment_status', '!=', 'failed');

        if ($date) {
            $query->whereDate('created_at', $date);
        }

        return (float) $query->sum(DB::raw('COALESCE(net_vendor_payout, total_amount - COALESCE(delivery_fee, 0) - COALESCE(commission_fee, 0))'));
    }

    protected function vendorRating($vendor): float
    {
        $sources = $vendor->restaurants()->get(['rating'])->merge($vendor->stores()->get(['rating']))->filter(fn ($r) => $r->rating > 0);

        if ($sources->isEmpty()) {
            return 5.0;
        }

        return round($sources->avg('rating'), 1);
    }
}

class OrderItemSummary
{
    public static function forVendor(int $vendorId)
    {
        return new static($vendorId);
    }

    public function __construct(private int $vendorId) {}

    public function top(int $limit = 5)
    {
        return OrderItem::join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('orders.vendor_id', $this->vendorId)
            ->whereNotIn('orders.status', ['CANCELLED', 'cancelled'])
            ->select('products.id as product_id', 'products.name as product_name', 'products.image as product_image', DB::raw('sum(order_items.quantity) as sold'), DB::raw('sum(order_items.quantity * order_items.unit_price) as revenue'))
            ->groupBy('products.id', 'products.name', 'products.image')
            ->orderByDesc('sold')
            ->limit($limit)
            ->get();
    }
}
