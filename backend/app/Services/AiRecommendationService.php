<?php

namespace App\Services;

use App\Infrastructure\Interfaces\AiProviderInterface;
use App\Models\FeatureFlag;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\Store;
use App\Models\User;
use App\Services\Ai\ActivityTracker;
use App\Services\Ai\SmartSearch;
use App\Services\Delivery\FoodServiceabilityService;
use App\Services\Delivery\GroceryServiceabilityService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Heuristic recommendation engine (§7.1). Works without any LLM key:
 * personal history (repeat items, favourite vendors, budget band), item
 * co-occurrence across users, grocery repurchase cycles, time-of-day,
 * cross-vertical signals and recent views. Only currently available items
 * from open, approved vendors are ever returned; cold start falls back to
 * items popular in the last 30 days.
 */
class AiRecommendationService
{
    private const EXCLUDED_ORDER_STATUSES = ['CANCELLED', 'REJECTED', 'FAILED', 'PAYMENT_FAILED'];

    private const MEAL_KEYWORDS = [
        'breakfast' => ['breakfast', 'idli', 'dosa', 'poha', 'upma', 'paratha', 'omelette', 'sandwich', 'coffee', 'tea', 'chai', 'toast', 'pancake', 'vada', 'bread', 'egg', 'milk'],
        'lunch' => ['thali', 'rice', 'biryani', 'dal', 'meal', 'curry', 'roti', 'combo', 'bowl', 'rajma', 'chole'],
        'snacks' => ['samosa', 'chaat', 'pakora', 'fries', 'momo', 'roll', 'shake', 'tea', 'coffee', 'chai', 'snack', 'chips', 'burger'],
        'dinner' => ['biryani', 'pizza', 'pasta', 'paneer', 'chicken', 'naan', 'curry', 'kebab', 'noodle', 'tikka', 'dessert'],
    ];

    private const COMMUTE_KEYWORDS = ['station', 'railway', 'metro', 'airport', 'terminal', 'bus stand', 'junction'];

    public function __construct(
        private AiProviderInterface $ai,
        private ?ActivityTracker $tracker = null,
    ) {
        $this->tracker ??= new ActivityTracker;
    }

    public function isEnabled(string $flag = 'ai_recommendations_enabled'): bool
    {
        $row = FeatureFlag::query()->where('key', $flag)->first();

        return $row === null || (bool) $row->enabled;
    }

    /**
     * Products a customer can order right now.
     */
    public function availableProducts(?string $vertical = null): Builder
    {
        return Product::query()
            ->where('products.is_active', true)
            ->where('products.is_available', true)
            ->when($vertical, fn ($q) => $q->where('products.type', $vertical))
            ->whereHas('vendor', fn ($q) => $q->where('status', 'approved')->where('is_active', true))
            ->where(fn ($q) => $q->whereNull('restaurant_id')->orWhereHas('restaurant', fn ($r) => $r->where('is_open', true)))
            ->where(fn ($q) => $q->whereNull('store_id')->orWhereHas('store', fn ($s) => $s->where('is_open', true)));
    }

