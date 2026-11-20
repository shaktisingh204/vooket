<?php

namespace App\Services;

use App\Models\City;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Pricing\PlatformMarkupService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Server-authoritative coupon engine.
 *
 * Discounts are always computed from the current database state using the
 * exact integer paise arithmetic in App\Support\Money. Values supplied by
 * clients (discount amount, percentage, final total) are never trusted.
 */
class CouponService
{
    /** Coupon usage statuses that count against limits / redemption counts. */
    private const ACTIVE_REDEEMED_STATUSES = ['applied', 'used'];

    /**
     * Discount for a coupon on the amount it applies to (the coupon-eligible
     * part of the cart; see eligibleSubtotal()).
     *
     * The result is whole rupees under the client rounding rule ("do not
     * display decimal values to customers": > 50 paise rounds up, otherwise
     * down), and it never exceeds the coupon's cap, a flat coupon's face
     * value or the amount itself; when rounding up would cross one of those
     * limits the discount is rounded down.
     */
    public function calculateDiscount(Coupon $coupon, Money $subtotal): Money
    {
        if (! $subtotal->isPositive()) {
            return Money::zero();
        }

        $discount = match ($coupon->type) {
            'percentage' => $subtotal->percent((string) $coupon->value),
            default => Money::fromMajor($coupon->value),
        };

        $limit = $subtotal->paise();

        // A flat coupon is worth at most its face value.
        if ($coupon->type !== 'percentage') {
            $limit = min($limit, $discount->paise());
        }

        if ($coupon->type === 'percentage' && $coupon->max_discount !== null) {
            $max = Money::fromMajor($coupon->max_discount);
            if ($max->isPositive()) {
                $limit = min($limit, $max->paise());
            }
        }

        $paise = min($discount->paise(), $limit);
        $rounded = PlatformMarkupService::roundToRupeePaise($paise);

        if ($rounded > $limit) {
            $rounded = intdiv($paise, 100) * 100;
        }

        return Money::fromPaise(max(0, $rounded));
    }

    /**
     * The part of a cart or order a coupon may discount: the line totals of
     * the items whose product is coupon-eligible (Product::isCouponEligible).
     * Lines whose product was not loaded or no longer exists count as
     * eligible, matching the behaviour before per-item exclusions existed.
     *
     * @param  iterable<int, mixed>  $lines  cart items / order lines exposing `product` and `line_total`
     */
    public function eligibleSubtotal(iterable $lines): Money
    {
        $paise = 0;

        foreach ($lines as $line) {
            $product = is_array($line) ? ($line['product'] ?? null) : $line->product;
            $lineTotal = is_array($line) ? ($line['line_total'] ?? 0) : $line->line_total;

            if ($product instanceof Product && ! $product->isCouponEligible()) {
                continue;
            }

            $paise += Money::fromMajor($lineTotal ?? 0)->paise();
        }

        return Money::fromPaise($paise);
    }

    /**
     * Validate a coupon against the current database/user state.
     *
     * Zone and city targeting is checked whenever the context carries a
     * location (`zone_id` and/or `city` keys). A null value means the location
     * is unknown, which fails closed for a targeted coupon. Previews that do
     * not yet know the delivery location omit the keys; redemption always
     * supplies them (see resolveForRedemption).
     *
     * @param  array{service?: string|null, vendor_id?: int|null, payment_method?: string|null, category_ids?: array<int, int>, product_ids?: array<int, int>, zone_id?: int|null, city?: string|null, eligible_subtotal?: Money}  $context
     *
     * @throws RuntimeException with a customer-safe message on any failure
     */
    public function validateForUser(Coupon $coupon, User $user, Money $subtotal, array $context = []): void
    {
        $now = now();

        if (! $coupon->is_active) {
            throw new RuntimeException('This coupon is not active');
        }

        if ($coupon->status !== 'active') {
            throw new RuntimeException('This coupon is not available');
        }

        if ($coupon->starts_at && $coupon->starts_at->gt($now)) {
            throw new RuntimeException('This coupon is not yet active');
        }

        if ($coupon->expires_at && $coupon->expires_at->lt($now)) {
            throw new RuntimeException('This coupon has expired');
        }

        $this->validateTimeWindow($coupon, $now);
        $this->validateDayOfWeek($coupon, $now);

        $service = $context['service'] ?? null;
        if ($service !== null && $coupon->service && $coupon->service !== 'all' && $coupon->service !== $service) {
            throw new RuntimeException('This coupon is not valid for this service');
        }

        if ($coupon->vendor_id && isset($context['vendor_id']) && (int) $coupon->vendor_id !== (int) $context['vendor_id']) {
            throw new RuntimeException('This coupon is not valid for this store');
        }

        if ($subtotal->compareTo(Money::fromMajor($coupon->min_order_amount)) < 0) {
            throw new RuntimeException('Minimum order amount of '.$coupon->min_order_amount.' required');
        }

        // Items the restaurant/store excluded from coupons are never
        // discounted; a cart made only of them cannot take a coupon at all.
        if (array_key_exists('eligible_subtotal', $context)
            && $context['eligible_subtotal'] instanceof Money
            && ! $context['eligible_subtotal']->isPositive()) {
            throw new RuntimeException('The items in your cart are not eligible for coupons');
        }

        $this->validateCsvRestriction($coupon->category_ids, $context['category_ids'] ?? [], 'This coupon is not valid for items in your cart');
        $this->validateCsvRestriction($coupon->product_ids, $context['product_ids'] ?? [], 'This coupon is not valid for items in your cart');
        $this->validateLocation($coupon, $context);

        $this->validatePaymentMethod($coupon, $context['payment_method'] ?? null);
        $this->validateUserEligibility($coupon, $user);

        $this->assertUsageRemaining($coupon, $user);
    }

