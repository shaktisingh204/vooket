<?php

namespace App\Services\Food;

use App\Models\Coupon;
use App\Models\FavouriteRestaurant;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantOpenSubscription;
use App\Models\Review;
use App\Models\User;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\RestaurantOperatingHoursService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Customer-facing restaurant and dish fields computed from real data for the
 * food listing, restaurant detail and menu payloads: opening status labels,
 * offers from applicable coupons, rating labels, feature chips and dish
 * badges derived from order history, and the header photo carousel.
 *
 * Nothing here is invented: a chip or badge is only present when the order
 * history supports it, and an offer only when an active coupon applies.
 */
class RestaurantInsightsService
{
    public const CHIP_ON_TIME = 'On-time preparation';

    public const CHIP_FREQUENTLY_REORDERED = 'Frequently reordered';

    public const LABEL_HIGHLY_REORDERED = 'Highly reordered';

    /**
     * Review statuses customers can see. Every customer review is published
     * as soon as it is written; only platform moderation can hide one.
     *
     * @var list<string>
     */
    public const VISIBLE_REVIEW_STATUSES = ['approved', 'published'];

    public function __construct(private RestaurantOpeningSchedule $schedule) {}

    /**
     * Attach the listing/detail fields to each restaurant.
     *
     * @param  iterable<int, Restaurant>  $restaurants
     * @param  array{serviceable?: bool|null, user?: User|null, detail?: bool}  $context
     *                                                                                    `serviceable` null means the customer location is unknown.
     */
    public function decorateRestaurants(iterable $restaurants, array $context = []): void
    {
        $restaurants = collect($restaurants)->filter(fn ($r) => $r instanceof Restaurant)->values();

        if ($restaurants->isEmpty()) {
            return;
        }

        $ids = $restaurants->pluck('id')->map(fn ($id) => (int) $id)->all();
        $stats = $this->restaurantStats($ids);
        $reviewTotals = $this->visibleReviewTotals($ids);
        $coupons = $this->activeFoodCoupons();
        $photos = $this->dishPhotos($restaurants, $stats);
        $signatureDishes = $this->signatureDishes($restaurants, $stats);
        $detail = (bool) ($context['detail'] ?? false);
        $serviceable = $context['serviceable'] ?? null;
        $user = $context['user'] ?? null;
        $subscribed = $user
            ? RestaurantOpenSubscription::where('user_id', $user->id)->whereIn('restaurant_id', $ids)->pluck('restaurant_id')->map(fn ($id) => (int) $id)->all()
            : [];
        $favourites = $user
            ? FavouriteRestaurant::where('user_id', $user->id)->whereIn('restaurant_id', $ids)->pluck('restaurant_id')->map(fn ($id) => (int) $id)->all()
            : [];

        foreach ($restaurants as $restaurant) {
            $id = (int) $restaurant->id;
            $status = $this->schedule->status($restaurant);
            $eta = is_array($restaurant->getAttribute('delivery_eta')) ? $restaurant->getAttribute('delivery_eta') : null;
            $offers = $this->offersFor($restaurant, $coupons);
            $ratingCount = $reviewTotals[$id]['count'] ?? 0;

            $restaurant->mergeCasts(['rating' => 'float', 'rating_count' => 'integer']);

            $restaurant->setAttribute('opens_at_label', $status['opens_at_label']);
            $restaurant->setAttribute('next_opens_at', $status['opens_at']);
            $restaurant->setAttribute('closes_in_minutes', $status['closes_in_minutes']);
            $restaurant->setAttribute('closing_soon', $status['closing_soon']);
            $restaurant->setAttribute('serviceable', $serviceable);
            $restaurant->setAttribute('delivering', $status['is_open_now']
                && $serviceable !== false
                && $this->vendorAccepting($restaurant));
            $restaurant->setAttribute('locality', $this->locality($restaurant));
            $restaurant->setAttribute('eta_min', $eta['min_minutes'] ?? null);
            $restaurant->setAttribute('eta_max', $eta['max_minutes'] ?? null);
            $restaurant->setAttribute('rating', $ratingCount > 0 ? $reviewTotals[$id]['average'] : 0.0);
            $restaurant->setAttribute('rating_count', $ratingCount);
            $restaurant->setAttribute('rating_count_label', self::ratingCountLabel($ratingCount));
            $restaurant->setAttribute('is_pure_veg', (bool) $restaurant->is_veg);
            $restaurant->setAttribute('best_offer_label', $offers[0]['title'] ?? null);
            $restaurant->setAttribute('offers_count', count($offers));
            $restaurant->setAttribute('offers', $offers);
            $restaurant->setAttribute('feature_chips', $this->featureChips($restaurant, $stats[$id] ?? null));
            $restaurant->setAttribute('photos', array_column($photos[$id] ?? [], 'url'));
            $restaurant->setAttribute('photo_items', $photos[$id] ?? []);
            $restaurant->setAttribute('signature_dish', $signatureDishes[$id] ?? null);
            $restaurant->setAttribute('supports_scheduling', $this->schedule->supportsScheduling($restaurant));
            // Null for a guest: "unknown", so a cached guest listing never
            // un-bookmarks the account's saved restaurants after sign-in.
            $restaurant->setAttribute('is_favourite', $user ? in_array($id, $favourites, true) : null);

            if ($detail) {
                $restaurant->setAttribute('schedule_slots', $this->schedule->scheduleSlots($restaurant));
                $restaurant->setAttribute('notify_subscribed', in_array($id, $subscribed, true));
            }
        }
    }