    /**
     * Keep only products a customer could check out right now: the outlet must
     * be inside its operating hours (a store taking scheduled orders is exempt,
     * matching checkout) and, when a location is given, inside the customer's
     * Food / Grocery zone and radius. Mirrors OrderRulesService and the
     * serviceability rules the discovery rails use.
     *
     * @param  iterable<Product>  $products
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return Collection<int, Product>
     */
    public function orderable(iterable $products, ?array $location = null, ?CarbonInterface $now = null): Collection
    {
        $products = collect($products)->values();

        if ($products->isEmpty()) {
            return $products;
        }

        $restaurantIds = $products->pluck('restaurant_id')->filter()->unique()->values()->all();
        $storeIds = $products->pluck('store_id')->filter()->unique()->values()->all();
        $restaurants = $restaurantIds
            ? Restaurant::query()->whereIn('id', $restaurantIds)->with('vendor:id,zone_id')->get()->keyBy('id')
            : collect();
        $stores = $storeIds
            ? Store::query()->whereIn('id', $storeIds)->with('vendor:id,zone_id')->get()->keyBy('id')
            : collect();

        $rules = app(OrderRulesService::class);
        $food = $location ? app(FoodServiceabilityService::class) : null;
        $grocery = $location ? app(GroceryServiceabilityService::class) : null;
        $foodResolved = $food?->resolve((float) $location['latitude'], (float) $location['longitude']);
        $groceryResolved = $grocery?->resolve((float) $location['latitude'], (float) $location['longitude']);

        return $products->filter(function (Product $product) use ($restaurants, $stores, $rules, $now, $food, $grocery, $foodResolved, $groceryResolved) {
            $outlet = $product->restaurant_id
                ? $restaurants->get($product->restaurant_id)
                : ($product->store_id ? $stores->get($product->store_id) : null);

            if ($outlet !== null
                && ! ($outlet instanceof Store && $outlet->supports_scheduled_delivery)
                && ! $rules->isWithinOperatingHours($outlet, $now)) {
                return false;
            }

            if ($outlet instanceof Restaurant && $food) {
                return $food->restaurantIsServiceable($outlet, $foodResolved);
            }

            if ($outlet instanceof Store && $grocery) {
                return $grocery->storeIsServiceable($outlet, $groceryResolved);
            }

            return true;
        })->values();
    }

    /**
     * Eager-load what product cards need to decide between "Add" and the
     * option picker (brand + ordered option groups), like the other rails.
     *
     * @template T of iterable<Product>
     *
     * @param  T  $products
     * @return T
     */
    public function withCardRelations(iterable $products): iterable
    {
        $models = collect($products)->filter(fn ($p) => $p instanceof Product)->values()->all();

        if ($models) {
            (new EloquentCollection($models))->loadMissing([
                'brand',
                'variationOptions' => fn ($q) => $q
                    ->orderBy('sort_order')
                    ->with(['values' => fn ($v) => $v->orderBy('sort_order')]),
            ]);
        }

        return $products;
    }

    public function mealPeriod(?CarbonInterface $at = null): string
    {
        $hour = (int) ($at ?? now(config('services.ai.timezone', 'Asia/Kolkata')))->format('G');

        return match (true) {
            $hour >= 5 && $hour < 11 => 'breakfast',
            $hour >= 11 && $hour < 16 => 'lunch',
            $hour >= 16 && $hour < 19 => 'snacks',
            default => 'dinner',
        };
    }