    /**
     * Server-authoritative resolve used only when a coupon is actually being
     * redeemed (order creation): loads the coupon with a row lock so that
     * concurrent checkouts serialize and usage limits cannot be exceeded.
     *
     * @return array{0: ?Coupon, 1: Money}
     */
    public function resolveForRedemption(?string $code, Money $subtotal, User $user, array $context = []): array
    {
        if (! $code) {
            return [null, Money::zero()];
        }

        $coupon = Coupon::where('code', $code)->lockForUpdate()->first();

        if (! $coupon) {
            throw new RuntimeException('Invalid coupon code');
        }

        // Redemption always checks location targeting: a caller that does not
        // know the delivery zone or city gets the fail-closed behaviour.
        $context += ['zone_id' => null, 'city' => null];

        $this->validateForUser($coupon, $user, $subtotal, $context);

        $base = ($context['eligible_subtotal'] ?? null) instanceof Money
            ? $context['eligible_subtotal']
            : $subtotal;

        return [$coupon, $this->calculateDiscount($coupon, $base)];
    }

    /**
     * Atomically record a redemption. Must be called while the coupon row is
     * locked inside the same transaction as order creation.
     */
    public function recordRedemption(Coupon $coupon, User $user, int $orderId, Money $discount, string $status = 'applied'): CouponUsage
    {
        $usage = CouponUsage::create([
            'coupon_id' => $coupon->id,
            'user_id' => $user->id,
            'order_id' => $orderId,
            'discount_amount' => $discount->major(),
            'status' => $status,
        ]);

        $coupon->increment('total_uses');

        return $usage;
    }

    /**
     * Atomically record a ride redemption. Must be called while the coupon row
     * is locked inside the same transaction that creates the ride.
     */
    public function recordRideRedemption(Coupon $coupon, User $user, int $rideId, Money $discount): CouponUsage
    {
        $usage = CouponUsage::create([
            'coupon_id' => $coupon->id,
            'user_id' => $user->id,
            'ride_id' => $rideId,
            'discount_amount' => $discount->major(),
            'status' => 'applied',
        ]);

        $coupon->increment('total_uses');

        return $usage;
    }

    /**
     * Give a ride's coupon redemption back when the ride is cancelled or no
     * driver is found. Idempotent: released usages are skipped.
     */
    public function releaseForRide(int $rideId): int
    {
        return DB::transaction(function () use ($rideId): int {
            $usages = CouponUsage::where('ride_id', $rideId)
                ->whereIn('status', self::ACTIVE_REDEEMED_STATUSES)
                ->lockForUpdate()
                ->get();

            foreach ($usages as $usage) {
                $usage->update(['status' => 'reversed']);

                Coupon::whereKey($usage->coupon_id)
                    ->where('total_uses', '>', 0)
                    ->decrement('total_uses');
            }

            return $usages->count();
        });
    }

    private function validateTimeWindow(Coupon $coupon, \DateTimeInterface $now): void
    {
        if (! $coupon->time_start || ! $coupon->time_end) {
            return;
        }

        $current = $now->format('H:i:s');
        $start = (string) $coupon->time_start;
        $end = (string) $coupon->time_end;

        $inside = $start <= $end
            ? ($current >= $start && $current <= $end)
            : ($current >= $start || $current <= $end);

        if (! $inside) {
            throw new RuntimeException('This coupon is not valid at this time');
        }
    }

    private function validateDayOfWeek(Coupon $coupon, \DateTimeInterface $now): void
    {
        if (! $coupon->day_of_week || $coupon->day_of_week === 'all') {
            return;
        }

        if ((string) $now->format('w') !== $coupon->day_of_week) {
            throw new RuntimeException('This coupon is not valid today');
        }
    }

