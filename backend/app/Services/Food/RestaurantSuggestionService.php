<?php

namespace App\Services\Food;

use App\Models\FavouriteRestaurant;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\MealTimes;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Ranks the serviceable restaurants of the Food home's "Recommended for you"
 * grid. Personal signals come first (restaurants the customer ordered from or
 * saved, cuisines they keep coming back to, kitchens behind the dishes the AI
 * engine picked for them), then the time of day (kitchens with dishes tagged
 * for the current meal), and finally neighbourhood signals (popular in the
 * last 30 days, near and fast, rated, featured) so the grid is always topped
 * up to {@see self::LIMIT} restaurants, for guests too.
 *
 * It only ranks the collection it is handed (already zone-filtered and with
 * the browsing ETA attached), so a suggestion can never leak an outlet that
 * cannot deliver. Every signal is one grouped query, never one per restaurant.
 *
 * Each returned restaurant carries `suggestion_reason` (a short customer
 * label, e.g. "You ordered here before") and `suggestion_type` (the signal
 * behind it: ordered, favourite, cuisine, taste, meal, popular, nearby or
 * top_rated / featured).
 */
class RestaurantSuggestionService
{
    public const LIMIT = 9;

    public const POPULAR_WINDOW_DAYS = 30;

    /** Order statuses that never count as a real order. */
    private const EXCLUDED_ORDER_STATUSES = ['CANCELLED', 'REJECTED', 'FAILED', 'PAYMENT_FAILED', 'cancelled', 'rejected', 'failed', 'payment_failed'];

    /** Signals that come from the customer's own behaviour. */
    private const PERSONAL_TYPES = ['ordered', 'favourite', 'cuisine', 'taste'];

    /** A restaurant whose ETA is at most this many minutes is "near & fast". */
    private const FAST_MINUTES = 30;