    /**
     * @param  int|null  $storeId  scope grocery picks to one (dark) store
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return array{items: list<Product>, reason: string, meal_period: string}
     */
    public function recommend(?User $user, string $vertical, int $limit = 10, ?int $storeId = null, ?array $location = null): array
    {
        $vertical = in_array($vertical, ['food', 'grocery'], true) ? $vertical : 'food';
        $period = $this->mealPeriod();

        if (! $this->isEnabled()) {
            return ['items' => [], 'reason' => 'Recommendations are currently disabled.', 'meal_period' => $period];
        }

        /** @var array<int, float> $scores */
        $scores = [];
        /** @var array<int, string> $reasons */
        $reasons = [];
        /** @var array<int, float> $strongest */
        $strongest = [];
        $add = function (int $productId, float $points, string $reason) use (&$scores, &$reasons, &$strongest): void {
            $scores[$productId] = ($scores[$productId] ?? 0) + $points;
            if ($points > ($strongest[$productId] ?? 0)) {
                $strongest[$productId] = $points;
                $reasons[$productId] = $reason;
            }
        };

        $history = $user ? $this->purchaseHistory($user) : collect();
        $verticalHistory = $history->where('order_type', $vertical);

        // 1. Repeat items.
        foreach ($verticalHistory->groupBy('product_id') as $productId => $rows) {
            $count = $rows->pluck('order_id')->unique()->count();
            $add((int) $productId, 1.5 + min(4, $count), $count > 1 ? "You've ordered this {$count} times" : 'You ordered this before');
        }

        // 2. Grocery repurchase cycles.
        if ($vertical === 'grocery' && $user && $this->isEnabled('ai_grocery_prediction_enabled')) {
            foreach ($this->getReplenishmentSuggestions($user) as $s) {
                $add((int) $s['product']->id, 6, $s['message']);
            }
        }

        // 3. Favourite vendors: new items from the vendors the user orders from most.
        $favouriteVendors = $verticalHistory->groupBy('vendor_id')
            ->map(fn ($rows) => $rows->pluck('order_id')->unique()->count())
            ->sortDesc()
            ->take(3);
        if ($favouriteVendors->isNotEmpty()) {
            $this->availableProducts($vertical)
                ->when($storeId, fn ($q) => $q->where('products.store_id', $storeId))
                ->whereIn('vendor_id', $favouriteVendors->keys()->filter()->all())
                ->with('vendor:id,business_name')
                ->limit(40)
                ->get(['id', 'vendor_id', 'name'])
                ->each(fn (Product $p) => $add($p->id, 1.5 + 0.3 * (int) ($favouriteVendors[$p->vendor_id] ?? 0), 'From '.($p->vendor?->business_name ?? 'a store').' you love'));
        }

        // 4. Co-occurrence across all customers.
        $ownIds = $verticalHistory->pluck('product_id')->unique()->take(20)->values();
        if ($ownIds->isNotEmpty()) {
            $orderIds = OrderItem::query()->whereIn('product_id', $ownIds)->latest('id')->limit(500)->pluck('order_id')->unique();
            OrderItem::query()
                ->whereIn('order_id', $orderIds)
                ->whereNotIn('product_id', $ownIds)
                ->selectRaw('product_id, COUNT(DISTINCT order_id) as together')
                ->groupBy('product_id')
                ->orderByDesc('together')
                ->limit(20)
                ->get()
                ->each(fn ($row) => $add((int) $row->product_id, 1 + min(3, (int) $row->together * 0.5), 'Often bought together with your favourites'));
        }

        // 5. Recently viewed.
        if ($user) {
            foreach ($this->tracker->recentlyViewedIds($user->id, 'product', 10) as $productId) {
                $add($productId, 1.2, 'You viewed this recently');
            }
        }

        // 6. Cross-vertical signals.
        if ($user) {
            $otherVertical = $vertical === 'food' ? 'grocery' : 'food';
            $otherTokens = $history->where('order_type', $otherVertical)
                ->pluck('product_name')
                ->flatMap(fn ($name) => SmartSearch::tokens((string) $name))
                ->filter(fn ($t) => mb_strlen($t) >= 4)
                ->countBy()
                ->sortDesc()
                ->keys()
                ->take(5);
            foreach ($otherTokens as $token) {
                $this->availableProducts($vertical)
                    ->when($storeId, fn ($q) => $q->where('products.store_id', $storeId))
                    ->where('name', 'like', '%'.$token.'%')
                    ->limit(5)
                    ->pluck('id')
                    ->each(fn ($id) => $add((int) $id, 1, $vertical === 'food' ? "Because you buy {$token}" : "Cook it at home: you often order {$token}"));
            }
        }

        $commute = $user ? $this->morningCommuteRide($user) : null;

        // 7. Time of day (food) / commute breakfast boost.
        $mealWords = self::MEAL_KEYWORDS[$period];
        $timeReason = $commute && $period === 'breakfast'
            ? 'Grab breakfast before your commute'
            : ucfirst($period).' picks for right now';
        $timeBoost = $commute && $period === 'breakfast' ? 2 : 1;
        if ($vertical === 'food') {
            $this->availableProducts('food')
                ->where(function ($q) use ($mealWords) {
                    foreach ($mealWords as $word) {
                        $q->orWhere('name', 'like', '%'.$word.'%');
                    }
                })
                ->limit(30)
                ->pluck('id')
                ->each(fn ($id) => $add((int) $id, $timeBoost, $timeReason));
        }

        // Availability gate + budget band.
        $candidates = $scores
            ? $this->orderable(
                $this->availableProducts($vertical)
                    ->when($storeId, fn ($q) => $q->where('products.store_id', $storeId))
                    ->whereIn('id', array_keys($scores))
                    ->get(),
                $location,
            )
            : collect();

        $avgPrice = (float) $verticalHistory->avg('unit_price');
        if ($avgPrice > 0) {
            foreach ($candidates as $p) {
                if ((float) $p->price > $avgPrice * 2) {
                    $scores[$p->id] *= 0.6;
                }
            }
        }

        $ranked = $candidates->sortByDesc(fn (Product $p) => $scores[$p->id] ?? 0)->take($limit)->values();
        $ranked->each(function (Product $p) use ($reasons, $scores) {
            $p->setAttribute('recommendation_reason', $reasons[$p->id] ?? null);
            $p->setAttribute('recommendation_score', round($scores[$p->id] ?? 0, 2));
        });

        $reason = $ranked->isEmpty() ? 'Popular near you' : ($history->isEmpty() ? $timeReason : 'Based on your orders and activity');

        // Cold start / top-up: popular in the last 30 days, then featured.
        if ($ranked->count() < $limit) {
            $popular = $this->popular($vertical, $limit - $ranked->count(), $ranked->pluck('id')->all(), $storeId, $location);
            $ranked = $ranked->concat($popular)->values();
        }

        $this->withCardRelations($ranked);

        return ['items' => $ranked->all(), 'reason' => $reason, 'meal_period' => $period];
    }