    private function validateCsvRestriction(?string $restrictions, array $present, string $message): void
    {
        if (! $restrictions) {
            return;
        }

        $allowed = array_map('intval', explode(',', $restrictions));
        $present = array_map('intval', $present);

        if (! array_intersect($allowed, $present)) {
            throw new RuntimeException($message);
        }
    }

    /**
     * Enforce the coupon's zone_ids / city_ids targeting.
     *
     * city_ids reference the cities table while addresses and zones store the
     * city as free text, so cities are matched case-insensitively by name.
     *
     * @param  array<string, mixed>  $context
     */
    private function validateLocation(Coupon $coupon, array $context): void
    {
        if ($coupon->zone_ids && array_key_exists('zone_id', $context)) {
            $zoneId = $context['zone_id'];

            if ($zoneId === null || ! in_array((int) $zoneId, $this->csvIds($coupon->zone_ids), true)) {
                throw new RuntimeException('This coupon is not valid in your area');
            }
        }

        if ($coupon->city_ids && array_key_exists('city', $context)) {
            $city = strtolower(trim((string) ($context['city'] ?? '')));
            $allowedCities = City::whereIn('id', $this->csvIds($coupon->city_ids))
                ->pluck('name')
                ->map(fn ($name) => strtolower(trim((string) $name)))
                ->all();

            if ($city === '' || ! in_array($city, $allowedCities, true)) {
                throw new RuntimeException('This coupon is not valid in your city');
            }
        }
    }

    /**
     * @return list<int>
     */
    private function csvIds(string $csv): array
    {
        return array_values(array_map('intval', array_filter(explode(',', $csv), fn ($id) => trim($id) !== '')));
    }

    private function validatePaymentMethod(Coupon $coupon, ?string $paymentMethod): void
    {
        if (! $coupon->payment_methods || $coupon->payment_methods === 'all' || $paymentMethod === null) {
            return;
        }

        $allowed = match ($coupon->payment_methods) {
            'wallet' => ['wallet'],
            'online' => ['online', 'upi', 'card', 'net_banking'],
            'cod' => ['cash_on_delivery', 'cash'],
            default => [],
        };

        if (! in_array(strtolower((string) $paymentMethod), $allowed, true)) {
            throw new RuntimeException('This coupon is not valid for the selected payment method');
        }
    }

    private function validateUserEligibility(Coupon $coupon, User $user): void
    {
        $hasOrders = Order::where('user_id', $user->id)->exists();

        if ($coupon->user_eligibility === 'new' && $hasOrders) {
            throw new RuntimeException('This coupon is valid for new customers only');
        }

        if ($coupon->user_eligibility === 'existing' && ! $hasOrders) {
            throw new RuntimeException('This coupon is valid for existing customers only');
        }

        if ($coupon->first_order_only && $hasOrders) {
            throw new RuntimeException('This coupon is valid for first orders only');
        }
    }

    private function assertUsageRemaining(Coupon $coupon, User $user): void
    {
        if ($coupon->usage_limit !== null) {
            $used = max((int) $coupon->total_uses, $this->redeemedCount($coupon, null));

            if ($used >= (int) $coupon->usage_limit) {
                throw new RuntimeException('Coupon usage limit reached');
            }
        }

        $perUserLimit = (int) ($coupon->per_user_limit ?? 1);
        $userCount = $this->redeemedCount($coupon, $user->id);

        if ($userCount >= $perUserLimit) {
            throw new RuntimeException('You have reached the usage limit for this coupon');
        }
    }

    /**
     * Give a coupon redemption back when its order is cancelled or fully
     * refunded, so the customer (and the global usage limit) can use it
     * again. Idempotent: released usages are skipped.
     */
    public function releaseForOrder(int $orderId): int
    {
        return DB::transaction(function () use ($orderId): int {
            $usages = CouponUsage::where('order_id', $orderId)
                ->whereIn('status', self::ACTIVE_REDEEMED_STATUSES)
                ->lockForUpdate()
                ->get();

            foreach ($usages as $usage) {
                $usage->update(['status' => 'reversed']);

                Coupon::whereKey($usage->coupon_id)
                    ->where('total_uses', '>', 0)
                    ->decrement('total_uses');
            }

            return $usages->count();
        });
    }

    public function redeemedCount(Coupon $coupon, ?int $userId): int
    {
        $query = CouponUsage::where('coupon_id', $coupon->id)
            ->whereIn('status', self::ACTIVE_REDEEMED_STATUSES);

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        return $query->count();
    }

    /**
     * @return int[]
     */
    public function normalizeIds(array|string|null $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_array($value)) {
            return array_values(array_map('intval', $value));
        }

        return array_values(array_filter(array_map('intval', explode(',', $value)), fn ($id) => $id > 0));
    }
}