    /**
     * Every coupon a customer can use at this restaurant right now (its own
     * coupons and the platform's food coupons), best first: the list behind
     * the restaurant page's "Offers" sheet.
     *
     * @return list<array<string, mixed>>
     */
    public function restaurantOffers(Restaurant $restaurant): array
    {
        return $this->offersFor($restaurant, $this->activeFoodCoupons());
    }

    /**
     * Attach the dish badges (reorder bar, bestseller, spicy, discount,
     * coupon eligibility) to a restaurant's menu products.
     *
     * @param  iterable<int, Product>  $products
     */
    public function decorateProducts(Restaurant $restaurant, iterable $products): void
    {
        $products = collect($products)->filter(fn ($p) => $p instanceof Product)->values();

        if ($products->isEmpty()) {
            return;
        }

        $stats = $this->productStats((int) $restaurant->id);
        $bestsellers = $this->bestsellerIds($stats);
        $topReordered = $this->topReorderedIds($stats);
        $minCustomers = (int) config('orders.insights.dish_min_customers', 3);
        $highlyReordered = (float) config('orders.insights.dish_highly_reordered_ratio', 0.25);

        foreach ($products as $product) {
            $row = $stats[(int) $product->id] ?? ['customers' => 0, 'repeat_customers' => 0, 'units' => 0];
            $ratio = $row['customers'] > 0 ? round($row['repeat_customers'] / $row['customers'], 2) : 0.0;
            $price = (float) $product->price;
            // Customer scale: a marked-up dish has a marked-up original price.
            $customerCompare = $product->customerCompareAtPrice();
            $compareAt = $customerCompare === null ? null : (float) $customerCompare;
            $originalPrice = ($compareAt !== null && $compareAt > $price) ? round($compareAt, 2) : null;
            $discount = $originalPrice !== null ? (int) round(($originalPrice - $price) / $originalPrice * 100) : 0;
            $meta = is_array($product->meta) ? $product->meta : [];

            $isHighlyReordered = ($row['customers'] >= $minCustomers && $ratio >= $highlyReordered)
                || in_array((int) $product->id, $topReordered, true);

            $product->setAttribute('reorder_ratio', $ratio);
            $product->setAttribute('repeat_customers', $row['repeat_customers']);
            $product->setAttribute('is_highly_reordered', $isHighlyReordered);
            $product->setAttribute('reorder_label', $isHighlyReordered ? self::LABEL_HIGHLY_REORDERED : null);
            $product->setAttribute('original_price', $originalPrice);
            $product->setAttribute('discount_percent', $discount);
            $product->setAttribute('is_spicy', $this->isSpicy($meta));
            // Order history (top sellers) or an explicit bestseller flag; the
            // vendor's "featured" toggle is a promotion, not sales data.
            $product->setAttribute('is_bestseller', (bool) ($meta['is_bestseller'] ?? false)
                || in_array((int) $product->id, $bestsellers, true));
            // The same flag CouponService honours at checkout: an excluded
            // dish is left out of the amount a coupon discounts.
            $product->setAttribute('coupon_eligible', $product->isCouponEligible());
        }
    }