    /**
     * @param  list<int>  $exclude
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return Collection<int, Product>
     */
    public function popular(string $vertical, int $limit, array $exclude = [], ?int $storeId = null, ?array $location = null): Collection
    {
        $counts = OrderItem::query()
            ->whereHas('order', fn ($q) => $q->where('order_type', $vertical)->where('created_at', '>=', now()->subDays(30))->whereNotIn('status', self::EXCLUDED_ORDER_STATUSES))
            ->selectRaw('product_id, COUNT(*) as c')
            ->groupBy('product_id')
            ->orderByDesc('c')
            ->limit(100)
            ->pluck('c', 'product_id');

        $items = $this->orderable($this->availableProducts($vertical)
            ->when($storeId, fn ($q) => $q->where('products.store_id', $storeId))
            ->whereNotIn('id', $exclude ?: [0])
            ->where(fn ($q) => $q->whereIn('id', $counts->keys()->all() ?: [0])->orWhere('is_featured', true))
            ->limit(100)
            ->get(), $location)
            ->sortByDesc(fn (Product $p) => [(int) ($counts[$p->id] ?? 0), (int) $p->is_featured])
            ->take($limit)
            ->values();

        if ($items->count() < $limit) {
            $items = $items->concat(
                $this->orderable($this->availableProducts($vertical)
                    ->when($storeId, fn ($q) => $q->where('products.store_id', $storeId))
                    ->whereNotIn('id', array_merge($exclude, $items->pluck('id')->all()) ?: [0])
                    ->latest('id')
                    ->limit(min(100, ($limit - $items->count()) * 4))
                    ->get(), $location)
                    ->take($limit - $items->count())
            )->values();
        }

        $this->withCardRelations($items);

        return $items->each(fn (Product $p) => $p->setAttribute('recommendation_reason', 'Popular near you'));
    }

    /**
     * @return list<Product>
     */
    public function recommendFood(User $user, int $limit = 10): array
    {
        return $this->recommend($user, 'food', $limit)['items'];
    }

    /**
     * @return list<Product>
     */
    public function recommendGrocery(User $user, int $limit = 10): array
    {
        return $this->recommend($user, 'grocery', $limit)['items'];
    }

