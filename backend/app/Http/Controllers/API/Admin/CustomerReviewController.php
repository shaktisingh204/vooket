<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Admin-facing customer reviews: paginated list across every outlet, aggregate
 * stats for the Customer Reviews dashboard, and moderation (status change).
 */
class CustomerReviewController extends BaseController
{
    private const VALID_STATUSES = ['published', 'pending', 'hidden', 'reported'];

    public function index(Request $request): JsonResponse
    {
        $query = Review::query()
            ->with(['user:id,name,phone'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('min_rating'), fn ($q) => $q->where('rating', '>=', (float) $request->query('min_rating')))
            ->when($request->filled('max_rating'), fn ($q) => $q->where('rating', '<=', (float) $request->query('max_rating')))
            ->when($request->filled('type'), function ($q) use ($request) {
                $map = ['restaurant' => Restaurant::class, 'store' => Store::class];
                $cls = $map[strtolower((string) $request->query('type'))] ?? null;
                if ($cls) {
                    $q->where('reviewable_type', $cls);
                }
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->query('search');
                $q->where(function ($qq) use ($s) {
                    $qq->where('comment', 'like', "%{$s}%")
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$s}%"));
                });
            })
            ->latest('id');

        $page = $query->paginate($request->integer('per_page', 25));

        // Hydrate the outlet + order summary in batches to keep this cheap.
        $items = $page->getCollection();
        [$restaurants, $stores] = $this->hydrateOutlets($items);
        $orders = Order::whereIn('id', $items->pluck('order_id')->filter()->unique()->all())
            ->get(['id', 'order_number', 'total_amount', 'created_at'])
            ->keyBy('id');

        $shaped = $items->map(function (Review $r) use ($restaurants, $stores, $orders) {
            $outlet = $r->reviewable_type === Restaurant::class
                ? $restaurants->get($r->reviewable_id)
                : $stores->get($r->reviewable_id);
            $order = $r->order_id ? $orders->get($r->order_id) : null;

            return [
                'id' => $r->id,
                'rating' => (float) $r->rating,
                'comment' => $r->comment,
                'status' => $r->status,
                'helpful_count' => (int) $r->helpful_count,
                'images' => $r->images ?? [],
                'created_at' => $r->created_at,
                'customer' => $r->user ? [
                    'id' => $r->user->id,
                    'name' => $r->user->name,
                    'phone' => $r->user->phone,
                ] : null,
                'outlet' => $outlet ? [
                    'id' => $outlet->id,
                    'name' => $outlet->name ?? ($outlet->business_name ?? null),
                    'type' => $r->reviewable_type === Restaurant::class ? 'restaurant' : 'store',
                    'image' => $outlet->cover_image ?? null,
                ] : null,
                'order' => $order ? [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'total_amount' => (float) $order->total_amount,
                    'created_at' => $order->created_at,
                ] : null,
            ];
        });

        return $this->success($shaped->all(), 'Reviews retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Headline stats + rating trend + distribution + top outlets, scoped to the
     * window the admin picks (7 / 30 / 90 days).
     */
    public function summary(Request $request): JsonResponse
    {
        $days = (int) $request->query('days', 30);
        $days = max(1, min($days, 90));
        $since = Carbon::today()->subDays($days - 1);
        $monthStart = Carbon::now()->startOfMonth();

        $total = Review::count();
        $avg = (float) Review::avg('rating');
        $positive = Review::where('rating', '>=', 4)->count();
        $positivePct = $total > 0 ? round(($positive / $total) * 100) : 0;
        $thisMonth = Review::where('created_at', '>=', $monthStart)->count();

        $trend = Review::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, AVG(rating) as avg_rating, COUNT(*) as reviews')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($row) => [
                'date' => (string) $row->day,
                'avg_rating' => round((float) $row->avg_rating, 2),
                'reviews' => (int) $row->reviews,
            ]);

        $distribution = Review::query()
            ->selectRaw('FLOOR(rating) as bucket, COUNT(*) as total')
            ->groupBy('bucket')
            ->orderByDesc('bucket')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->bucket => (int) $row->total]);

        $breakdown = [];
        for ($star = 5; $star >= 1; $star--) {
            $count = (int) ($distribution[$star] ?? 0);
            $breakdown[] = [
                'stars' => $star,
                'count' => $count,
                'percent' => $total > 0 ? round(($count / $total) * 100) : 0,
            ];
        }

        $topRestaurants = Restaurant::query()
            ->withAvg([
                'reviews as reviews_avg_rating' => fn ($q) => $q->where('status', 'published'),
            ], 'rating')
            ->withCount(['reviews as reviews_count' => fn ($q) => $q->where('status', 'published')])
            ->having('reviews_count', '>', 0)
            ->orderByDesc('reviews_avg_rating')
            ->orderByDesc('reviews_count')
            ->limit(3)
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'image' => $r->cover_image ?? null,
                'reviews_count' => (int) $r->reviews_count,
                'avg_rating' => round((float) ($r->reviews_avg_rating ?? 0), 2),
            ]);

        return $this->success([
            'totals' => [
                'total_reviews' => $total,
                'average_rating' => round($avg, 1),
                'positive_reviews' => $positive,
                'positive_percent' => $positivePct,
                'reviews_this_month' => $thisMonth,
            ],
            'trend' => $trend,
            'breakdown' => $breakdown,
            'top_restaurants' => $topRestaurants,
            'window_days' => $days,
        ]);
    }

    public function moderate(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:'.implode(',', self::VALID_STATUSES),
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $review = Review::find($id);
        if (! $review) {
            return $this->error('Review not found', null, 404);
        }

        $review->update(['status' => $request->input('status')]);

        return $this->success($review->fresh(), 'Review status updated');
    }

    public function destroy(int $id): JsonResponse
    {
        $review = Review::find($id);
        if (! $review) {
            return $this->error('Review not found', null, 404);
        }

        $review->delete();

        return $this->success(null, 'Review removed');
    }

    /**
     * Load the restaurant and store rows referenced by a review page in two
     * batched queries instead of one-per-review. Returns [restaurants, stores],
     * each keyed by id. Missing rows fall through to null in the shaper.
     */
    private function hydrateOutlets($items): array
    {
        $restaurantIds = $items->where('reviewable_type', Restaurant::class)->pluck('reviewable_id')->unique()->all();
        $storeIds = $items->where('reviewable_type', Store::class)->pluck('reviewable_id')->unique()->all();

        $restaurants = Restaurant::whereIn('id', $restaurantIds)->get(['id', 'name', 'cover_image'])->keyBy('id');
        $stores = Store::whereIn('id', $storeIds)->get(['id', 'name', 'cover_image'])->keyBy('id');

        return [$restaurants, $stores];
    }
}