    /**
     * "By 100+", "By 6K+": the review count bucketed for display.
     */
    public static function ratingCountLabel(int $count): ?string
    {
        if ($count <= 0) {
            return null;
        }

        if ($count >= 1000) {
            return 'By '.intdiv($count, 1000).'K+';
        }

        if ($count >= 100) {
            return 'By '.(intdiv($count, 100) * 100).'+';
        }

        if ($count >= 10) {
            return 'By '.(intdiv($count, 10) * 10).'+';
        }

        return 'By '.$count;
    }

    /**
     * Customer-facing title of a coupon, e.g. "Flat ₹150 OFF above ₹349" or
     * "30% OFF up to ₹75 above ₹199".
     */
    public static function offerTitle(Coupon $coupon): string
    {
        $min = (float) $coupon->min_order_amount;
        $above = $min > 0 ? ' above '.self::rupees($min) : '';

        return match ($coupon->type) {
            'percentage' => self::number((float) $coupon->value).'% OFF'
                .(($coupon->max_discount !== null && (float) $coupon->max_discount > 0) ? ' up to '.self::rupees((float) $coupon->max_discount) : '')
                .$above,
            'shipping' => 'Free delivery'.$above,
            default => 'Flat '.self::rupees((float) $coupon->value).' OFF'.$above,
        };
    }

    /**
     * @param  Collection<int, Coupon>  $coupons
     * @return list<array<string, mixed>>
     */
    private function offersFor(Restaurant $restaurant, Collection $coupons): array
    {
        $vendorId = (int) $restaurant->vendor_id;
        $zoneId = $restaurant->relationLoaded('vendor') ? $restaurant->vendor?->zone_id : null;
        $now = now();

        return $coupons
            ->filter(function (Coupon $coupon) use ($vendorId, $zoneId, $now) {
                if ($coupon->vendor_id !== null && (int) $coupon->vendor_id !== $vendorId) {
                    return false;
                }

                // Item- or category-restricted platform coupons are not
                // restaurant offers.
                if ($coupon->vendor_id === null && ($coupon->product_ids || $coupon->category_ids)) {
                    return false;
                }

                // Same time-of-day / weekday rules CouponService applies at
                // checkout: a lunch-only coupon is not an offer at night.
                if (! $this->couponValidNow($coupon, $now)) {
                    return false;
                }

                if ($coupon->zone_ids && ($zoneId === null || ! in_array((int) $zoneId, array_map('intval', explode(',', $coupon->zone_ids)), true))) {
                    return false;
                }

                return true;
            })
            ->sortByDesc(fn (Coupon $coupon) => $this->headlineValue($coupon))
            ->map(fn (Coupon $coupon) => [
                'id' => (int) $coupon->id,
                'title' => self::offerTitle($coupon),
                'headline' => self::offerHeadline($coupon),
                'description' => $this->offerDescription($coupon),
                'subtitle' => $coupon->description ? trim((string) $coupon->description) : null,
                'terms' => $this->offerTerms($coupon),
                'code' => (string) $coupon->code,
                'type' => (string) $coupon->type,
                'value' => (float) $coupon->value,
                'max_discount' => $coupon->max_discount !== null ? (float) $coupon->max_discount : null,
                'min_order_amount' => (float) $coupon->min_order_amount,
                'first_order_only' => (bool) $coupon->first_order_only,
                'expires_at' => $coupon->expires_at?->toIso8601String(),
                'valid_till_label' => $this->validTillLabel($coupon),
                'is_restaurant_offer' => $coupon->vendor_id !== null,
            ])
            ->values()
            ->all();
    }

