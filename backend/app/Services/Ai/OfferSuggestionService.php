<?php

namespace App\Services\Ai;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Services\CouponService;
use App\Support\Money;
use RuntimeException;

/**
 * Offer and coupon suggestions (§7.1 proactive suggestions).
 *
 * Every live coupon is run through the same CouponService checks checkout
 * uses (service, store, items, eligibility, time window, usage limits), so
 * only coupons this customer can actually redeem are suggested. With a cart
 * the savings are worked out for that cart, and a coupon just out of reach
 * becomes an "add ₹X more to save ₹Y" nudge. Without one, savings are shown
 * on the customer's usual order value for that service.
 */
class OfferSuggestionService
{
    /** Nudge only when the gap is at most this share of the cart subtotal. */
    private const NUDGE_MAX_GAP_RATIO = 0.6;

    public function __construct(private CouponService $coupons) {}

    /**
     * @param  'food'|'grocery'|'rides'|null  $service
     * @return list<array{id: int, code: string, name: string|null, description: string|null, service: string|null, type: string, value: string, min_order_amount: string, max_discount: string|null, expires_at: string|null, estimated_saving: string, amount_to_unlock: string, eligible_now: bool, is_applied: bool, message: string, reason: string}>
     */
    public function suggestionsFor(User $user, ?string $service = null, ?Cart $cart = null, int $limit = 5): array
    {
        if ($cart) {
            $service = $cart->cart_type;
            $cart->loadMissing('items.product');
        }

        $hasCart = $cart && $cart->items->isNotEmpty();
        $subtotal = $hasCart ? Money::fromMajor($cart->subtotal) : null;
        $usualOrder = $hasCart ? null : $this->usualOrderValue($user, $service);
        $context = ['payment_method' => null];
        if ($service) {
            $context['service'] = $service;
        }
        if ($hasCart) {
            $context += [
                'vendor_id' => $cart->vendor_id,
                'category_ids' => $cart->items->pluck('product.category_id')->filter()->all(),
                'product_ids' => $cart->items->pluck('product_id')->all(),
                // Items excluded from coupons are never discounted at checkout.
                'eligible_subtotal' => $this->coupons->eligibleSubtotal($cart->items),
            ];
        }
        // The part of the cart a coupon cannot discount.
        $excluded = $hasCart ? $subtotal->sub($context['eligible_subtotal']) : Money::zero();

        $rows = [];

        $candidates = Coupon::query()
            ->where('is_active', true)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('usage_limit')->orWhereColumn('total_uses', '<', 'usage_limit'))
            ->when($service, fn ($q) => $q->where(fn ($s) => $s->whereNull('service')->orWhereIn('service', ['all', $service])))
            ->latest('id')
            ->limit(50)
            ->get();

        foreach ($candidates as $coupon) {
            $minimum = Money::fromMajor($coupon->min_order_amount ?? 0);
            $basis = $subtotal ?? $usualOrder ?? $minimum;
            if ($basis->compareTo($minimum) < 0) {
                $basis = $minimum;
            }
            if (! $basis->isPositive()) {
                // A coupon with no minimum still needs an order value to price.
                $basis = Money::fromMajor(500);
            }

            try {
                // Checked at the larger of the cart and the coupon minimum so a
                // coupon just out of reach can still be offered as a nudge.
                $this->coupons->validateForUser($coupon, $user, $basis, $context);
            } catch (RuntimeException) {
                continue;
            }

            $gap = $subtotal && $subtotal->compareTo($minimum) < 0 ? $minimum->sub($subtotal) : Money::zero();
            if ($subtotal && $gap->isPositive() && $gap->paise() > $subtotal->paise() * self::NUDGE_MAX_GAP_RATIO) {
                continue;
            }

            $saving = $this->coupons->calculateDiscount($coupon, $basis->sub($excluded));
            if (! $saving->isPositive()) {
                continue;
            }

            $eligibleNow = $subtotal !== null && ! $gap->isPositive();
            $isApplied = $cart && $cart->coupon_code && strcasecmp((string) $cart->coupon_code, (string) $coupon->code) === 0;
            $savingText = '₹'.self::rupees($saving);
            $serviceName = match ($coupon->service ?: $service) {
                'food' => 'food order',
                'grocery' => 'grocery order',
                'rides' => 'ride',
                default => 'order',
            };

            $message = match (true) {
                (bool) $isApplied => "{$coupon->code} is applied: you're saving {$savingText}",
                $eligibleNow => "Save {$savingText} on this order with {$coupon->code}",
                $subtotal !== null => 'Add ₹'.self::rupees($gap)." more to save {$savingText} with {$coupon->code}",
                default => "Save up to {$savingText} on your next {$serviceName} with {$coupon->code}",
            };
            $reason = match (true) {
                $coupon->first_order_only || $coupon->user_eligibility === 'new' => 'Welcome offer for you',
                $eligibleNow => 'Best value for this cart',
                $subtotal !== null => "You're close to this offer",
                $usualOrder !== null => 'Based on your usual order',
                default => 'Available to you',
            };

            $rows[] = [
                'id' => (int) $coupon->id,
                'code' => (string) $coupon->code,
                'name' => $coupon->name,
                'description' => $coupon->description,
                'service' => $coupon->service,
                'type' => (string) $coupon->type,
                'value' => (string) $coupon->value,
                'min_order_amount' => $minimum->major(),
                'max_discount' => $coupon->max_discount !== null ? (string) $coupon->max_discount : null,
                'expires_at' => $coupon->expires_at?->toIso8601String(),
                'estimated_saving' => $saving->major(),
                'amount_to_unlock' => $gap->major(),
                'eligible_now' => $eligibleNow,
                'is_applied' => (bool) $isApplied,
                'message' => $message,
                'reason' => $reason,
                '_rank' => [$isApplied ? 1 : 0, $eligibleNow ? 1 : 0, $saving->paise(), -$gap->paise()],
            ];
        }

        usort($rows, fn ($a, $b) => $b['_rank'] <=> $a['_rank']);

        return array_map(function (array $row) {
            unset($row['_rank']);

            return $row;
        }, array_slice($rows, 0, max(1, $limit)));
    }

    /**
     * Median subtotal of the customer's recent orders for the service.
     */
    public function usualOrderValue(User $user, ?string $service): ?Money
    {
        if ($service === null || $service === 'rides') {
            return null;
        }

        $subtotals = Order::query()
            ->where('user_id', $user->id)
            ->where('order_type', $service)
            ->whereNotIn('status', ['CANCELLED', 'REJECTED', 'FAILED', 'PAYMENT_FAILED'])
            ->latest('id')
            ->limit(10)
            ->pluck('subtotal')
            ->map(fn ($value) => (float) $value)
            ->filter(fn ($value) => $value > 0)
            ->sort()
            ->values();

        if ($subtotals->isEmpty()) {
            return null;
        }

        return Money::fromMajor($subtotals[intdiv($subtotals->count() - 1, 2)]);
    }

    private static function rupees(Money $amount): string
    {
        $major = $amount->major();

        return str_ends_with($major, '.00') ? substr($major, 0, -3) : $major;
    }
}