    /**
     * @param  Collection<int, Restaurant>  $restaurants  serviceable restaurants, ETA attached
     * @param  array<int, int|string>  $tastePickRestaurantIds  restaurants behind the AI engine's dish picks
     * @return Collection<int, Restaurant>
     */
    public function suggest(
        Collection $restaurants,
        ?User $user,
        array $tastePickRestaurantIds = [],
        int $limit = self::LIMIT,
        ?CarbonInterface $at = null,
    ): Collection {
        $restaurants = $restaurants->filter(fn ($r) => $r instanceof Restaurant)->values();

        if ($restaurants->isEmpty() || $limit < 1) {
            return collect();
        }

        $ids = $restaurants->pluck('id')->map(fn ($id) => (int) $id)->all();
        $period = MealTimes::periodAt($at ?? now(MealTimes::timezone()));

        $popularity = $this->recentOrderCounts($ids);
        $mealDishes = $this->mealDishCounts($ids, $period);

        $ordered = collect();
        $favourites = collect();
        $cuisineAffinity = collect();

        if ($user) {
            $ordered = $this->customerOrderStats($user);
            $favourites = FavouriteRestaurant::query()
                ->where('user_id', $user->id)
                ->pluck('restaurant_id')
                ->map(fn ($id) => (int) $id);
            $cuisineAffinity = $this->cuisineAffinity($ordered, $favourites);
        }

        $tastePicks = collect($tastePickRestaurantIds)->map(fn ($id) => (int) $id)->flip();
        $favouriteSet = $favourites->flip();
        $recentCutoff = now()->subDays(14);

        $ranked = $restaurants->map(function (Restaurant $restaurant, int $position) use (
            $popularity, $mealDishes, $ordered, $favouriteSet, $cuisineAffinity, $tastePicks, $period, $recentCutoff
        ) {
            $id = (int) $restaurant->id;
            /** @var array<string, array{points: float, reason: string}> $signals */
            $signals = [];

            if ($favouriteSet->has($id)) {
                $signals['favourite'] = ['points' => 6.0, 'reason' => 'In your favourites'];
            }

            if ($stats = $ordered->get($id)) {
                $count = (int) $stats['orders'];
                $recent = $stats['last_at'] !== null && Carbon::parse($stats['last_at'])->greaterThanOrEqualTo($recentCutoff);
                $signals['ordered'] = [
                    'points' => 5.0 + min(3, $count - 1) + ($recent ? 1.0 : 0.0),
                    'reason' => $count > 1 ? "You've ordered here {$count} times" : 'You ordered here before',
                ];
            }

            if (! isset($signals['ordered']) && ! isset($signals['favourite']) && $cuisineAffinity->isNotEmpty()) {
                $shared = collect($this->cuisineTokens($restaurant->cuisine_type))
                    ->filter(fn (string $token) => $cuisineAffinity->has($token))
                    ->sortByDesc(fn (string $token) => $cuisineAffinity->get($token))
                    ->values();

                if ($shared->isNotEmpty()) {
                    $signals['cuisine'] = [
                        'points' => 2.5 + min(1.5, ($shared->count() - 1) * 0.75),
                        'reason' => 'Because you like '.Str::title($shared->first()),
                    ];
                }
            }

            if ($tastePicks->has($id)) {
                $signals['taste'] = ['points' => 2.0, 'reason' => 'Has dishes you love'];
            }

            $dishes = (int) $mealDishes->get($id, 0);
            if ($dishes > 0) {
                $signals['meal'] = [
                    'points' => 1.5 * min(1, $dishes / 3),
                    'reason' => 'Great for '.mb_strtolower(MealTimes::NAMES[$period]),
                ];
            }

            $orders = (int) $popularity->get($id, 0);
            if ($orders > 0) {
                $signals['popular'] = [
                    'points' => min(2.5, log(1 + $orders, 2) * 0.8),
                    'reason' => 'Popular near you',
                ];
            }

            $eta = data_get($restaurant->getAttribute('delivery_eta'), 'max_minutes');
            if (is_numeric($eta)) {
                $signals['nearby'] = [
                    'points' => max(0.0, min(1.5, (75 - (float) $eta) / 30)),
                    'reason' => (float) $eta <= self::FAST_MINUTES ? 'Near & fast' : 'Delivers to you',
                ];
            }

            $ratingCount = (int) $restaurant->getAttribute('rating_count');
            if ($ratingCount > 0) {
                $rating = (float) $restaurant->getAttribute('rating');
                $signals['top_rated'] = [
                    'points' => max(0.0, ($rating - 3) / 2),
                    'reason' => 'Rated '.number_format($rating, 1),
                ];
            }

            if ($restaurant->is_featured) {
                $signals['featured'] = ['points' => 0.5, 'reason' => 'Featured on Vooket'];
            }

            $score = array_sum(array_column($signals, 'points'));

            // A kitchen outside its opening hours still delivers later, but
            // it never outranks one the customer can order from right now.
            if (! $restaurant->is_open_now) {
                $score -= 20;
            }

            [$type, $reason] = $this->strongestSignal($signals);

            return ['restaurant' => $restaurant, 'score' => $score, 'position' => $position, 'type' => $type, 'reason' => $reason];
        });

        return $ranked
            ->sort(fn (array $a, array $b) => [$b['score'], $a['position']] <=> [$a['score'], $b['position']])
            ->take($limit)
            ->map(function (array $row) {
                $restaurant = $row['restaurant'];
                $restaurant->setAttribute('suggestion_type', $row['type']);
                $restaurant->setAttribute('suggestion_reason', $row['reason']);

                return $restaurant;
            })
            ->values();
    }

    /**
     * The label shown under a suggestion: the strongest personal signal when
     * there is one (it explains why the card is there), otherwise the
     * strongest neighbourhood signal.
     *
     * @param  array<string, array{points: float, reason: string}>  $signals
     * @return array{0: string|null, 1: string|null}
     */
    private function strongestSignal(array $signals): array
    {
        $personal = array_intersect_key($signals, array_flip(self::PERSONAL_TYPES));
        $pool = $personal !== [] ? $personal : array_filter($signals, fn (array $s) => $s['points'] > 0);

        if ($pool === []) {
            return [null, null];
        }

        uasort($pool, fn (array $a, array $b) => $b['points'] <=> $a['points']);
        $type = (string) array_key_first($pool);

        return [$type, $pool[$type]['reason']];
    }