    /**
     * Mirrors CouponService::validateTimeWindow / validateDayOfWeek.
     */
    private function couponValidNow(Coupon $coupon, \DateTimeInterface $now): bool
    {
        if ($coupon->day_of_week && $coupon->day_of_week !== 'all' && (string) $now->format('w') !== (string) $coupon->day_of_week) {
            return false;
        }

        if (! $coupon->time_start || ! $coupon->time_end) {
            return true;
        }

        $current = $now->format('H:i:s');
        $start = (string) $coupon->time_start;
        $end = (string) $coupon->time_end;

        return $start <= $end
            ? ($current >= $start && $current <= $end)
            : ($current >= $start || $current <= $end);
    }

    /**
     * The offer's headline without the minimum order: "50% OFF up to ₹100",
     * "Flat ₹20 OFF", "Free delivery".
     */
    public static function offerHeadline(Coupon $coupon): string
    {
        return match ($coupon->type) {
            'percentage' => self::number((float) $coupon->value).'% OFF'
                .(($coupon->max_discount !== null && (float) $coupon->max_discount > 0) ? ' up to '.self::rupees((float) $coupon->max_discount) : ''),
            'shipping' => 'Free delivery',
            default => 'Flat '.self::rupees((float) $coupon->value).' OFF',
        };
    }

    /**
     * "On orders above ₹100 · valid till 28 Dec 2028" (each part only when
     * the coupon has it).
     */
    private function offerTerms(Coupon $coupon): ?string
    {
        $parts = [];
        $min = (float) $coupon->min_order_amount;

        if ($min > 0) {
            $parts[] = 'On orders above '.self::rupees($min);
        }

        if ($coupon->first_order_only) {
            $parts[] = 'first order only';
        }

        if ($till = $this->validTillLabel($coupon)) {
            $parts[] = 'valid till '.$till;
        }

        if ($parts === []) {
            return null;
        }

        return ucfirst(implode(' · ', $parts));
    }

    /**
     * The expiry date in the business timezone, "28 Dec 2028".
     */
    private function validTillLabel(Coupon $coupon): ?string
    {
        if (! $coupon->expires_at) {
            return null;
        }

        return $coupon->expires_at->copy()->setTimezone($this->schedule->timezone())->format('j M Y');
    }

    private function offerDescription(Coupon $coupon): string
    {
        $parts = [];

        if ($coupon->description) {
            $parts[] = trim((string) $coupon->description);
        }

        if ($coupon->first_order_only) {
            $parts[] = 'Valid on your first order';
        }

        $parts[] = 'Use code '.$coupon->code;

        return implode(' | ', $parts);
    }

    /**
     * Rough customer value of a coupon on a typical ₹500 basket, used only to
     * pick the restaurant's best offer.
     */
    private function headlineValue(Coupon $coupon): float
    {
        return match ($coupon->type) {
            'percentage' => min(
                500 * (float) $coupon->value / 100,
                $coupon->max_discount !== null && (float) $coupon->max_discount > 0 ? (float) $coupon->max_discount : PHP_FLOAT_MAX
            ),
            'shipping' => 1.0,
            default => (float) $coupon->value,
        };
    }

    /**
     * Active, started, unexpired, not exhausted food (or all-service) coupons.
     *
     * @return Collection<int, Coupon>
     */
    private function activeFoodCoupons(): Collection
    {
        $now = now();

        return Coupon::query()
            ->where('is_active', true)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->where(fn ($q) => $q->whereNull('usage_limit')->orWhereColumn('total_uses', '<', 'usage_limit'))
            ->where(fn ($q) => $q->whereNull('service')->orWhereIn('service', ['food', 'all']))
            ->limit(200)
            ->get();
    }

