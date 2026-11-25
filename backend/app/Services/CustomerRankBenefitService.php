<?php

namespace App\Services;

use App\Models\CustomerLevelTier;
use App\Models\User;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\Pricing\PricingOptionsService;

/**
 * Customer rank benefits (Bronze, Silver, Gold, Platinum, ...).
 *
 * Each admin-configured customer rank may give:
 *  - a member discount: a % off the item total, capped per order;
 *  - free delivery at or above an item total (base delivery fee, extra
 *    distance charge and their GST; never the weather surcharge);
 *  - priority support (the customer's support tickets open as high).
 *
 * The discount and the delivery waiver are one platform-funded bill line,
 * "<Rank> member discount", priced right after the Vooket Gold line and
 * before the coupon line. It follows the same admin pricing option as Gold
 * (Settings > Pricing options): taken on the full item total before the
 * coupon (default) or on the item total left after the coupon. It never
 * takes the items below zero once the coupon and the Gold item discount are
 * off, and it never waives a delivery Gold already waived.
 */
class CustomerRankBenefitService
{
    public function __construct(
        private CustomerLevelService $levels,
        private PricingOptionsService $pricingOptions,
    ) {}

    /**
     * The customer's effective rank tier, or null when unranked.
     */
    public function tierOf(?User $customer): ?CustomerLevelTier
    {
        if ($customer === null) {
            return null;
        }

        $slug = $this->levels->levelOf($customer)['slug'];

        return $slug === null ? null : $this->levels->tiers()->firstWhere('slug', $slug);
    }

    /**
     * Whether the customer's rank gives priority support.
     */
    public function hasPrioritySupport(?User $customer): bool
    {
        return (bool) ($this->tierOf($customer)?->priority_support ?? false);
    }

    /**
     * The "<Rank> member discount" bill line for a cart or order, or null.
     *
     * @param  float  $subtotal  item total at customer (post-markup) prices
     * @param  float  $couponDiscount  the coupon discount on the same items
     * @param  array<string, mixed>|null  $gold  the Gold quote already priced on this bill
     * @param  float  $deliveryCharges  base delivery fee + extra distance charge
     * @param  float  $deliveryGstOnCharges  the delivery GST on those charges only
     * @return array{amount: float, items_discount: float, delivery_waiver: float, free_delivery: bool, discount_percent: float, applies: string, discount_base: float, rank: string, rank_name: string, label: string}|null
     */
    public function quote(
        ?User $customer,
        float $subtotal,
        float $couponDiscount,
        ?array $gold,
        float $deliveryCharges,
        float $deliveryGstOnCharges,
    ): ?array {
        if ($subtotal <= 0) {
            return null;
        }

        $tier = $this->tierOf($customer);
        if ($tier === null) {
            return null;
        }

        $percent = min(100.0, max(0.0, (float) $tier->discount_percent));
        $freeDeliveryFrom = $tier->free_delivery_min_order === null ? null : (float) $tier->free_delivery_min_order;
        if ($percent <= 0 && $freeDeliveryFrom === null) {
            return null;
        }

        $applies = $this->pricingOptions->goldDiscountApplies();
        $afterCoupon = max(0.0, $subtotal - max(0.0, $couponDiscount));
        $discountBase = $applies === PricingOptionsService::GOLD_AFTER_COUPON ? $afterCoupon : $subtotal;
        $itemsLeft = max(0.0, $afterCoupon - (float) ($gold['items_discount'] ?? 0));

        $itemsDiscount = 0.0;
        if ($percent > 0) {
            $itemsDiscount = $discountBase * $percent / 100;
            if ($tier->max_discount !== null) {
                $itemsDiscount = min($itemsDiscount, (float) $tier->max_discount);
            }
            $itemsDiscount = min(PlatformMarkupService::roundCustomerAmount($itemsDiscount), $itemsLeft);
        }

        $goldWaived = (bool) ($gold['free_delivery'] ?? false);
        $freeDelivery = $freeDeliveryFrom !== null
            && ! $goldWaived
            && $subtotal + 0.005 >= $freeDeliveryFrom
            && $deliveryCharges + $deliveryGstOnCharges > 0;
        $deliveryWaiver = $freeDelivery ? round($deliveryCharges + $deliveryGstOnCharges, 2) : 0.0;

        $amount = round($itemsDiscount + $deliveryWaiver, 2);
        if ($amount <= 0) {
            return null;
        }

        return [
            'amount' => $amount,
            'items_discount' => round($itemsDiscount, 2),
            'delivery_waiver' => $deliveryWaiver,
            'free_delivery' => $freeDelivery,
            'discount_percent' => round($percent, 2),
            'applies' => $applies,
            'discount_base' => round($discountBase, 2),
            'rank' => $tier->slug,
            'rank_name' => $tier->name,
            'label' => self::label($tier->name),
        ];
    }

    /**
     * Bill line label for a rank, e.g. "Silver member discount".
     */
    public static function label(?string $rankName): string
    {
        $name = trim((string) $rankName);

        return $name === '' ? 'Member discount' : "{$name} member discount";
    }

    /**
     * The benefits of a tier as values (for the rank chart and admin).
     *
     * @return array{discount_percent: float, max_discount: float|null, free_delivery_min_order: float|null, priority_support: bool}
     */
    public static function perks(CustomerLevelTier $tier): array
    {
        return [
            'discount_percent' => (float) $tier->discount_percent,
            'max_discount' => $tier->max_discount === null ? null : (float) $tier->max_discount,
            'free_delivery_min_order' => $tier->free_delivery_min_order === null ? null : (float) $tier->free_delivery_min_order,
            'priority_support' => (bool) $tier->priority_support,
        ];
    }
}
