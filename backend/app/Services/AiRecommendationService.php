<?php

namespace App\Services;

use App\Infrastructure\Interfaces\AiProviderInterface;
use App\Models\Cart;
use App\Models\FeatureFlag;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\Store;
use App\Models\User;
use App\Services\Ai\ActivityTracker;
use App\Services\Ai\OfferSuggestionService;
use App\Services\Ai\RidePatternService;
use App\Services\Ai\SmartSearch;
use App\Services\Delivery\FoodServiceabilityService;
use App\Services\Delivery\GroceryServiceabilityService;
use App\Support\MealTimes;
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

    /**
     * Below this many dishes that fit the current meal, the food rail falls
     * back to dishes popular near the customer (labelled as such).
     */
    public const MIN_MEAL_MATCHES = 3;

    private const COMMUTE_KEYWORDS = ['station', 'railway', 'metro', 'airport', 'terminal', 'bus stand', 'junction'];

    /** Grocery units in the last 7 days that count as a big shop. */
    private const STOCKED_UP_MIN_UNITS = 10;

    /** Staple (stemmed grocery token) => ready-made dishes built on it. */
    private const STAPLE_DISHES = [
        'rice' => ['biryani', 'pulao', 'fried rice', 'khichdi', 'rice'],
        'dal' => ['dal', 'khichdi', 'dalma'],
        'lentil' => ['dal', 'khichdi'],
        'atta' => ['roti', 'paratha', 'naan'],
        'flour' => ['roti', 'paratha'],
        'egg' => ['egg', 'omelette', 'bhurji'],
        'milk' => ['chai', 'coffee', 'shake', 'lassi'],
        'bread' => ['sandwich', 'toast', 'burger'],
        'paneer' => ['paneer'],
        'chicken' => ['chicken'],
        'fish' => ['fish', 'machha'],
        'mutton' => ['mutton'],
        'noodle' => ['noodle', 'chowmein'],
        'potato' => ['aloo', 'sabzi'],
        'onion' => ['sabzi', 'curry'],
        'tomato' => ['curry', 'sabzi'],
        'vegetable' => ['sabzi', 'veg curry'],
        'oil' => ['curry', 'thali'],
    ];

    /** Quick, home-style meals that stand in for cooking. */
    private const QUICK_MEAL_KEYWORDS = ['thali', 'meal', 'combo', 'bowl', 'khichdi', 'dal', 'roti', 'sabzi'];

    /** Dishes a stocked-up kitchen can easily make. */
    private const HOME_STYLE_KEYWORDS = ['dal', 'daal', 'rice', 'roti', 'chapati', 'phulka', 'sabzi', 'sabji', 'thali', 'khichdi', 'paratha', 'rajma', 'chole', 'poha', 'upma', 'dalma', 'tiffin', 'homestyle', 'home style', 'ghar'];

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

    /**
     * The meal period (breakfast, lunch, snacks, dinner) in force at $at,
     * from the admin-configured windows in the platform timezone.
     */
    public function mealPeriod(?CarbonInterface $at = null): string
    {
        return MealTimes::periodAt($at);
    }

    /**
     * Limit a product query to dishes tagged for the given meal.
     */
    public function scopeToMeal(Builder $query, string $period): Builder
    {
        return $query->whereJsonContains('products.meal_times', $period);
    }

    /**
     * @param  int|null  $storeId  scope grocery picks to one (dark) store
     * @param  array{latitude: float, longitude: float}|null  $location
     * @param  bool  $matchMeal  food only: return just dishes that fit the meal being eaten (the time-of-day rail)
     * @return array{items: list<Product>, reason: string, label: string, meal_period: string, meal_name: string, matched_meal: bool, period_ends_at: string}
     */
    public function recommend(?User $user, string $vertical, int $limit = 10, ?int $storeId = null, ?array $location = null, bool $vegOnly = false, bool $matchMeal = true): array
    {
        $vertical = in_array($vertical, ['food', 'grocery'], true) ? $vertical : 'food';
        $windows = MealTimes::windows();
        $now = now(MealTimes::timezone());
        $period = MealTimes::periodAt($now, $windows);
        $meta = [
            'meal_period' => $period,
            'meal_name' => MealTimes::NAMES[$period],
            'period_ends_at' => MealTimes::periodEndsAt($now, $windows)->toIso8601String(),
        ];
        // §7.1 explicit preference: Veg Mode limits food picks to veg dishes.
        $vegOnly = $vegOnly && $vertical === 'food';

        if (! $this->isEnabled()) {
            $disabled = 'Recommendations are currently disabled.';

            return ['items' => [], 'reason' => $disabled, 'label' => $disabled, 'matched_meal' => false] + $meta;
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

        // 6b. Cross-vertical: grocery purchase cycles. Staples due for a
        // restock mean the kitchen is running low, so ready meals built on
        // those staples (and quick home-style meals) are boosted; a recent
        // big grocery shop means the customer is stocked up to cook, so
        // cook-at-home style dishes are damped further down.
        $groceryCycle = $user && $vertical === 'food' ? $this->groceryCycleSignal($user, $history) : null;
        if ($groceryCycle && $groceryCycle['state'] === 'running_low') {
            foreach ($this->restockMealKeywords($groceryCycle['due']) as $word => $staple) {
                $this->availableProducts('food')
                    ->where('name', 'like', '%'.$word.'%')
                    ->limit(10)
                    ->pluck('id')
                    ->each(fn ($id) => $add((int) $id, 2.5, $staple !== null
                        ? "Low on {$staple} at home? Get it ready-made"
                        : 'Quick meal while you restock'));
            }
        }

        $commute = $user ? $this->morningCommuteRide($user) : null;

        // Cross-vertical: ride habits shape delivery timing. When the
        // customer usually gets home within the next 90 minutes, meal picks
        // are framed (and boosted) as arriving when they do.
        $timing = $user && $vertical === 'food' ? $this->ridePatterns()->deliveryTiming($user) : null;
        $arrivingHome = (bool) ($timing['arriving_home_soon'] ?? false);

        // 7. Time of day (food) / commute breakfast boost. Arriving home soon
        // picks dishes for the meal they will be eating when they get in.
        // Dishes are matched on their stored meal tags (vendor-chosen or
        // inferred from the name), never on a free-text scan.
        $mealPeriod = $arrivingHome
            ? MealTimes::periodAt($now->copy()->setTime((int) $timing['returns_home_hour'], 0), $windows)
            : $period;
        $byMeal = $vertical === 'food' && $matchMeal;
        $timeReason = match (true) {
            $commute && $period === 'breakfast' => 'Grab breakfast before your commute',
            $arrivingHome => 'Arrives as you get home',
            default => MealTimes::LABELS[$mealPeriod],
        };
        $timeBoost = ($commute && $period === 'breakfast') || $arrivingHome ? 2 : 1;
        if ($vertical === 'food') {
            $this->scopeToMeal($this->availableProducts('food'), $mealPeriod)
                ->when($vegOnly, fn ($q) => $q->where('products.is_veg', true))
                ->orderByDesc('is_featured')
                ->latest('id')
                ->limit(30)
                ->pluck('id')
                ->each(fn ($id) => $add((int) $id, $timeBoost, $timeReason));
        }

        // Availability gate + budget band. The time-of-day food rail keeps
        // only dishes that fit the meal; personal signals rank within it.
        $candidates = $scores
            ? $this->orderable(
                $this->availableProducts($vertical)
                    ->when($storeId, fn ($q) => $q->where('products.store_id', $storeId))
                    ->when($vegOnly, fn ($q) => $q->where('products.is_veg', true))
                    ->when($byMeal, fn ($q) => $this->scopeToMeal($q, $mealPeriod))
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

        if ($groceryCycle && $groceryCycle['state'] === 'stocked_up') {
            foreach ($candidates as $p) {
                if ($this->isHomeStyleDish((string) $p->name)) {
                    $scores[$p->id] *= 0.4;
                }
            }
        }

        $ranked = $candidates->sortByDesc(fn (Product $p) => $scores[$p->id] ?? 0)->take($limit)->values();
        $ranked->each(function (Product $p) use ($reasons, $scores) {
            $p->setAttribute('recommendation_reason', $reasons[$p->id] ?? null);
            $p->setAttribute('recommendation_score', round($scores[$p->id] ?? 0, 2));
        });

        $reason = match (true) {
            $ranked->isEmpty() => $byMeal ? $timeReason : MealTimes::FALLBACK_LABEL,
            $history->isEmpty() => $timeReason,
            ($groceryCycle['state'] ?? null) === 'running_low' => 'Running low on groceries? Quick meals for now',
            default => 'Based on your orders and activity',
        };

        // Cold start / top-up: popular in the last 30 days, then featured.
        // The meal rail tops up only with dishes popular for the same meal.
        if ($ranked->count() < $limit) {
            $popular = $this->popular($vertical, $limit - $ranked->count(), $ranked->pluck('id')->all(), $storeId, $location, $vegOnly, $byMeal ? $mealPeriod : null);
            $ranked = $ranked->concat($popular)->values();
        }

        // Too few dishes fit this meal: show what is popular near the
        // customer instead, and say so.
        $matchedMeal = $byMeal && $ranked->count() >= min($limit, self::MIN_MEAL_MATCHES);
        if ($byMeal && ! $matchedMeal) {
            $ranked = $ranked->concat(
                $this->popular($vertical, $limit - $ranked->count(), $ranked->pluck('id')->all(), $storeId, $location, $vegOnly)
            )->values();
        }

        $this->withCardRelations($ranked);

        return [
            'items' => $ranked->all(),
            'reason' => $reason,
            'label' => match (true) {
                ! $byMeal => $reason,
                ! $matchedMeal => MealTimes::FALLBACK_LABEL,
                default => MealTimes::LABELS[$mealPeriod],
            },
            'matched_meal' => $matchedMeal,
            'grocery_cycle' => $groceryCycle['state'] ?? null,
        ] + ($byMeal ? ['meal_period' => $mealPeriod, 'meal_name' => MealTimes::NAMES[$mealPeriod]] + $meta : $meta);
    }

    /**
     * Where the customer is in their grocery purchase cycle (§7.1
     * cross-vertical): "running_low" when staples they buy regularly are
     * due for a restock, "stocked_up" after a big recent grocery shop
     * (at least {@see self::STOCKED_UP_MIN_UNITS} units in the last week and
     * well above their usual weekly volume), otherwise "neutral".
     *
     * @param  Collection<int, object>|null  $history  purchaseHistory() rows, when already loaded
     * @return array{state: 'running_low'|'stocked_up'|'neutral', due: list<string>, recent_units: int, usual_weekly_units: float}
     */
    public function groceryCycleSignal(User $user, ?Collection $history = null): array
    {
        $grocery = ($history ?? $this->purchaseHistory($user))->where('order_type', 'grocery');
        $now = Carbon::now();
        $weekAgo = $now->copy()->subDays(7);

        $recentUnits = (int) $grocery->filter(fn ($row) => Carbon::parse($row->ordered_at)->gte($weekAgo))->sum('quantity');
        $older = $grocery->filter(fn ($row) => Carbon::parse($row->ordered_at)->lt($weekAgo));
        $usualWeekly = 0.0;
        if ($older->isNotEmpty()) {
            $oldest = Carbon::parse($older->min('ordered_at'));
            $weeks = max(1.0, $oldest->diffInDays($weekAgo) / 7);
            $usualWeekly = round($older->sum('quantity') / $weeks, 1);
        }

        $stockedUp = $recentUnits >= self::STOCKED_UP_MIN_UNITS
            && ($usualWeekly <= 0 || $recentUnits >= 1.5 * $usualWeekly);

        $due = $stockedUp ? [] : collect($this->getReplenishmentSuggestions($user))
            ->map(fn (array $s) => (string) $s['product']->name)
            ->values()
            ->all();

        return [
            'state' => $stockedUp ? 'stocked_up' : ($due ? 'running_low' : 'neutral'),
            'due' => $due,
            'recent_units' => $recentUnits,
            'usual_weekly_units' => $usualWeekly,
        ];
    }

    /**
     * Food-name keywords to boost while staples are running low: dishes made
     * from each due staple (keyword => staple name), then generic quick
     * home-style meals (keyword => null).
     *
     * @param  list<string>  $dueStaples
     * @return array<string, string|null>
     */
    private function restockMealKeywords(array $dueStaples): array
    {
        $keywords = [];

        foreach ($dueStaples as $staple) {
            foreach (SmartSearch::tokens($staple) as $token) {
                foreach (SmartSearch::synonyms($token) as $variant) {
                    foreach (self::STAPLE_DISHES[$variant] ?? [] as $word) {
                        $keywords[$word] ??= mb_strtolower($token);
                    }
                }
            }
        }

        foreach (self::QUICK_MEAL_KEYWORDS as $word) {
            $keywords[$word] ??= null;
        }

        return array_slice($keywords, 0, 16, true);
    }

    /**
     * Dishes a customer could just as well cook from a stocked kitchen.
     */
    public function isHomeStyleDish(string $name): bool
    {
        $text = SmartSearch::normalize($name);

        foreach (self::HOME_STYLE_KEYWORDS as $word) {
            if (preg_match('/\b'.preg_quote($word, '/').'\b/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $exclude
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return Collection<int, Product>
     */
    public function popular(string $vertical, int $limit, array $exclude = [], ?int $storeId = null, ?array $location = null, bool $vegOnly = false, ?string $mealPeriod = null): Collection
    {
        $vegOnly = $vegOnly && $vertical === 'food';
        $mealPeriod = $vertical === 'food' ? $mealPeriod : null;

        if ($limit <= 0) {
            return collect();
        }

        $counts = OrderItem::query()
            ->whereHas('order', fn ($q) => $q->where('order_type', $vertical)->where('created_at', '>=', now()->subDays(30))->whereNotIn('status', self::EXCLUDED_ORDER_STATUSES))
            ->selectRaw('product_id, COUNT(*) as c')
            ->groupBy('product_id')
            ->orderByDesc('c')
            ->limit(100)
            ->pluck('c', 'product_id');

        $items = $this->orderable($this->availableProducts($vertical)
            ->when($storeId, fn ($q) => $q->where('products.store_id', $storeId))
            ->when($vegOnly, fn ($q) => $q->where('products.is_veg', true))
            ->when($mealPeriod, fn ($q) => $this->scopeToMeal($q, $mealPeriod))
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
                    ->when($vegOnly, fn ($q) => $q->where('products.is_veg', true))
                    ->when($mealPeriod, fn ($q) => $this->scopeToMeal($q, $mealPeriod))
                    ->whereNotIn('id', array_merge($exclude, $items->pluck('id')->all()) ?: [0])
                    ->latest('id')
                    ->limit(min(100, ($limit - $items->count()) * 4))
                    ->get(), $location)
                    ->take($limit - $items->count())
            )->values();
        }

        $this->withCardRelations($items);

        $popularReason = $mealPeriod ? MealTimes::popularReason($mealPeriod) : MealTimes::FALLBACK_LABEL;

        return $items->each(fn (Product $p) => $p->setAttribute('recommendation_reason', $popularReason));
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
        $together = array_keys($this->coOccurrence([$productId], $limit * 2));

        return $this->availableProducts()
            ->whereIn('id', $together ?: [0])
            ->get()
            ->sortBy(fn (Product $p) => array_search($p->id, $together, true))
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * "Frequently bought together" across all customers: for the given
     * products, how many past orders (excluding cancelled/failed ones) also
     * contained each other product, strongest first.
     *
     * @param  list<int>  $productIds
     * @return array<int, int> product id => number of shared orders
     */
    public function coOccurrence(array $productIds, int $limit = 20, ?int $restaurantId = null, ?int $storeId = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $orderIds = OrderItem::query()
            ->whereIn('product_id', $productIds)
            ->whereHas('order', fn ($q) => $q->whereNotIn('status', self::EXCLUDED_ORDER_STATUSES))
            ->latest('id')
            ->limit(1000)
            ->pluck('order_id')
            ->unique()
            ->values();

        if ($orderIds->isEmpty()) {
            return [];
        }

        return OrderItem::query()
            ->whereIn('order_items.order_id', $orderIds)
            ->whereNotIn('order_items.product_id', $productIds)
            ->when($restaurantId || $storeId, fn ($q) => $q
                ->join('products', 'products.id', '=', 'order_items.product_id')
                ->when($restaurantId, fn ($p) => $p->where('products.restaurant_id', $restaurantId))
                ->when($storeId, fn ($p) => $p->where('products.store_id', $storeId)))
            ->selectRaw('order_items.product_id as product_id, COUNT(DISTINCT order_items.order_id) as together')
            ->groupBy('order_items.product_id')
            ->orderByDesc('together')
            ->limit($limit)
            ->pluck('together', 'product_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * AI cart suggestions ("frequently bought together" for the cart).
     *
     * Ranks products from the cart's own restaurant/store by how often other
     * customers ordered them with what is already in the cart, boosts items
     * this customer adds habitually, and tops up with the outlet's popular
     * items from categories the cart does not have yet (drinks with a main,
     * and so on). Items already in the cart, unavailable items and outlets
     * that cannot deliver right now are never suggested.
     *
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return array{items: list<Product>, reason: string, source: string}
     */
    public function cartSuggestions(User $user, string $cartType, int $limit = 10, ?array $location = null): array
    {
        $cartType = $cartType === 'grocery' ? 'grocery' : 'food';

        if (! $this->isEnabled()) {
            return ['items' => [], 'reason' => 'Recommendations are currently disabled.', 'source' => 'disabled'];
        }

        $cart = Cart::query()
            ->where('user_id', $user->id)
            ->where('cart_type', $cartType)
            ->with('items.product:id,name,restaurant_id,store_id,category_id')
            ->first();

        $products = $cart?->items->pluck('product')->filter() ?? collect();
        if ($products->isEmpty()) {
            return ['items' => [], 'reason' => 'Add items to your cart to see suggestions.', 'source' => 'empty'];
        }

        $inCart = $products->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $restaurantId = $cartType === 'food' ? ($products->first()->restaurant_id ?: null) : null;
        $storeId = $cartType === 'grocery' ? ($products->pluck('store_id')->filter()->first() ?: null) : null;
        $names = $products->pluck('name', 'id');

        /** @var array<int, float> $scores */
        $scores = [];
        /** @var array<int, string> $reasons */
        $reasons = [];

        // 1. Frequently bought together with the cart's items.
        $together = $this->coOccurrence($inCart, 30, $restaurantId, $storeId);
        foreach ($together as $productId => $count) {
            $scores[$productId] = 2 + min(6, $count);
        }
        if ($together) {
            // Name the cart item each suggestion pairs with most strongly.
            $pairs = OrderItem::query()
                ->whereIn('product_id', $inCart)
                ->whereIn('order_id', OrderItem::query()->whereIn('product_id', array_keys($together))->select('order_id'))
                ->get(['order_id', 'product_id']);
            $partners = OrderItem::query()
                ->whereIn('order_id', $pairs->pluck('order_id')->unique())
                ->whereIn('product_id', array_keys($together))
                ->get(['order_id', 'product_id']);
            $cartItemsByOrder = $pairs->groupBy('order_id');
            foreach ($partners->groupBy('product_id') as $productId => $rows) {
                $partner = $rows->flatMap(fn ($row) => $cartItemsByOrder->get($row->order_id, collect())->pluck('product_id'))
                    ->countBy()->sortDesc()->keys()->first();
                $reasons[(int) $productId] = $partner && isset($names[$partner])
                    ? 'Often ordered with '.$names[$partner]
                    : 'Frequently bought together';
            }
        }

        // 2. Items this customer adds habitually from the same outlet.
        $history = $this->purchaseHistory($user)->where('order_type', $cartType)->whereNotIn('product_id', $inCart);
        foreach ($history->groupBy('product_id') as $productId => $rows) {
            $times = $rows->pluck('order_id')->unique()->count();
            $scores[(int) $productId] = ($scores[(int) $productId] ?? 0) + 1 + min(3, $times);
            if (! isset($reasons[(int) $productId]) || $times > 1) {
                $reasons[(int) $productId] = $times > 1 ? 'You usually add this' : 'You ordered this before';
            }
        }

        $source = $together ? 'frequently_bought_together' : 'personal';

        // A cart holds one vendor's items, so every suggestion must come from
        // that vendor too (an outlet id alone is missing on some products).
        $vendorId = $cart->vendor_id ? (int) $cart->vendor_id : null;
        $outletScope = fn ($q) => $q
            ->when($vendorId, fn ($p) => $p->where('products.vendor_id', $vendorId))
            ->when($restaurantId, fn ($p) => $p->where('products.restaurant_id', $restaurantId))
            ->when($storeId, fn ($p) => $p->where('products.store_id', $storeId));

        $ranked = $scores
            ? $this->orderable(
                $this->availableProducts($cartType)
                    ->where($outletScope)
                    ->whereIn('id', array_keys($scores))
                    ->whereNotIn('id', $inCart)
                    ->get(),
                $location,
            )->sortByDesc(fn (Product $p) => $scores[$p->id] ?? 0)->take($limit)->values()
            : collect();

        // 3. Top up: the outlet's popular items from categories the cart lacks.
        if ($ranked->count() < $limit && ($vendorId || $restaurantId || $storeId)) {
            $cartCategories = $products->pluck('category_id')->filter()->unique()->all();
            $popularity = OrderItem::query()
                ->whereHas('order', fn ($q) => $q->where('order_type', $cartType)
                    ->where('created_at', '>=', now()->subDays(60))
                    ->whereNotIn('status', self::EXCLUDED_ORDER_STATUSES))
                ->selectRaw('product_id, COUNT(*) as c')
                ->groupBy('product_id')
                ->orderByDesc('c')
                ->limit(500)
                ->pluck('c', 'product_id');

            $topUp = $this->orderable(
                $this->availableProducts($cartType)
                    ->where($outletScope)
                    ->whereNotIn('id', array_merge($inCart, $ranked->pluck('id')->all()))
                    ->limit(60)
                    ->get(),
                $location,
            )->sortByDesc(fn (Product $p) => [
                $p->category_id && ! in_array($p->category_id, $cartCategories, false) ? 1 : 0,
                (int) ($popularity[$p->id] ?? 0),
                (int) $p->is_featured,
            ])->take($limit - $ranked->count())->each(function (Product $p) use (&$reasons, $cartCategories, $cartType) {
                $reasons[$p->id] = $p->category_id && ! in_array($p->category_id, $cartCategories, false)
                    ? ($cartType === 'food' ? 'Complete your meal' : 'Goes well with your basket')
                    : 'Popular here';
            });

            if ($topUp->isNotEmpty()) {
                $source = $ranked->isEmpty() ? 'popular' : $source;
                $ranked = $ranked->concat($topUp)->values();
            }
        }

        $ranked->each(function (Product $p) use ($reasons, $scores) {
            $p->setAttribute('recommendation_reason', $reasons[$p->id] ?? 'Popular here');
            $p->setAttribute('recommendation_score', round($scores[$p->id] ?? 0, 2));
        });
        $this->withCardRelations($ranked);

        $reason = match ($source) {
            'frequently_bought_together' => 'Customers who ordered these also added',
            'personal' => 'Based on what you usually add',
            default => $cartType === 'food' ? 'Complete your meal' : 'You might also need',
        };

        return ['items' => $ranked->all(), 'reason' => $reason, 'source' => $ranked->isEmpty() ? 'none' : $source];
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
    public function getProactiveSuggestions(User $user, ?array $location = null, bool $vegOnly = false): array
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
                'items' => array_slice($this->recommend($user, 'food', 4, null, $location, $vegOnly)['items'], 0, 4),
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

        // Personalised ride: a trip the customer usually takes around now, or
        // the way back from their last ride.
        $patterns = $this->ridePatterns();
        $ride = collect($patterns->rideSuggestions($user, $location, 3))
            ->first(fn (array $s) => in_array($s['type'], ['usual_time', 'return_trip'], true));
        if ($ride && ! ($commute && $period === 'breakfast')) {
            $cards[] = [
                'type' => 'ride_suggestion',
                'title' => $ride['type'] === 'return_trip' ? 'Heading back?' : 'Ride to '.$ride['label'].'?',
                'body' => $ride['reason'].'. Book in one tap.',
                'items' => [],
                'action' => [
                    'type' => 'book_ride',
                    'label' => 'Book ride',
                    'destination' => ['address' => $ride['address'], 'latitude' => $ride['latitude'], 'longitude' => $ride['longitude']],
                ],
            ];
        }

        // Cross-vertical: delivery timing from ride habits.
        $timing = $patterns->deliveryTiming($user);
        if ($timing && ($timing['away_now'] || $timing['arriving_home_soon'])) {
            $cards[] = [
                'type' => 'delivery_timing',
                'title' => $timing['away_now'] ? 'Out right now?' : 'Almost home?',
                'body' => $timing['message'],
                'items' => [],
                'action' => $timing['away_now']
                    ? ['type' => 'browse', 'vertical' => 'grocery', 'label' => 'Schedule groceries']
                    : ['type' => 'browse', 'vertical' => 'food', 'label' => 'Order dinner'],
                'preferred_window' => $timing['preferred_window'],
            ];
        }

        // Offers the customer can actually redeem.
        $offer = app(OfferSuggestionService::class)->suggestionsFor($user, null, null, 1)[0] ?? null;
        if ($offer) {
            $offerVertical = in_array($offer['service'], ['food', 'grocery'], true) ? $offer['service'] : 'food';
            $cards[] = [
                'type' => 'offer',
                'title' => $offer['name'] ?: 'Offer for you',
                'body' => $offer['message'],
                'items' => [],
                'code' => $offer['code'],
                'action' => $offer['service'] === 'rides'
                    ? ['type' => 'book_ride', 'label' => 'Book a ride']
                    : ['type' => 'browse', 'vertical' => $offerVertical, 'label' => 'Use '.$offer['code']],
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

        $meal = $this->recommend($user, 'food', 6, null, $location, $vegOnly);
        if ($meal['items']) {
            $cards[] = [
                'type' => 'meal_time',
                'title' => MealTimes::CARD_TITLES[$meal['meal_period']],
                'body' => $meal['label'],
                'items' => $meal['items'],
                'meal_period' => $meal['meal_period'],
                'matched_meal' => $meal['matched_meal'],
                'period_ends_at' => $meal['period_ends_at'],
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

    /**
     * Ride habits. A fresh instance per call: it caches the customer's ride
     * history, which must not outlive one computation (controllers, and so
     * this service, can be reused across requests).
     */
    public function ridePatterns(): RidePatternService
    {
        return app(RidePatternService::class);
    }
}