    /**
     * @param  array{avg_prep_minutes: float|null, prep_samples: int, customers: int, repeat_customers: int}|null  $stats
     * @return list<string>
     */
    private function featureChips(Restaurant $restaurant, ?array $stats): array
    {
        if ($stats === null) {
            return [];
        }

        $chips = [];
        $promised = $restaurant->avg_prep_time_min === null
            ? RestaurantOperatingHoursService::DEFAULT_PREPARATION_TIME_MIN
            : (float) $restaurant->avg_prep_time_min;

        if ($stats['prep_samples'] >= (int) config('orders.insights.min_prep_samples', 5)
            && $stats['avg_prep_minutes'] !== null
            && $stats['avg_prep_minutes'] <= $promised) {
            $chips[] = self::CHIP_ON_TIME;
        }

        if ($stats['customers'] >= (int) config('orders.insights.min_repeat_customers_base', 5)
            && (float) config('orders.insights.frequently_reordered_rate', 0.3) <= $stats['repeat_customers'] / $stats['customers']) {
            $chips[] = self::CHIP_FREQUENTLY_REORDERED;
        }

        return $chips;
    }

    /**
     * Per-restaurant order-history stats, cached briefly per restaurant.
     *
     * @param  list<int>  $ids
     * @return array<int, array{avg_prep_minutes: float|null, prep_samples: int, customers: int, repeat_customers: int, dish_units: array<int, int>}>
     */
    private function restaurantStats(array $ids): array
    {
        $stats = [];
        $missing = [];

        foreach ($ids as $id) {
            $cached = Cache::get($this->cacheKey('restaurant', $id));
            if (is_array($cached)) {
                $stats[$id] = $cached;
            } else {
                $missing[] = $id;
            }
        }

        if ($missing === []) {
            return $stats;
        }

        $since = now()->subDays((int) config('orders.insights.lookback_days', 90));
        $fresh = array_fill_keys($missing, ['avg_prep_minutes' => null, 'prep_samples' => 0, 'customers' => 0, 'repeat_customers' => 0, 'dish_units' => []]);

        $prepRows = DB::table('orders')
            ->whereIn('restaurant_id', $missing)
            ->where('order_type', 'food')
            ->where('status', 'DELIVERED')
            ->whereNotNull('confirmed_at')
            ->whereNotNull('ready_at')
            ->where('created_at', '>=', $since)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->limit(5000)
            ->get(['restaurant_id', 'confirmed_at', 'ready_at']);

        $prepTotals = [];
        foreach ($prepRows as $row) {
            $minutes = Carbon::parse($row->confirmed_at)->diffInSeconds(Carbon::parse($row->ready_at), false) / 60;
            if ($minutes < 0) {
                continue;
            }
            $prepTotals[(int) $row->restaurant_id][] = $minutes;
        }

        foreach ($prepTotals as $id => $values) {
            $fresh[$id]['prep_samples'] = count($values);
            $fresh[$id]['avg_prep_minutes'] = round(array_sum($values) / count($values), 1);
        }

        $customerRows = DB::table('orders')
            ->select('restaurant_id', 'user_id', DB::raw('COUNT(*) as orders_count'))
            ->whereIn('restaurant_id', $missing)
            ->where('order_type', 'food')
            ->where('status', 'DELIVERED')
            ->where('created_at', '>=', $since)
            ->whereNull('deleted_at')
            ->groupBy('restaurant_id', 'user_id')
            ->get();

        foreach ($customerRows as $row) {
            $id = (int) $row->restaurant_id;
            $fresh[$id]['customers']++;
            if ((int) $row->orders_count >= 2) {
                $fresh[$id]['repeat_customers']++;
            }
        }

        $unitRows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->select('orders.restaurant_id', 'order_items.product_id', DB::raw('SUM(order_items.quantity) as units'))
            ->whereIn('orders.restaurant_id', $missing)
            ->where('orders.status', 'DELIVERED')
            ->where('orders.created_at', '>=', $since)
            ->whereNull('orders.deleted_at')
            ->groupBy('orders.restaurant_id', 'order_items.product_id')
            ->get();

        foreach ($unitRows as $row) {
            $fresh[(int) $row->restaurant_id]['dish_units'][(int) $row->product_id] = (int) $row->units;
        }

        $ttl = now()->addMinutes(max(1, (int) config('orders.insights.cache_minutes', 10)));
        foreach ($fresh as $id => $row) {
            Cache::put($this->cacheKey('restaurant', $id), $row, $ttl);
            $stats[$id] = $row;
        }

        return $stats;
    }