    /**
     * @return list<Product>
     */
    public function frequentlyBoughtTogether(int $productId, int $limit = 6): array
    {
        $orderIds = OrderItem::where('product_id', $productId)->latest('id')->limit(500)->pluck('order_id')->unique();

        $together = OrderItem::whereIn('order_id', $orderIds)
            ->where('product_id', '!=', $productId)
            ->selectRaw('product_id, COUNT(*) as count')
            ->groupBy('product_id')
            ->orderByDesc('count')
            ->limit($limit * 2)
            ->pluck('product_id')
            ->all();

        return $this->availableProducts()
            ->whereIn('id', $together ?: [0])
            ->get()
            ->sortBy(fn (Product $p) => array_search($p->id, $together, true))
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * Grocery items due for repurchase, predicted from the user's own
     * purchase intervals (needs at least two separate purchases).
     *
     * @return list<array{product: Product, message: string, purchase_count: int, last_purchased_at: string, last_purchased_days_ago: int, average_interval_days: float, next_due_date: string, suggested_quantity: int, is_due: bool}>
     */
    public function getReplenishmentSuggestions(User $user, bool $dueOnly = true): array
    {
        if (! $this->isEnabled('ai_grocery_prediction_enabled')) {
            return [];
        }

        $history = $this->purchaseHistory($user)->where('order_type', 'grocery');
        $now = Carbon::now();
        $rows = [];

        foreach ($history->groupBy('product_id') as $productId => $items) {
            $purchases = $items->groupBy('order_id')
                ->map(fn ($lines) => ['at' => Carbon::parse($lines->first()->ordered_at), 'qty' => (int) $lines->sum('quantity')])
                ->sortBy(fn ($p) => $p['at']->getTimestamp())
                ->values();

            if ($purchases->count() < 2) {
                continue;
            }

            $first = $purchases->first()['at'];
            $last = $purchases->last()['at'];
            $spanDays = $first->diffInDays($last);
            if ($spanDays < 1) {
                continue;
            }

            $avgInterval = $spanDays / ($purchases->count() - 1);
            $daysSince = $last->diffInDays($now);
            $isDue = $daysSince >= 0.8 * $avgInterval;

            if ($dueOnly && ! $isDue) {
                continue;
            }

            $rows[(int) $productId] = [
                'purchase_count' => $purchases->count(),
                'last_purchased_at' => $last->toDateString(),
                'last_purchased_days_ago' => (int) floor($daysSince),
                'average_interval_days' => round($avgInterval, 1),
                'next_due_date' => $last->copy()->addDays((int) round($avgInterval))->toDateString(),
                'suggested_quantity' => max(1, (int) round($purchases->avg('qty'))),
                'is_due' => $isDue,
            ];
        }

        if (! $rows) {
            return [];
        }

        $products = $this->availableProducts('grocery')->whereIn('id', array_keys($rows))->get()->keyBy('id');
        $out = [];

        foreach ($rows as $productId => $row) {
            $product = $products->get($productId);
            if (! $product) {
                continue;
            }
            $out[] = ['product' => $product, 'message' => $row['is_due'] ? "Time to restock {$product->name}" : "You buy {$product->name} about every {$row['average_interval_days']} days"] + $row;
        }

        usort($out, fn ($a, $b) => strcmp($a['next_due_date'], $b['next_due_date']));

        return $out;
    }

    /**
     * Monthly essentials: grocery items bought repeatedly on a roughly
     * weekly-to-monthly cycle, with real last-purchase and next-due dates.
     */
    public function getMonthlySuggestions(User $user): array
    {
        return array_values(array_filter(
            $this->getReplenishmentSuggestions($user, false),
            fn ($s) => $s['average_interval_days'] <= 45,
        ));
    }

    /**
     * Proactive suggestion cards for the home screen.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * @param  array{latitude: float, longitude: float}|null  $location
     */
    public function getProactiveSuggestions(User $user, ?array $location = null): array
    {
        if (! $this->isEnabled()) {
            return [];
        }

        $cards = [];
        $period = $this->mealPeriod();

        $due = $this->getReplenishmentSuggestions($user);
        if ($due) {
            $names = collect($due)->take(3)->pluck('product.name')->implode(', ');
            $cards[] = [
                'type' => 'replenish',
                'title' => 'Running low?',
                'body' => "Based on how often you buy them, it's time to restock {$names}.",
                'items' => collect($due)->take(6)->pluck('product')->all(),
                'action' => ['type' => 'add_to_cart', 'product_ids' => collect($due)->take(6)->pluck('product.id')->all()],
            ];
        }

        $commute = $this->morningCommuteRide($user);
        if ($commute && $period === 'breakfast') {
            $cards[] = [
                'type' => 'commute',
                'title' => 'Heading out?',
                'body' => 'You often ride to '.$commute->destination_address.' in the morning. Book a ride and grab breakfast on the way.',
                'items' => array_slice($this->recommend($user, 'food', 4, null, $location)['items'], 0, 4),
                'action' => [
                    'type' => 'book_ride',
                    'destination' => [
                        'address' => $commute->destination_address,
                        'latitude' => (float) $commute->destination_latitude,
                        'longitude' => (float) $commute->destination_longitude,
                    ],
                ],
            ];
        }

        $lastFood = Order::query()
            ->where('user_id', $user->id)
            ->where('order_type', 'food')
            ->where('status', 'DELIVERED')
            ->latest('id')
            ->first();
        if ($lastFood) {
            $cards[] = [
                'type' => 'reorder',
                'title' => 'Order your usual?',
                'body' => 'Reorder your last meal from order #'.$lastFood->order_number.'.',
                'items' => [],
                'action' => ['type' => 'reorder', 'order_id' => $lastFood->id],
            ];
        }

        $meal = $this->recommend($user, 'food', 6, null, $location);
        if ($meal['items']) {
            $cards[] = [
                'type' => 'meal_time',
                'title' => ucfirst($period).' time',
                'body' => $meal['reason'],
                'items' => $meal['items'],
                'action' => ['type' => 'browse', 'vertical' => 'food'],
            ];
        }

        return $cards;
    }

    /**
     * A recurring morning ride to a station/airport-like destination in the
     * last 30 days, if any.
     */
    public function morningCommuteRide(User $user): ?Ride
    {
        $rides = Ride::query()
            ->where('user_id', $user->id)
            ->where('status', Ride::STATUS_COMPLETED)
            ->where('created_at', '>=', now()->subDays(30))
            ->latest('id')
            ->limit(30)
            ->get(['id', 'destination_address', 'destination_latitude', 'destination_longitude', 'created_at']);

        $tz = config('services.ai.timezone', 'Asia/Kolkata');

        return $rides->first(function (Ride $ride) use ($tz) {
            $hour = (int) $ride->created_at?->copy()->setTimezone($tz)->format('G');
            $address = mb_strtolower((string) $ride->destination_address);

            return $hour >= 5 && $hour < 11 && collect(self::COMMUTE_KEYWORDS)->contains(fn ($k) => str_contains($address, $k));
        });
    }

    /**
     * The user's purchased lines (non-cancelled orders), newest first.
     *
     * @return Collection<int, object>
     */
    public function purchaseHistory(User $user, int $limit = 300): Collection
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.user_id', $user->id)
            ->whereNotIn('orders.status', self::EXCLUDED_ORDER_STATUSES)
            ->orderByDesc('orders.created_at')
            ->limit($limit)
            ->get([
                'order_items.order_id',
                'order_items.product_id',
                'order_items.product_name',
                'order_items.quantity',
                'order_items.unit_price',
                'orders.order_type',
                'orders.vendor_id',
                'orders.created_at as ordered_at',
            ]);
    }

    public function aiProvider(): AiProviderInterface
    {
        return $this->ai;
    }
}