    /**
     * Real (non-cancelled) food orders per restaurant in the popularity window.
     *
     * @param  list<int>  $ids
     * @return Collection<int, int>
     */
    private function recentOrderCounts(array $ids): Collection
    {
        return Order::query()
            ->where('order_type', 'food')
            ->whereIn('restaurant_id', $ids)
            ->whereNotIn('status', self::EXCLUDED_ORDER_STATUSES)
            ->where('created_at', '>=', now()->subDays(self::POPULAR_WINDOW_DAYS))
            ->groupBy('restaurant_id')
            ->selectRaw('restaurant_id, COUNT(*) as orders')
            ->pluck('orders', 'restaurant_id')
            ->mapWithKeys(fn ($orders, $id) => [(int) $id => (int) $orders]);
    }

    /**
     * Live dishes per restaurant tagged for the current meal period.
     *
     * @param  list<int>  $ids
     * @return Collection<int, int>
     */
    private function mealDishCounts(array $ids, string $period): Collection
    {
        return Product::query()
            ->where('type', 'food')
            ->where('is_active', true)
            ->where('is_available', true)
            ->whereIn('restaurant_id', $ids)
            ->whereJsonContains('meal_times', $period)
            ->groupBy('restaurant_id')
            ->selectRaw('restaurant_id, COUNT(*) as dishes')
            ->pluck('dishes', 'restaurant_id')
            ->mapWithKeys(fn ($dishes, $id) => [(int) $id => (int) $dishes]);
    }

    /**
     * The customer's real food orders per restaurant (any zone, so cuisine
     * taste carries over when they move).
     *
     * @return Collection<int, array{orders: int, last_at: string|null}>
     */
    private function customerOrderStats(User $user): Collection
    {
        return Order::query()
            ->where('user_id', $user->id)
            ->where('order_type', 'food')
            ->whereNotNull('restaurant_id')
            ->whereNotIn('status', self::EXCLUDED_ORDER_STATUSES)
            ->groupBy('restaurant_id')
            ->selectRaw('restaurant_id, COUNT(*) as orders, MAX(created_at) as last_at')
            ->orderByDesc('orders')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->restaurant_id => ['orders' => (int) $row->orders, 'last_at' => $row->last_at]]);
    }

    /**
     * Cuisine token => weight, from the restaurants the customer ordered from
     * (weighted by order count) and saved.
     *
     * @param  Collection<int, array{orders: int, last_at: string|null}>  $ordered
     * @param  Collection<int, int>  $favourites
     * @return Collection<string, float>
     */
    private function cuisineAffinity(Collection $ordered, Collection $favourites): Collection
    {
        $weights = $ordered->map(fn (array $stats) => (float) $stats['orders']);
        foreach ($favourites as $id) {
            $weights[$id] = ($weights[$id] ?? 0) + 2.0;
        }

        if ($weights->isEmpty()) {
            return collect();
        }

        $cuisines = Restaurant::withTrashed()
            ->whereIn('id', $weights->keys()->all())
            ->pluck('cuisine_type', 'id');

        $affinity = [];
        foreach ($cuisines as $id => $cuisine) {
            foreach ($this->cuisineTokens($cuisine) as $token) {
                $affinity[$token] = ($affinity[$token] ?? 0) + (float) ($weights[(int) $id] ?? 0);
            }
        }

        return collect($affinity)->sortDesc();
    }

    /**
     * "North Indian, Biryani & Mughlai" => ['north indian', 'biryani', 'mughlai'].
     *
     * @return list<string>
     */
    private function cuisineTokens(mixed $cuisine): array
    {
        $parts = preg_split('/\s*(?:,|\/|\||&|\+|\band\b)\s*/i', mb_strtolower(trim((string) $cuisine))) ?: [];

        return array_values(array_unique(array_filter(array_map('trim', $parts), fn (string $p) => $p !== '' && mb_strlen($p) > 1)));
    }
}