    /**
     * Per-dish customer / repeat-customer / units stats for one restaurant.
     *
     * @return array<int, array{customers: int, repeat_customers: int, units: int}>
     */
    private function productStats(int $restaurantId): array
    {
        return Cache::remember(
            $this->cacheKey('dishes', $restaurantId),
            now()->addMinutes(max(1, (int) config('orders.insights.cache_minutes', 10))),
            function () use ($restaurantId) {
                $rows = DB::table('order_items')
                    ->join('orders', 'orders.id', '=', 'order_items.order_id')
                    ->select(
                        'order_items.product_id',
                        'orders.user_id',
                        DB::raw('COUNT(DISTINCT orders.id) as orders_count'),
                        DB::raw('SUM(order_items.quantity) as units')
                    )
                    ->where('orders.restaurant_id', $restaurantId)
                    ->where('orders.status', 'DELIVERED')
                    ->where('orders.created_at', '>=', now()->subDays((int) config('orders.insights.lookback_days', 90)))
                    ->whereNull('orders.deleted_at')
                    ->groupBy('order_items.product_id', 'orders.user_id')
                    ->get();

                $stats = [];
                foreach ($rows as $row) {
                    $id = (int) $row->product_id;
                    $stats[$id] ??= ['customers' => 0, 'repeat_customers' => 0, 'units' => 0];
                    $stats[$id]['customers']++;
                    $stats[$id]['units'] += (int) $row->units;
                    if ((int) $row->orders_count >= 2) {
                        $stats[$id]['repeat_customers']++;
                    }
                }

                return $stats;
            }
        );
    }

