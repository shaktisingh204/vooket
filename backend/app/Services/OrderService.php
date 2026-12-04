<?php

namespace App\Services;

use App\Exceptions\DeliveryConfigurationException;
use App\Exceptions\OrderRuleException;
use App\Exceptions\ZoneServiceClosedException;
use App\Jobs\BroadcastOrderTracking;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorAdCampaign;
use App\Models\Zone;
use App\Models\ZoneDeliveryConfig;
use App\Services\Ai\ActivityTracker;
use App\Services\Delivery\ZoneWeatherService;
use App\Services\Food\ScheduledFoodOrderService;
use App\Services\Integration\WebhookNotifier;
use App\Services\Maps\ZoneClosureService;
use App\Services\Maps\ZoneService;
use App\Services\Maps\ZoneTimeBandService;
use App\Services\Pricing\DeliveryDistanceRuleService;
use App\Services\Pricing\DeliveryFeeService;
use App\Services\Pricing\GroceryDeliveryConfigService;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\Pricing\PricingOptionsService;
use App\Services\Pricing\ZoneDeliveryConfigService;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        private WalletService $walletService,
        private WebhookNotifier $webhookNotifier,
        private CouponService $couponService,
        private InventoryService $inventoryService,
        private DeliveryService $deliveryService,
        private ZoneService $zoneService,
        private DeliveryFeeService $deliveryFeeService,
        private GroceryDeliveryConfigService $groceryDeliveryConfig,
        private ZoneDeliveryConfigService $zoneConfigs,
        private ProductOptionService $optionService,
        private DeliverySlotService $deliverySlotService,
        private OrderRulesService $orderRules,
        private ScheduledFoodOrderService $scheduledFoodOrders,
        private DeliveryDistanceRuleService $distanceRules,
        private GoldMembershipService $goldMembership,
        private CustomerRankBenefitService $rankBenefits,
        private PricingOptionsService $pricingOptions,
    ) {}

    public function createOrder(User $user, array $data): Order
    {
        return DB::transaction(function () use ($user, $data) {
            $idempotencyKey = $data['idempotency_key'] ?? null;
            $fingerprint = $idempotencyKey ? $this->fingerprint($data) : null;

            if ($idempotencyKey) {
                $existing = Order::where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    $this->assertFingerprintMatches($existing, $fingerprint, $idempotencyKey);

                    return $existing->load('items');
                }
            }

            $cart = Cart::where('user_id', $user->id)
                ->where('cart_type', $data['order_type'] ?? 'food')
                ->with('items.product', 'items.productVariant')
                ->first();

            if (! $cart || $cart->items->isEmpty()) {
                throw new \Exception('Cart is empty');
            }

            $vendorId = $cart->vendor_id;
            $orderType = $cart->cart_type;

            // A food order may be booked for a later delivery slot, sent with
            // the order or saved on the cart. The restaurant need not be open
            // now; the slot itself is validated once the restaurant is known.
            $scheduledFor = null;
            if ($orderType === 'food') {
                $scheduledFor = ! empty($data['scheduled_for'])
                    ? $data['scheduled_for']
                    : $cart->scheduled_for;
            }
            $restaurantId = null;
            $storeId = null;

            $subtotal = 0;
            // Coupon base: line totals of the items not excluded from coupons.
            $couponEligiblePaise = 0;
            $taxAmount = 0.0;
            // Items without their own tax_rate fall back to the admin tax rule
            // for the service (prices are tax-inclusive, so this only splits
            // out the GST component; the total is unchanged).
            $defaultItemTaxRate = app(TaxRuleResolver::class)->percentFor((string) $orderType) ?? 0.0;
            $orderItems = [];
            $outletChecked = false;
            foreach ($cart->items as $cartItem) {
                $product = Product::lockForUpdate()->find($cartItem->product_id);

                if (! $product || ! $product->is_active || ! $product->is_available) {
                    $productName = $product?->name ?? 'An item in your cart';

                    throw new \Exception("Product \"{$productName}\" is no longer available");
                }

                if ($outletChecked === false) {
                    // Every cart line belongs to one vendor/outlet: check once.
                    $this->orderRules->assertOutletAcceptingOrders(
                        $product,
                        (($data['order_type'] ?? 'food') === 'grocery' && ! empty($data['delivery_slot_id']))
                            || $scheduledFor !== null
                    );
                    $outletChecked = true;
                }

                if ($product->restaurant_id && ! $restaurantId) {
                    $restaurantId = $product->restaurant_id;
                }
                if ($product->store_id && ! $storeId) {
                    $storeId = $product->store_id;
                }

                // The variant must belong to this product and be active; its
                // price comes from the database, never the cart row.
                $variant = $this->orderRules->resolveVariant($product, $cartItem->product_variant_id);
                $unitPrice = $variant ? (float) $variant->price : (float) $product->price;
                $vendorUnitPrice = $variant
                    ? (float) ($variant->vendor_price ?? $variant->price)
                    : (float) ($product->vendor_price ?? $product->price);

                $optionsSnapshot = $cartItem->selected_options;

                try {
                    $selections = $this->optionService->mergeAddons(
                        is_array($cartItem->selected_addons) ? $cartItem->selected_addons : null,
                        $this->optionService->normalizeSelections($cartItem->selected_options)
                    );
                    $hasOptionGroups = $product->variationOptions()->where('is_active', true)->exists();

                    if ($hasOptionGroups) {
                        // Always validated, so a required group can never be skipped.
                        $validated = $this->optionService->validateSelections($product, $selections);
                        $unitPrice = $this->optionService->resolveUnitPrice($product, $validated);
                        $vendorUnitPrice = $this->optionService->resolveVendorUnitPrice($product, $validated);
                        $optionsSnapshot = $this->optionService->enrichSelections($product, $validated);
                    } elseif ($selections !== []) {
                        throw new \InvalidArgumentException('One or more selected options are no longer available.');
                    }
                } catch (\InvalidArgumentException $e) {
                    throw new OrderRuleException("\"{$product->name}\": {$e->getMessage()} Please update your cart.", 'invalid_options');
                }

                $quantity = (int) $cartItem->quantity;
                $lineTotal = round($unitPrice * $quantity, 2);

                $productTaxRate = (float) ($product->tax_rate ?? 0);
                if ($productTaxRate <= 0) {
                    $productTaxRate = $defaultItemTaxRate;
                }
                if ($productTaxRate > 0) {
                    $taxAmount += $this->extractInclusiveTax($lineTotal, $productTaxRate);
                }

                $orderItems[] = [
                    'product_id' => $product->id,
                    'product_variant_id' => $cartItem->product_variant_id,
                    'product_name' => $product->name,
                    'product_image' => $product->image,
                    'sku' => $product->sku,
                    'unit_price' => $unitPrice,
                    'price_snapshot' => $unitPrice,
                    // Markup-priced lines snapshot the vendor's own price and
                    // the platform markup; legacy-priced lines leave them
                    // empty and keep the commission-rule model.
                    ...$this->markupLineSnapshot($product, $unitPrice, $vendorUnitPrice),
                    'quantity' => $quantity,
                    'line_total' => $lineTotal,
                    'selected_options' => $optionsSnapshot,
                    'selected_addons' => null,
                    'special_instructions' => $cartItem->special_instructions,
                    'status' => 'pending',
                    // Snapshot so the kitchen still sees the size if the variant is renamed or removed.
                    'meta' => $variant ? ['variant_name' => $variant->name] : null,
                ];

                $subtotal += $lineTotal;

                if ($product->isCouponEligible()) {
                    $couponEligiblePaise += Money::fromMajor($lineTotal)->paise();
                }
            }

            $taxAmount = round($taxAmount, 2);

            $foodSchedule = null;
            if ($scheduledFor !== null) {
                $restaurant = $restaurantId ? Restaurant::find($restaurantId) : null;

                if (! $restaurant) {
                    throw new OrderRuleException('This order cannot be scheduled.', 'scheduling_not_supported');
                }

                $foodSchedule = $this->scheduledFoodOrders->orderAttributes(
                    $restaurant,
                    $this->scheduledFoodOrders->assertBookable($restaurant, $scheduledFor)
                );
            }

            $vendor = Vendor::find($vendorId);

            /**
             * Grocery delivery mode. Booking is row-locked for the rest of this
             * transaction, so a rollback also rolls the capacity back and two
             * concurrent checkouts cannot both take the last place.
             */
            $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
            $deliverySlot = null;
            $deliverySlotId = null;
            $scheduledAt = $data['scheduled_at'] ?? null;

            if ($foodSchedule !== null) {
                $scheduledAt = $foodSchedule['scheduled_at'];
                $meta['food_schedule'] = $foodSchedule['food_schedule'];
            }

            if ($orderType === 'grocery') {
                if (! empty($data['delivery_slot_id'])) {
                    $booking = $this->deliverySlotService->book(
                        (int) $data['delivery_slot_id'],
                        (int) $vendorId,
                        $storeId === null ? null : (int) $storeId
                    );

                    $deliverySlot = $booking['slot'];
                    $deliverySlotId = $deliverySlot->id;
                    $scheduledAt = $booking['starts_at'];
                    $meta['delivery_schedule'] = $booking['snapshot'];
                } else {
                    $meta['delivery_schedule'] = $this->deliverySlotService->asapSnapshot();
                }
            }

            // One delivery destination for the order. The id in the payload
            // must be an address the customer owns — a foreign id is a hard
            // validation error, never a silently dropped reference. When the
            // payload carries none (a stale cart, an older client) fall back to
            // the same default-address rule the cart uses, so a valid saved
            // address is not thrown away at the last step. With no usable
            // address at all the order keeps whatever validation the zone
            // configuration applies below.
            $addressId = empty($data['address_id']) ? null : (int) $data['address_id'];
            $addressSnapshot = null;

            if ($addressId !== null) {
                $address = $user->addresses()->find($addressId);

                if (! $address) {
                    throw ValidationException::withMessages([
                        'address_id' => 'The selected delivery address is invalid.',
                    ]);
                }

                $addressSnapshot = $address->toArray();
            } else {
                $fallback = $user->addresses()
                    ->where('is_default', true)
                    ->first()
                    ?? $user->addresses()->first();

                if ($fallback) {
                    $addressId = $fallback->id;
                    $addressSnapshot = $fallback->toArray();
                }
            }

            // Zones are resolved from the delivery DESTINATION before pricing so
            // the same zone that authorises the order also prices it. The client
            // never supplies a zone id, and the destination zone must have a
            // complete configuration.
            [$pickupZone, $dropZone] = $this->resolveOrderZones($orderType, $vendor, $addressSnapshot);

            // Grocery pricing is resolved from the order's own delivery mode, so a
            // scheduled slot can never be priced with the instant configuration.
            $pricing = $this->resolveDeliveryPricing(
                $orderType,
                (float) $cart->delivery_fee,
                (float) $subtotal,
                $vendor,
                $addressSnapshot,
                $orderType === 'grocery'
                    ? ($deliverySlot ? GroceryDeliveryConfigService::MODE_SCHEDULED : GroceryDeliveryConfigService::MODE_INSTANT)
                    : GroceryDeliveryConfigService::MODE_INSTANT,
                $dropZone
            );

            // Every customer-facing bill line is whole rupees (client rounding
            // rule), computed exactly as the cart quote computes them.
            $deliveryFee = PlatformMarkupService::roundCustomerAmount($pricing['delivery_fee']);
            $deliveryGstPercent = (float) $pricing['delivery_gst_percent'];

            // Delivery distance rules for the destination zone: refuse an
            // outlet beyond the maximum delivery distance, refuse cash on
            // delivery beyond the COD radius, and add the extra per-km charge
            // beyond the base distance as its own bill line.
            $distanceKm = $pricing['distance_km'] === null ? null : (float) $pricing['distance_km'];
            $distanceRules = $this->distanceRules->forService(
                $dropZone,
                $orderType,
                $orderType === 'grocery' && $deliverySlot ? GroceryDeliveryConfigService::MODE_SCHEDULED : null
            );
            $this->distanceRules->assertDeliverable($distanceRules, $distanceKm);

            if (($data['payment_method'] ?? 'cash_on_delivery') === 'cash_on_delivery') {
                $this->distanceRules->assertCodAllowed($distanceRules, $distanceKm);
            }

            // An active time band (R4-1) can block the chosen payment method for
            // this zone/service right now — e.g. late-evening online-only bands.
            if ($dropZone instanceof Zone) {
                $bandService = $orderType === 'grocery'
                    ? ZoneService::SERVICE_GROCERY
                    : ZoneService::SERVICE_FOOD;

                app(ZoneTimeBandService::class)->assertPaymentAllowed(
                    $dropZone,
                    $bandService,
                    $data['payment_method'] ?? 'cash_on_delivery'
                );
            }

            // R4-4: a sponsored surface can hand the checkout a campaign id.
            // Keep it only when it points to an active campaign owned by the
            // same vendor fulfilling the order; otherwise silently drop it so
            // a stale or malicious id can never attribute a conversion.
            $sourceCampaignId = isset($data['source_campaign_id']) ? (int) $data['source_campaign_id'] : null;
            if ($sourceCampaignId !== null) {
                $campaignOk = VendorAdCampaign::where('id', $sourceCampaignId)
                    ->where('vendor_id', $vendorId)
                    ->where('status', VendorAdCampaign::STATUS_ACTIVE)
                    ->exists();

                if (! $campaignOk) {
                    $sourceCampaignId = null;
                }
            }

            $extraDistanceFee = ($pricing['config']['scheduled_delivery_type'] ?? null) === 'free'
                ? 0.0
                : $this->distanceRules->extraDistanceFee($distanceRules, $distanceKm);

            $packagingFee = PlatformMarkupService::roundCustomerAmount($pricing['packaging_fee']);
            $handlingFee = PlatformMarkupService::roundCustomerAmount($pricing['handling_fee']);
            $platformFee = 0;

            // Weather mode of the destination zone adds its surcharge line,
            // resolved exactly as the cart quote resolves it.
            $weather = app(ZoneWeatherService::class);
            $weatherSurcharge = PlatformMarkupService::roundCustomerAmount(
                $weather->surcharge($orderType === 'grocery' ? 'grocery' : 'food', $dropZone)
            );

            // Delivery GST on the delivery charges, plus the weather surcharge
            // when an admin turned that on, computed exactly as the cart quote.
            $deliveryGst = $this->pricingOptions->deliveryGst($deliveryFee + $extraDistanceFee, $weatherSurcharge, $deliveryGstPercent);
            $deliveryGstAmount = $deliveryGst['amount'];

            // The order is authoritative, but never silently reprices a cart the
            // customer already saw. If a zone configuration changed since the
            // cart was quoted, ask the client to refresh instead.
            $this->assertCartQuoteMatches($cart, $deliveryFee, $deliveryGstAmount, $packagingFee, $handlingFee, $extraDistanceFee, $weatherSurcharge);

            $meta['delivery_pricing'] = $this->groceryDeliveryConfig->snapshot(
                $pricing['config'],
                $pricing['distance_km'] === null ? null : (float) $pricing['distance_km'],
                $deliveryFee,
                $deliveryGstPercent,
                $deliveryGstAmount,
                $packagingFee,
                $handlingFee,
                (float) $pricing['admin_delivery_cost'],
                [
                    'pricing_version' => 1,
                    'module' => $pricing['config']['module'],
                    'zone_id' => $dropZone?->id,
                    'zone_name' => $dropZone?->name,
                    'delivery_address_zone_source' => $dropZone === null ? 'bootstrap_without_zones' : 'destination_zone',
                    'free_delivery_reason' => $pricing['free_delivery_reason'],
                    'subtotal' => $subtotal,
                    'partner_rate' => $pricing['partner_rate'],
                    'extra_distance_fee' => $extraDistanceFee,
                    'extra_distance_km' => $this->distanceRules->extraDistanceKm($distanceRules, $distanceKm),
                    'distance_rules' => [
                        'max_delivery_distance_km' => $distanceRules['max_delivery_distance_km'],
                        'extra_distance_after_km' => $distanceRules['extra_distance_after_km'],
                        'extra_distance_fee_per_km' => $distanceRules['extra_distance_fee_per_km'],
                        'cod_max_distance_km' => $distanceRules['cod_max_distance_km'],
                    ],
                    'weather_surcharge' => $weatherSurcharge,
                    'weather_mode' => $weatherSurcharge > 0 && $dropZone !== null ? $weather->modeOf($dropZone) : null,
                    'weather_surcharge_gst_included' => $deliveryGst['weather_surcharge_included'],
                    'weather_surcharge_gst_amount' => $deliveryGst['on_weather_surcharge'],
                ]
            );
            $couponDiscount = Money::zero();
            $coupon = null;
            $couponCode = null;

            if ($cart->coupon_code) {
                [$coupon, $couponDiscount] = $this->couponService->resolveForRedemption(
                    $cart->coupon_code,
                    Money::fromMajor($subtotal),
                    $user,
                    [
                        'service' => $orderType,
                        'vendor_id' => $vendorId,
                        'payment_method' => $data['payment_method'] ?? 'cash_on_delivery',
                        'category_ids' => $cart->items->pluck('product.category_id')->filter()->all(),
                        'product_ids' => $cart->items->pluck('product_id')->all(),
                        'zone_id' => $dropZone?->id,
                        'city' => ($addressSnapshot['city'] ?? null) ?: $dropZone?->city,
                        'eligible_subtotal' => Money::fromPaise($couponEligiblePaise),
                    ]
                );
                $couponCode = $coupon->code;
            }

            $discountAmount = $couponDiscount->major();

            // Vooket Gold: a separate, platform-funded "Gold discount" line
            // priced on the markup-priced items before or after the coupon
            // (admin option), exactly as the cart quote prices it. Gold free
            // delivery waives the base fee, the extra distance charge and
            // their GST, never the weather surcharge nor the GST on it. It is
            // kept out of discount_amount so the vendor's share and the
            // partner's earning are unchanged.
            $gold = $this->goldMembership->quote(
                $user,
                $dropZone?->id,
                (float) $subtotal,
                (float) $discountAmount,
                $deliveryFee + $extraDistanceFee,
                $deliveryGst['on_delivery_charges'],
            );
            $goldDiscount = (float) ($gold['amount'] ?? 0);
            $this->assertGoldQuoteHonoured($cart, $goldDiscount);
            if ($gold !== null) {
                $meta['gold'] = $gold;
            }

            // Customer rank: the "<Rank> member discount" line, priced
            // exactly as the cart quote prices it (after Gold, before the
            // coupon line) and kept out of discount_amount like Gold.
            $rankBenefit = $this->rankBenefits->quote(
                $user,
                (float) $subtotal,
                (float) $discountAmount,
                $gold,
                $deliveryFee + $extraDistanceFee,
                $deliveryGst['on_delivery_charges'],
            );
            $rankDiscount = (float) ($rankBenefit['amount'] ?? 0);
            $this->assertRankQuoteHonoured($cart, $rankDiscount);
            if ($rankBenefit !== null) {
                $meta['rank_benefit'] = $rankBenefit;
            }

            $tipAmount = (float) ($data['tip_amount'] ?? 0);
            $totalAmount = round($subtotal + $deliveryFee + $extraDistanceFee + $weatherSurcharge + $deliveryGstAmount + $packagingFee + $handlingFee + $platformFee - $goldDiscount - $rankDiscount - (float) $discountAmount + $tipAmount, 2);
            $totalAmount = max(0, $totalAmount);

            $walletUsed = 0;
            if (($data['payment_method'] ?? '') === 'wallet') {
                $walletBalance = $this->walletService->getAvailableBalance($user, 'customer')->major();

                // A wallet order must be fully covered by the balance. A short
                // wallet would leave a prepaid order that is hidden from the
                // vendor (Order::isAwaitingOnlinePayment) while the wallet spend,
                // stock and slot stay held, and no client pays the remainder.
                if ((float) $walletBalance + 0.005 < $totalAmount) {
                    throw new OrderRuleException(
                        'Insufficient wallet balance. Add money to your wallet, or pay online or with cash on delivery.',
                        'insufficient_wallet_balance',
                        ['wallet_balance' => round((float) $walletBalance, 2), 'order_total' => round($totalAmount, 2)]
                    );
                }

                $walletUsed = min((float) $walletBalance, $totalAmount);
                $totalAmount -= $walletUsed;
            }

            $orderPayload = [
                'order_number' => $this->generateOrderNumber(),
                'user_id' => $user->id,
                'vendor_id' => $vendorId,
                'restaurant_id' => $orderType === 'food' ? $restaurantId : null,
                'store_id' => $orderType === 'grocery' ? $storeId : null,
                'order_type' => $orderType,
                'status' => ($deliverySlot || $foodSchedule) ? 'SCHEDULED' : 'PENDING',
                'payment_status' => $walletUsed > 0 ? ($totalAmount <= 0.005 ? 'paid' : 'partial_paid') : 'pending',
                'payment_method' => $data['payment_method'] ?? 'cash_on_delivery',
                'address_id' => $addressId,
                'pickup_zone_id' => $pickupZone?->id,
                'drop_zone_id' => $dropZone?->id,
                'delivery_address_snapshot' => $addressSnapshot,
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'delivery_fee' => $deliveryFee,
                'delivery_gst_percent' => $deliveryGstPercent,
                'delivery_gst_amount' => $deliveryGstAmount,
                'packaging_fee' => $packagingFee,
                'handling_fee' => $handlingFee,
                'extra_distance_fee' => $extraDistanceFee,
                'weather_surcharge' => $weatherSurcharge,
                'platform_fee' => $platformFee,
                'total_amount' => $totalAmount + $walletUsed,
                'wallet_used' => $walletUsed,
                'coupon_discount' => $couponDiscount->major(),
                'coupon_code' => $couponCode,
                'gold_discount' => $goldDiscount,
                'rank_discount' => $rankDiscount,
                'customer_membership_id' => $gold['membership_id'] ?? null,
                'tip_amount' => $tipAmount,
                'customer_note' => $data['customer_note'] ?? null,
                'substitution_preference' => self::normalizeSubstitutionPreference($data['substitution_preference'] ?? null),
                'scheduled_at' => $scheduledAt,
                'scheduled_release_at' => $foodSchedule['scheduled_release_at'] ?? null,
                'delivery_slot_id' => $deliverySlotId,
                'timing_type' => $scheduledAt ? 'scheduled' : 'instant',
                'meta' => $meta ?: null,
                'idempotency_key' => $idempotencyKey,
                'idempotency_fingerprint' => $fingerprint,
            ];

            try {
                $order = Order::create($orderPayload);
            } catch (QueryException $e) {
                if ($idempotencyKey && $this->isUniqueViolation($e)) {
                    $existing = Order::where('user_id', $user->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing) {
                        $this->assertFingerprintMatches($existing, $fingerprint, $idempotencyKey);

                        return $existing->load('items');
                    }
                }

                throw $e;
            }

            if ($sourceCampaignId !== null) {
                // `source_campaign_id` lives on the orders table (R4-4) but
                // isn't in the Order $fillable, so persist it explicitly.
                $order->forceFill(['source_campaign_id' => $sourceCampaignId])->save();
            }

            foreach ($orderItems as $item) {
                $item['order_id'] = $order->id;
                OrderItem::create($item);
            }

            $this->inventoryService->reserveForOrder($order, $user->id);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => $order->status,
                'notes' => match (true) {
                    $deliverySlot !== null => "Scheduled for {$deliverySlot->slot_date->format('Y-m-d')} {$deliverySlot->label}",
                    $foodSchedule !== null => "Scheduled for {$foodSchedule['food_schedule']['label']}",
                    default => 'Order placed',
                },
                'changed_by' => $user->id,
                'changed_by_type' => 'customer',
            ]);

            if ($walletUsed > 0) {
                $this->walletService->debit(
                    $user,
                    'customer',
                    $walletUsed,
                    'DEBIT',
                    Order::class,
                    $order->id,
                    "Payment for order #{$order->order_number}",
                    'order:create:'.$order->order_number,
                    ['order_id' => $order->id]
                );
            }

            if ($coupon) {
                $this->couponService->recordRedemption($coupon, $user, $order->id, $couponDiscount, 'applied');
            }

            $cart->items()->delete();
            $cart->delete();

            $this->webhookNotifier->orderCreated($order);

            DB::afterCommit(function () use ($order, $user, $sourceCampaignId) {
                BroadcastOrderTracking::dispatch($order->id, [
                    ['type' => 'order_updated'],
                    ['type' => 'vendor_order_updated'],
                ]);

                // AI activity stream: server-side record of the placed order.
                app(ActivityTracker::class)->recordOrder($order);

                // R4-4: attribute the conversion to the sponsored surface so
                // the campaign's orders counter and the impression log reflect
                // it.
                if ($sourceCampaignId !== null) {
                    app(VendorAdImpressionService::class)->record(
                        $sourceCampaignId,
                        'checkout',
                        $user->id,
                        'order',
                        $order->id,
                        0.0,
                    );
                }
            });

            return $order->load('items');
        });
    }

    /**
     * Customer-facing substitution choices, canonicalised to the stored values
     * (contact|auto|none). Older clients send allow/contact_me/do_not_substitute.
     */
    public const SUBSTITUTION_PREFERENCES = ['contact', 'auto', 'none', 'allow', 'contact_me', 'do_not_substitute'];

    public static function normalizeSubstitutionPreference(?string $preference): string
    {
        return match ($preference) {
            'auto', 'allow' => 'auto',
            'none', 'do_not_substitute' => 'none',
            default => 'contact',
        };
    }

    /**
     * Per-unit pricing snapshot of an order line. For a markup-priced product
     * the vendor is owed vendor_unit_price and the platform earns
     * markup_amount; a legacy-priced product records only its customer price.
     *
     * @return array{customer_unit_price: float, vendor_unit_price: float|null, markup_amount: float, markup_rate: string|null}
     */
    private function markupLineSnapshot(Product $product, float $unitPrice, float $vendorUnitPrice): array
    {
        $customer = Money::fromMajor(round($unitPrice, 2));

        if ($product->markup_rate === null) {
            return [
                'customer_unit_price' => (float) $customer->major(),
                'vendor_unit_price' => null,
                'markup_amount' => 0,
                'markup_rate' => null,
            ];
        }

        $vendor = Money::fromMajor(round($vendorUnitPrice, 2));
        if ($vendor->compareTo($customer) > 0) {
            $vendor = $customer;
        }

        return [
            'customer_unit_price' => (float) $customer->major(),
            'vendor_unit_price' => (float) $vendor->major(),
            'markup_amount' => (float) $customer->sub($vendor)->major(),
            'markup_rate' => (string) $product->markup_rate,
        ];
    }

    /**
     * Rebuild the customer's cart for the order's vertical from the order's
     * still-available items (C6). Prices, variants, options and stock are
     * re-resolved from the catalogue; anything no longer orderable is
     * reported, never added.
     *
     * Every line is resolved before anything is written. The existing cart
     * of that vertical is replaced only when at least one line can be added;
     * when nothing is orderable the current cart is left untouched and
     * `cart` is null.
     *
     * @return array{cart: Cart|null, unavailable_items: array<int, array<string, mixed>>}
     */
    public function rebuildCartFromOrder(User $user, Order $order): array
    {
        return DB::transaction(function () use ($user, $order) {
            $order->loadMissing('items');
            $cartType = $order->order_type === 'grocery' ? 'grocery' : 'food';

            $firstProduct = Product::whereIn('id', $order->items->pluck('product_id')->filter())->first();

            if ($firstProduct) {
                $this->orderRules->assertOutletAcceptingOrders(
                    $firstProduct,
                    $cartType === 'grocery' && $this->orderRules->supportsScheduledDelivery($firstProduct)
                );
            }

            $unavailable = [];
            $quantities = [];
            $resolvedLines = [];

            foreach ($order->items as $item) {
                $reason = null;
                $product = $item->product_id ? Product::find($item->product_id) : null;

                try {
                    if (! $product || ! $product->is_active || ! $product->is_available
                        || (int) $product->vendor_id !== (int) $order->vendor_id) {
                        throw new OrderRuleException('This item is no longer available.', 'unavailable');
                    }

                    $variant = $this->orderRules->resolveVariant($product, $item->product_variant_id);
                    $unitPrice = $variant ? (float) $variant->price : (float) $product->price;
                    $enriched = null;
                    $selections = $this->optionService->normalizeSelections(
                        is_array($item->selected_options) ? $item->selected_options : null
                    );

                    if ($product->variationOptions()->where('is_active', true)->exists()) {
                        try {
                            $selections = $this->optionService->validateSelections($product, $selections);
                        } catch (\InvalidArgumentException $e) {
                            throw new OrderRuleException($e->getMessage(), 'options_changed');
                        }

                        $unitPrice = $this->optionService->resolveUnitPrice($product, $selections);
                        $enriched = $this->optionService->enrichSelections($product, $selections);
                    } else {
                        $selections = [];
                    }

                    $quantity = (int) $item->quantity;
                    $key = $product->id.':'.($variant?->id ?? 'null');
                    $this->orderRules->assertStockAvailable($product, $variant?->id, ($quantities[$key] ?? 0) + $quantity);
                    $quantities[$key] = ($quantities[$key] ?? 0) + $quantity;

                    $resolvedLines[] = [
                        'product_id' => $product->id,
                        'product_variant_id' => $variant?->id,
                        'unit_price' => $unitPrice,
                        'quantity' => $quantity,
                        'line_total' => round($unitPrice * $quantity, 2),
                        'selected_options' => $enriched,
                        'selected_addons' => null,
                        'special_instructions' => $item->special_instructions,
                        'line_signature' => $this->optionService->selectionSignature($selections),
                    ];
                } catch (OrderRuleException $e) {
                    $reason = $e->getMessage();
                }

                if ($reason !== null) {
                    $unavailable[] = [
                        'order_item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_name' => $item->product_name,
                        'quantity' => (int) $item->quantity,
                        'reason' => $reason,
                    ];
                }
            }

            // Nothing can be added back: keep the customer's current cart.
            if ($resolvedLines === []) {
                return ['cart' => null, 'unavailable_items' => $unavailable];
            }

            Cart::where('user_id', $user->id)->where('cart_type', $cartType)->each(function (Cart $cart) {
                $cart->items()->delete();
                $cart->delete();
            });

            $addressId = $order->address_id && $user->addresses()->whereKey($order->address_id)->exists()
                ? $order->address_id
                : null;

            $cart = Cart::create([
                'user_id' => $user->id,
                'cart_type' => $cartType,
                'vendor_id' => $order->vendor_id,
                'address_id' => $addressId,
                'subtotal' => 0,
                'discount' => 0,
                'tax' => 0,
                'delivery_fee' => 0,
                'total' => 0,
                'items_count' => 0,
            ]);

            foreach ($resolvedLines as $line) {
                CartItem::create(['cart_id' => $cart->id] + $line);
            }

            return ['cart' => $cart, 'unavailable_items' => $unavailable];
        });
    }

    /**
     * Customer cancellation (customer API). A cancellation the customer made
     * of their own order counts towards the automatic COD rule.
     */
    public function cancelOrder(Order $order, User $user, ?string $reason = null): Order
    {
        $cancelled = $this->deliveryService->cancelOrder($order, $user, $reason);

        if ((int) $cancelled->cancelled_by === (int) $user->id
            && (int) $cancelled->user_id === (int) $user->id) {
            app(CodCancellationRuleService::class)->handleCustomerCancellation($user);
        }

        return $cancelled;
    }

    /**
     * Authoritative delivery pricing for the order.
     *
     * Grocery resolves through GroceryDeliveryConfigService so Instant and
     * Scheduled Delivery are priced from their own configuration and the
     * resolved values are frozen onto the order. Food keeps its existing
     * service-prefixed behaviour untouched.
     *
     * Falls back to the cart's stored fee when coordinates are unavailable.
     *
     * @param  array<string, mixed>|null  $addressSnapshot
     * @return array<string, mixed>
     */
    private function resolveDeliveryPricing(
        string $orderType,
        float $fallback,
        float $subtotal,
        ?Vendor $vendor,
        ?array $addressSnapshot,
        string $deliveryMode,
        ?Zone $dropZone
    ): array {
        $distanceKm = $this->resolveDeliveryDistanceKm($vendor, $addressSnapshot);

        if ($orderType !== 'grocery') {
            // Food adds its configured packaging/handling line items here. They are
            // resolved from the destination zone rather than from the cart, so the
            // order is priced authoritatively at creation time and frozen on the
            // order row. A missing row is a hard error, never a global fallback.
            $zoneConfig = $this->zoneConfigs->requireForPricing(
                $dropZone,
                ZoneDeliveryConfig::MODULE_FOOD,
                ZoneDeliveryConfig::MODE_STANDARD
            );

            $settings = [
                'per_km' => (float) $zoneConfig['per_km'],
                'free_above' => $zoneConfig['free_above'],
                'gst_percent' => (float) $zoneConfig['gst_percent'],
                'free_km' => $zoneConfig['free_km'],
            ];
            $charges = [
                'packaging_charge' => (float) $zoneConfig['packaging_charge'],
                'handling_fee' => (float) $zoneConfig['handling_fee'],
            ];
            $partnerRate = $this->partnerRateFromConfig($zoneConfig);

            $zoneConfig['module'] = ZoneDeliveryConfig::MODULE_FOOD;
            $zoneConfig['delivery_mode'] = ZoneDeliveryConfig::MODE_STANDARD;
            $zoneConfig['scheduled_delivery_type'] = null;

            $explained = $distanceKm === null
                ? ['fee' => $fallback, 'free' => false, 'reason' => null]
                : $this->deliveryFeeService->explainWithSettings($settings, $subtotal, $distanceKm);

            $zoneConfig['free_delivery_reason'] = $explained['reason'];

            return [
                'delivery_fee' => $explained['fee'],
                'delivery_gst_percent' => (float) $settings['gst_percent'],
                'packaging_fee' => $charges['packaging_charge'],
                'handling_fee' => $charges['handling_fee'],
                'admin_delivery_cost' => $distanceKm === null
                    ? null
                    : round((float) $zoneConfig['admin_per_km'] * $distanceKm, 2),
                'distance_km' => $distanceKm,
                'config' => $zoneConfig,
                'partner_rate' => $partnerRate,
                'free_delivery_reason' => $explained['reason'],
            ];
        }

        $config = $this->groceryDeliveryConfig->resolve($deliveryMode, $dropZone);
        $partnerRate = $this->partnerRateFromConfig($config);

        if (($config['scheduled_delivery_type'] ?? null) === 'free') {
            $config['free_delivery_reason'] = 'scheduled_free';
        } elseif ($distanceKm === null) {
            $config['free_delivery_reason'] = null;
        } else {
            $config['free_delivery_reason'] = $this->deliveryFeeService
                ->explainWithSettings([
                    'per_km' => (float) $config['per_km'],
                    'free_above' => $config['free_above'],
                    'free_km' => $config['free_km'],
                    'gst_percent' => (float) $config['gst_percent'],
                ], $subtotal, $distanceKm)['reason'];
        }

        if ($distanceKm === null) {
            // Nothing chargeable can be computed without a distance, so the cart
            // amount is kept as-is and the per-parcel funding still applies.
            return [
                'delivery_fee' => ($config['scheduled_delivery_type'] ?? null) === 'free'
                    ? 0.0
                    : $fallback,
                'delivery_gst_percent' => (float) $config['gst_percent'],
                'packaging_fee' => round((float) $config['packaging_charge'], 2),
                'handling_fee' => round((float) $config['handling_fee'], 2),
                'admin_delivery_cost' => $this->groceryDeliveryConfig->adminDeliveryCost($config, null),
                'distance_km' => null,
                'config' => $config,
                'partner_rate' => $partnerRate,
                'free_delivery_reason' => $config['free_delivery_reason'],
            ];
        }

        $deliveryFee = $this->groceryDeliveryConfig->customerDeliveryFee(
            $this->deliveryFeeService,
            $config,
            $subtotal,
            $distanceKm
        );

        return [
            'delivery_fee' => $deliveryFee,
            'delivery_gst_percent' => (float) $config['gst_percent'],
            'packaging_fee' => round((float) $config['packaging_charge'], 2),
            'handling_fee' => round((float) $config['handling_fee'], 2),
            'admin_delivery_cost' => $this->groceryDeliveryConfig->adminDeliveryCost($config, $distanceKm),
            'distance_km' => $distanceKm,
            'config' => $config,
            'partner_rate' => $partnerRate,
            'free_delivery_reason' => $config['free_delivery_reason'],
        ];
    }

    /**
     * Freeze the partner rate that belongs to the exact configuration used to
     * price the order. Scheduled Grocery short-circuits this with its per-parcel
     * admin-funded amount, but the snapshot still records the same row's values.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function partnerRateFromConfig(array $config): array
    {
        return [
            'per_km' => (float) ($config['admin_per_km'] ?? 0),
            'per_km_key' => $config['keys']['admin_per_km'] ?? null,
            'free_distance_km' => $config['free_km'] ?? null,
            'free_distance_earning' => (float) ($config['partner_free_distance_earning'] ?? 0),
            'free_distance_earning_key' => $config['keys']['partner_free_distance_earning'] ?? null,
        ];
    }

    /**
     * Order creation must not silently reprice a cart the customer already saw.
     *
     * Carts priced by the live API carry the quote they displayed. Legacy carts
     * (created directly, or before the quote existed) have no quote and skip
     * this check, which preserves their previous behaviour.
     */
    private function assertCartQuoteMatches(
        Cart $cart,
        float $deliveryFee,
        float $deliveryGstAmount,
        float $packagingFee,
        float $handlingFee,
        float $extraDistanceFee = 0.0,
        float $weatherSurcharge = 0.0
    ): void {
        $quote = $cart->pricing_quote;

        if (! is_array($quote) || (int) ($quote['version'] ?? 0) !== 1) {
            return;
        }

        // The cart had no destination when it was priced, so there is no
        // customer-facing delivery amount to protect. Order creation must now
        // resolve and price the supplied destination authoritatively.
        if (($quote['requires_delivery_address'] ?? false) === true) {
            return;
        }

        $authoritative = [
            'delivery_fee' => $deliveryFee,
            'delivery_gst_amount' => $deliveryGstAmount,
            'packaging_fee' => $packagingFee,
            'handling_fee' => $handlingFee,
            'extra_distance_fee' => $extraDistanceFee,
            'weather_surcharge' => $weatherSurcharge,
        ];

        foreach ($authoritative as $field => $value) {
            if (abs((float) ($quote[$field] ?? 0) - $value) > 0.009) {
                throw DeliveryConfigurationException::quoteChanged();
            }
        }
    }

    /**
     * A Gold discount the customer saw on the cart must not silently shrink
     * at checkout (membership expired, order limit reached, plan changed).
     * A larger discount is fine: the customer pays less than quoted.
     */
    private function assertGoldQuoteHonoured(Cart $cart, float $goldDiscount): void
    {
        $quote = $cart->pricing_quote;

        if (! is_array($quote) || (int) ($quote['version'] ?? 0) !== 1 || ! array_key_exists('gold_discount', $quote)) {
            return;
        }

        if ((float) $quote['gold_discount'] - $goldDiscount > 0.009) {
            throw DeliveryConfigurationException::quoteChanged();
        }
    }

    /**
     * A rank member discount the customer saw on the cart must not silently
     * shrink at checkout (rank changed, admin edited the rank benefits).
     */
    private function assertRankQuoteHonoured(Cart $cart, float $rankDiscount): void
    {
        $quote = $cart->pricing_quote;

        if (! is_array($quote) || (int) ($quote['version'] ?? 0) !== 1 || ! array_key_exists('rank_discount', $quote)) {
            return;
        }

        if ((float) $quote['rank_discount'] - $rankDiscount > 0.009) {
            throw DeliveryConfigurationException::quoteChanged();
        }
    }

    /**
     * Vendor-to-drop delivery distance for the order, or null when either
     * endpoint is missing.
     *
     * @param  array<string, mixed>|null  $addressSnapshot
     */
    private function resolveDeliveryDistanceKm(?Vendor $vendor, ?array $addressSnapshot): ?float
    {
        $fromLat = $vendor?->latitude;
        $fromLng = $vendor?->longitude;
        $toLat = $addressSnapshot['latitude'] ?? null;
        $toLng = $addressSnapshot['longitude'] ?? null;

        if ($fromLat === null || $fromLng === null || $toLat === null || $toLng === null) {
            return null;
        }

        return $this->deliveryFeeService->distanceKm(
            (float) $fromLat,
            (float) $fromLng,
            (float) $toLat,
            (float) $toLng,
        );
    }

    /**
     * Resolve pickup (vendor) and drop (delivery address) zones and enforce
     * serviceability. Bootstrap mode (no active zones for the service) allows
     * the order and snapshots null zones, preserving pre-zone behaviour.
     *
     * The drop zone is returned to the caller so the exact same zone prices the
     * order and is snapshotted on it.
     *
     * @param  array<string, mixed>|null  $addressSnapshot
     * @return array{0: Zone|null, 1: Zone|null}
     *
     * @throws \Exception when the vendor or drop address is outside the service area
     * @throws ZoneServiceClosedException when the service is paused in either zone
     */
    protected function resolveOrderZones(string $orderType, ?Vendor $vendor, ?array $addressSnapshot): array
    {
        $pickupZone = $vendor?->zone_id ? Zone::find($vendor->zone_id) : null;

        if ($pickupZone === null && $vendor?->latitude !== null && $vendor?->longitude !== null) {
            $pickupCheck = $this->zoneService->isServiceable(
                (float) $vendor->latitude,
                (float) $vendor->longitude,
                $orderType
            );

            if (! $pickupCheck['serviceable']
                && ! in_array($pickupCheck['reason'], [ZoneService::REASON_NO_ZONE, ZoneService::REASON_TEMPORARILY_CLOSED], true)) {
                throw new \Exception('Store is outside the delivery service area');
            }

            $pickupZone = $pickupCheck['zone'] ? Zone::find($pickupCheck['zone']['id']) : null;
        }

        $dropLat = $addressSnapshot['latitude'] ?? null;
        $dropLng = $addressSnapshot['longitude'] ?? null;

        if (($dropLat === null || $dropLng === null) && $this->zoneConfigs->zonesConfigured()) {
            throw DeliveryConfigurationException::addressRequired();
        }

        $dropZone = $dropLat !== null && $dropLng !== null
            ? $this->zoneService->resolve((float) $dropLat, (float) $dropLng, $orderType)
            : null;

        // Once zones exist, every delivery must resolve to one. There is no
        // "outside all zones" or cross-zone price that could legitimately apply:
        // the destination zone is what supplies the mandatory configuration.
        if ($dropZone === null && $this->zoneConfigs->zonesConfigured()) {
            throw new \Exception('Delivery address is outside the store service area');
        }

        // An admin may have paused this service in the customer's zone or in
        // the store's zone (riot, festival, weather...). Refuse the order with
        // the customer-facing reason and expected reopen time.
        $closures = app(ZoneClosureService::class);
        $closures->assertOpen($dropZone, $orderType);
        $closures->assertOpen($pickupZone, $orderType);

        return [$pickupZone, $dropZone];
    }

    /**
     * Canonical, stable fingerprint of the client-supplied order payload.
     * Two requests sharing an idempotency key must produce the exact same
     * fingerprint or the second one is rejected (409 semantics).
     */
    private function fingerprint(array $data): string
    {
        $canonical = [
            'order_type' => $data['order_type'] ?? null,
            'payment_method' => $data['payment_method'] ?? null,
            'address_id' => $data['address_id'] ?? null,
            'scheduled_at' => isset($data['scheduled_at']) ? (string) $data['scheduled_at'] : null,
            'delivery_slot_id' => $data['delivery_slot_id'] ?? null,
            'coupon_code' => $data['coupon_code'] ?? null,
            'customer_note' => $data['customer_note'] ?? null,
            'substitution_preference' => $data['substitution_preference'] ?? null,
            'tip_amount' => $data['tip_amount'] ?? null,
        ];
        // Only part of the fingerprint when sent, so keys stored before
        // scheduled food orders existed keep replaying.
        if (! empty($data['scheduled_for'])) {
            $canonical['scheduled_for'] = (string) $data['scheduled_for'];
        }

        ksort($canonical);

        return hash('sha256', json_encode($canonical));
    }

    private function assertFingerprintMatches(Order $existing, ?string $fingerprint, ?string $idempotencyKey): void
    {
        if ($fingerprint !== null && $existing->idempotency_fingerprint !== null
            && $existing->idempotency_fingerprint !== $fingerprint) {
            throw new \Exception('Idempotency key already used with a different payload');
        }
    }

    private function generateOrderNumber(): string
    {
        return 'ORD_'.date('Ymd').'_'.strtoupper(Str::random(8));
    }

    /**
     * Product prices are tax-inclusive: the tax component of a line is
     * extracted from the line total rather than added on top of it.
     *
     * lineTotal = priceIncludingTax
     * tax = lineTotal * rate / (100 + rate)
     */
    private function extractInclusiveTax(float $lineTotal, float $taxRate): float
    {
        return round($lineTotal * $taxRate / (100 + $taxRate), 2);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }
}