    /**
     * @param  array<int, array{customers: int, repeat_customers: int, units: int}>  $stats
     * @return list<int>
     */
    private function bestsellerIds(array $stats): array
    {
        $minUnits = (int) config('orders.insights.bestseller_min_units', 10);

        return collect($stats)
            ->filter(fn (array $row) => $row['units'] >= $minUnits)
            ->sortByDesc('units')
            ->keys()
            ->take((int) config('orders.insights.bestseller_top_n', 3))
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The restaurant's most re-ordered dishes: the top few by the number of
     * customers who ordered them more than once (at least two such customers).
     *
     * @param  array<int, array{customers: int, repeat_customers: int, units: int}>  $stats
     * @return list<int>
     */
    private function topReorderedIds(array $stats): array
    {
        $minRepeat = max(1, (int) config('orders.insights.dish_top_reordered_min_repeat_customers', 2));

        return collect($stats)
            ->filter(fn (array $row) => $row['repeat_customers'] >= $minRepeat)
            ->sortByDesc('repeat_customers')
            ->keys()
            ->take(max(0, (int) config('orders.insights.dish_top_reordered_n', 3)))
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Header carousel: the cover image followed by the restaurant's dish
     * photos, best-selling dishes first.
     *
     * @param  Collection<int, Restaurant>  $restaurants
     * @param  array<int, array<string, mixed>>  $stats
     * @return array<int, list<array{url: string, caption: string|null, product_id: int|null}>>
     */
    private function dishPhotos(Collection $restaurants, array $stats): array
    {
        $max = max(1, (int) config('orders.insights.max_photos', 8));
        $vendorByRestaurant = $restaurants->mapWithKeys(fn (Restaurant $r) => [(int) $r->id => (int) $r->vendor_id])->all();

        $products = Product::query()
            ->whereIn('restaurant_id', array_keys($vendorByRestaurant))
            ->where('is_active', true)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->get(['id', 'restaurant_id', 'vendor_id', 'name', 'image', 'is_featured'])
            ->filter(fn (Product $p) => (int) $p->vendor_id === ($vendorByRestaurant[(int) $p->restaurant_id] ?? null))
            ->groupBy('restaurant_id');

        $photos = [];

        foreach ($restaurants as $restaurant) {
            $id = (int) $restaurant->id;
            $units = $stats[$id]['dish_units'] ?? [];
            $items = [];
            $seen = [];

            $cover = $restaurant->cover_image;
            if ($cover) {
                $items[] = ['url' => $cover, 'caption' => null, 'product_id' => null];
                $seen[$cover] = true;
            }

            $dishes = collect($products->get($id, []))
                ->sort(fn (Product $a, Product $b) => [($units[$b->id] ?? 0), (int) $b->is_featured, -$b->id] <=> [($units[$a->id] ?? 0), (int) $a->is_featured, -$a->id]);

            foreach ($dishes as $dish) {
                if (count($items) >= $max) {
                    break;
                }

                $url = $dish->image;
                if (! $url || isset($seen[$url])) {
                    continue;
                }

                $seen[$url] = true;
                $items[] = ['url' => $url, 'caption' => $dish->name, 'product_id' => (int) $dish->id];
            }

            $photos[$id] = $items;
        }

        return $photos;
    }

    /**
     * The dish the listing card names over the photo ("Chicken noodles ·
     * ₹240"): the restaurant's most-ordered dish in the insights window,
     * otherwise a dish the vendor marked bestseller, otherwise a featured
     * dish. Only live (active, available) dishes of the outlet's own vendor
     * qualify; a kitchen with none of these gets null, never a made-up pick.
     *
     * One query for the whole page of restaurants, limited to the candidate
     * dishes (ordered, featured or flagged), so menus are never loaded.
     *
     * @param  Collection<int, Restaurant>  $restaurants
     * @param  array<int, array<string, mixed>>  $stats
     * @return array<int, array{product_id: int, name: string, price: float, label: string}>
     */
    private function signatureDishes(Collection $restaurants, array $stats): array
    {
        $vendorByRestaurant = $restaurants->mapWithKeys(fn (Restaurant $r) => [(int) $r->id => (int) $r->vendor_id])->all();
        $orderedIds = [];

        foreach (array_keys($vendorByRestaurant) as $id) {
            foreach (array_keys($stats[$id]['dish_units'] ?? []) as $productId) {
                $orderedIds[] = (int) $productId;
            }
        }

        $candidates = Product::query()
            ->whereIn('restaurant_id', array_keys($vendorByRestaurant))
            ->where('is_active', true)
            ->where('is_available', true)
            ->where(function ($query) use ($orderedIds) {
                $query->where('is_featured', true)
                    ->orWhere('meta', 'like', '%is_bestseller%');
                if ($orderedIds !== []) {
                    $query->orWhereIn('id', array_values(array_unique($orderedIds)));
                }
            })
            ->get(['id', 'restaurant_id', 'vendor_id', 'name', 'price', 'is_featured', 'meta'])
            ->filter(fn (Product $p) => (int) $p->vendor_id === ($vendorByRestaurant[(int) $p->restaurant_id] ?? null))
            ->groupBy('restaurant_id');

        $dishes = [];

        foreach ($vendorByRestaurant as $id => $vendorId) {
            $units = $stats[$id]['dish_units'] ?? [];
            $rank = function (Product $p) use ($units): array {
                $meta = is_array($p->meta) ? $p->meta : [];
                $flagged = filter_var($meta['is_bestseller'] ?? false, FILTER_VALIDATE_BOOL);

                return [(int) ($units[(int) $p->id] ?? 0), $flagged ? 1 : 0, (int) $p->is_featured, -(int) $p->id];
            };

            $pick = collect($candidates->get($id, []))
                ->filter(function (Product $p) use ($rank) {
                    [$sold, $flagged, $featured] = $rank($p);

                    return $sold > 0 || $flagged === 1 || $featured === 1;
                })
                ->sort(fn (Product $a, Product $b) => $rank($b) <=> $rank($a))
                ->first();

            if (! $pick) {
                continue;
            }

            $price = (float) $pick->price;
            $dishes[$id] = [
                'product_id' => (int) $pick->id,
                'name' => (string) $pick->name,
                'price' => $price,
                'label' => trim((string) $pick->name).' · ₹'.number_format(PlatformMarkupService::roundToRupeePaise((int) round($price * 100)) / 100, 0, '.', ','),
            ];
        }

        return $dishes;
    }

    /**
     * Rating and count shown to customers, derived only from the reviews
     * customers can read (approved / published). The stored
     * restaurants.rating / rating_count columns are never shown: a seeded or
     * edited figure would contradict the review list, and the client rule is
     * that restaurants cannot influence their rating. No visible review means
     * count 0, which the apps show as "New".
     *
     * @param  list<int>  $ids
     * @return array<int, array{count: int, average: float}>
     */
    private function visibleReviewTotals(array $ids): array
    {
        return Review::query()
            ->where('reviewable_type', (new Restaurant)->getMorphClass())
            ->whereIn('reviewable_id', $ids)
            ->whereIn('status', self::VISIBLE_REVIEW_STATUSES)
            ->groupBy('reviewable_id')
            ->selectRaw('reviewable_id, COUNT(*) as total, AVG(rating) as average')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->reviewable_id => [
                'count' => (int) $row->total,
                'average' => round((float) $row->average, 1),
            ]])
            ->all();
    }

    /**
     * The neighbourhood shown under the name: the saved locality, otherwise
     * the locality part of an Indian-style address ("…, Soro, Balasore,
     * Odisha 756045" gives "Soro").
     */
    private function locality(Restaurant $restaurant): ?string
    {
        $meta = is_array($restaurant->meta) ? $restaurant->meta : [];

        if (! empty($meta['locality']) && is_string($meta['locality'])) {
            return trim($meta['locality']);
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', (string) $restaurant->address)), fn ($part) => $part !== ''));

        if ($parts === []) {
            return null;
        }

        return count($parts) >= 3 ? $parts[count($parts) - 3] : $parts[0];
    }

    private function vendorAccepting(Restaurant $restaurant): bool
    {
        if (! $restaurant->relationLoaded('vendor') || $restaurant->vendor === null) {
            // Listing and detail queries are already limited to approved vendors.
            return true;
        }

        $vendor = $restaurant->vendor;
        $status = $vendor->getAttributes()['status'] ?? 'approved';
        $active = $vendor->getAttributes()['is_active'] ?? true;

        return $status === 'approved' && $active !== false && $active !== 0;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function isSpicy(array $meta): bool
    {
        if (array_key_exists('is_spicy', $meta)) {
            return filter_var($meta['is_spicy'], FILTER_VALIDATE_BOOL);
        }

        $level = $meta['spice_level'] ?? null;

        if (is_numeric($level)) {
            return (int) $level >= 2;
        }

        return in_array(strtolower((string) $level), ['medium', 'hot', 'spicy', 'very_hot', 'extra_hot'], true);
    }

    private function cacheKey(string $kind, int $id): string
    {
        return "food:insights:{$kind}:{$id}";
    }

    private static function rupees(float $amount): string
    {
        return '₹'.self::number($amount);
    }

    private static function number(float $value): string
    {
        return floor($value) == $value ? (string) (int) $value : number_format($value, 2, '.', '');
    }
}
