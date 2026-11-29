<?php

namespace App\Http\Controllers\API;

use App\Exceptions\DeliveryConfigurationException;
use App\Exceptions\OrderRuleException;
use App\Exceptions\ZoneServiceClosedException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CouponService;
use App\Services\CustomerRankBenefitService;
use App\Services\Delivery\CartDeliveryEtaService;
use App\Services\Delivery\ZoneWeatherService;
use App\Services\Food\ProductAvailabilityService;
use App\Services\Food\ScheduledFoodOrderService;
use App\Services\GoldMembershipService;
use App\Services\Maps\ZoneClosureService;
use App\Services\Maps\ZoneService;
use App\Services\OrderRulesService;
use App\Services\Pricing\DeliveryDistanceRuleService;
use App\Services\Pricing\DeliveryFeeService;
use App\Services\Pricing\GroceryDeliveryConfigService;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\Pricing\PricingOptionsService;
use App\Services\Pricing\ZoneDeliveryConfigService;
use App\Services\ProductOptionService;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CartController extends BaseController
{
    public function __construct(
        private CouponService $couponService,
        private DeliveryFeeService $deliveryFeeService,
        private GroceryDeliveryConfigService $groceryDeliveryConfig,
        private ProductOptionService $optionService,
        private ZoneService $zoneService,
        private ZoneDeliveryConfigService $zoneConfigs,
        private OrderRulesService $orderRules,
        private CartDeliveryEtaService $cartEta,
        private ScheduledFoodOrderService $scheduledFoodOrders,
        private DeliveryDistanceRuleService $distanceRules,
    ) {}

    public function show(Request $request)
    {
        $query = Cart::where('user_id', $request->user()->id)
            ->with(['items.product', 'items.productVariant']);

        if ($request->has('type')) {
            $query->where('cart_type', $request->type);
        }

        $cart = $query->first();

        if ($cart) {
            // A booked slot that has already passed can never be honoured;
            // drop it so the cart shows order-now instead of a past time.
            if ($cart->scheduled_for !== null && $cart->scheduled_for->lte(now())) {
                $cart->update(['scheduled_for' => null]);
            }

            $invalid = $this->invalidOptionSelection($cart);

            if ($invalid) {
                return $this->error('One or more selected options are no longer available.', null, 400);
            }

            $this->recalculateCart($cart);
            $cart = $cart->fresh(['items.product', 'items.productVariant']);

            // Server distance/ETA quote to the cart's delivery address, so the
            // cart never works out its own straight-line estimate. Read-only:
            // the cart is not saved after this attribute is set.
            $cart->setAttribute('delivery_eta', $this->cartEta->forCart($cart));
        }

        return $this->success([
            'cart' => $cart,
            'items' => $cart?->items ?? [],
        ]);
    }

    public function addItem(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_id' => 'required|exists:products,id',
            'product_variant_id' => 'sometimes|exists:product_variants,id',
            'quantity' => 'required|integer|min:1',
            'cart_type' => 'sometimes|in:food,grocery',
            'selected_options' => 'sometimes|array',
            'selected_addons' => 'sometimes|array',
            'special_instructions' => 'sometimes|string|max:500',
            // Food only: book the cart for one of the restaurant's
            // schedule_slots, so a closed restaurant can still be ordered from.
            'scheduled_for' => 'sometimes|nullable|date',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $product = Product::find($request->product_id);

            if (! $product) {
                return $this->error('Product not found', null, 404);
            }

            if (! $product->is_active || ! $product->is_available) {
                return $this->error('Product is not available', null, 400);
            }

            // Scheduled availability windows (R4-5) — refuse an item that is
            // currently outside its weekly/date-range/one-off window.
            $availability = app(ProductAvailabilityService::class)->evaluate($product);
            if (! $availability['available']) {
                $message = $availability['note'] ?: 'This item is not available right now.';

                return $this->error($message, [
                    'reason' => [$availability['reason']],
                    'next_available_at' => [$availability['next_available_at']],
                ], 400);
            }

            $cartType = $request->cart_type ?? 'food';

            // Refuse the item while an admin has paused this service in the
            // store's zone or the customer's delivery zone.
            $this->assertServiceOpenForCart($request->user(), $cartType, $product->vendor_id);

            // A food cart booked for a later slot (sent now, or already on the
            // cart for this vendor) may hold items while the restaurant is
            // closed; the slot is re-validated at checkout.
            $scheduledSlot = $cartType === 'food'
                ? $this->resolveScheduledSlot($request, $product)
                : null;

            // Approved, open and inside operating hours. A grocery store that
            // takes scheduled slots may be browsed into a cart while closed;
            // instant checkout re-checks the hours at placement.
            $this->orderRules->assertOutletAcceptingOrders(
                $product,
                ($cartType === 'grocery' && $this->orderRules->supportsScheduledDelivery($product))
                    || $scheduledSlot !== null
            );

            // The variant must belong to this product; its price is read from
            // the database, never from the client.
            $variant = $this->orderRules->resolveVariant($product, $request->input('product_variant_id'));

            $normalized = $this->optionService->mergeAddons(
                $request->selected_addons,
                $this->optionService->normalizeSelections($request->selected_options)
            );
            $hasOptionGroups = $product->variationOptions()->where('is_active', true)->exists();

            if ($hasOptionGroups) {
                $selections = $this->optionService->validateSelections($product, $normalized);
                $unitPrice = $this->optionService->resolveUnitPrice($product, $selections);
                $enrichedOptions = $this->optionService->enrichSelections($product, $selections);
                $signature = $this->optionService->selectionSignature($selections);
            } else {
                if ($normalized !== []) {
                    throw new OrderRuleException('This product has no customisation options.', 'options_not_supported');
                }

                $unitPrice = $variant ? (float) $variant->price : (float) $product->price;
                $enrichedOptions = null;
                $signature = $this->optionService->selectionSignature([]);
            }

            $vendorId = $product->vendor_id;

            $cart = Cart::firstOrCreate(
                [
                    'user_id' => $request->user()->id,
                    'cart_type' => $cartType,
                ],
                [
                    'vendor_id' => $vendorId,
                    'subtotal' => 0,
                    'discount' => 0,
                    'tax' => 0,
                    'delivery_fee' => 0,
                    'total' => 0,
                    'items_count' => 0,
                ]
            );

            if ($cart->vendor_id && $cart->vendor_id !== $vendorId && $cart->items()->exists()) {
                return $this->error('Cannot add items from a different store to the cart', null, 400);
            }

            if ($cart->vendor_id !== $vendorId) {
                $cart->update([
                    'vendor_id' => $vendorId,
                    'coupon_code' => null,
                    'scheduled_for' => null,
                ]);
            }

            if ($scheduledSlot !== null && $request->filled('scheduled_for')) {
                $cart->update(['scheduled_for' => $scheduledSlot]);
            }

            $variantId = $variant?->id;

            $existingItem = CartItem::where('cart_id', $cart->id)
                ->where('product_id', $request->product_id)
                ->where('product_variant_id', $variantId)
                ->get()
                ->first(fn ($item) => $this->signatureForItem($item) === $signature);

            // Stock is checked against everything of this product/variant the
            // cart will hold, not only at checkout.
            $alreadyInCart = (int) CartItem::where('cart_id', $cart->id)
                ->where('product_id', $product->id)
                ->where('product_variant_id', $variantId)
                ->sum('quantity');
            $this->orderRules->assertStockAvailable($product, $variantId, $alreadyInCart + (int) $request->quantity);

            if ($existingItem) {
                $newQuantity = (int) $existingItem->quantity + (int) $request->quantity;

                $existingItem->update([
                    'quantity' => $newQuantity,
                    'unit_price' => $unitPrice,
                    'selected_options' => $enrichedOptions,
                    'selected_addons' => null,
                    'line_signature' => $signature,
                    'line_total' => round($newQuantity * $unitPrice, 2),
                ]);
            } else {
                CartItem::create([
                    'cart_id' => $cart->id,
                    'product_id' => $request->product_id,
                    'product_variant_id' => $variantId,
                    'unit_price' => $unitPrice,
                    'quantity' => $request->quantity,
                    'line_total' => round($unitPrice * $request->quantity, 2),
                    'selected_options' => $enrichedOptions,
                    // Add-ons are merged into the validated, priced selected_options.
                    'selected_addons' => null,
                    'special_instructions' => $request->special_instructions,
                    'line_signature' => $signature,
                ]);
            }

            $this->recalculateCart($cart);

            return $this->success($cart->fresh(['items.product', 'items.productVariant']), 'Item added to cart');
        } catch (OrderRuleException $e) {
            return $this->error($e->getMessage(), array_filter([
                'reason' => [$e->reason],
                'schedule_slots' => $e->context['schedule_slots'] ?? null,
            ], fn ($value) => $value !== null), 422);
        } catch (ZoneServiceClosedException $e) {
            return $e->render();
        } catch (\InvalidArgumentException $e) {
            return $this->error($this->safeMessage($e), null, 400);
        } catch (DeliveryConfigurationException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Throw the closure error when the service is paused in the store's zone
     * or in the zone of the customer's delivery address (the cart's selected
     * address, else their default address).
     *
     * @throws ZoneServiceClosedException
     */
    private function assertServiceOpenForCart(User $user, string $cartType, ?int $vendorId): void
    {
        $closures = app(ZoneClosureService::class);

        $closures->assertOpen($vendorId ? Vendor::query()->whereKey($vendorId)->value('zone_id') : null, $cartType);

        $addressId = Cart::query()->where('user_id', $user->id)->where('cart_type', $cartType)->value('address_id');
        $address = ($addressId ? $user->addresses()->find($addressId) : null)
            ?? $user->addresses()->where('is_default', true)->first();

        if ($address?->latitude !== null && $address?->longitude !== null) {
            $closures->assertOpen(
                $this->zoneService->resolve((float) $address->latitude, (float) $address->longitude, $cartType),
                $cartType
            );
        }
    }

    public function updateItem(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $item = CartItem::where('id', $id)
                ->whereHas('cart', fn ($q) => $q->where('user_id', $request->user()->id))
                ->first();

            if (! $item) {
                return $this->error('Cart item not found', null, 404);
            }

            if ((int) $request->quantity > (int) $item->quantity && $item->product) {
                $otherLines = (int) CartItem::where('cart_id', $item->cart_id)
                    ->where('product_id', $item->product_id)
                    ->where('product_variant_id', $item->product_variant_id)
                    ->where('id', '!=', $item->id)
                    ->sum('quantity');
                $this->orderRules->assertStockAvailable($item->product, $item->product_variant_id, $otherLines + (int) $request->quantity);
            }

            $item->update([
                'quantity' => $request->quantity,
                'line_total' => round($item->unit_price * $request->quantity, 2),
            ]);

            $this->recalculateCart($item->cart);

            return $this->success($item->cart->fresh(['items.product']), 'Cart updated');
        } catch (OrderRuleException $e) {
            return $this->error($e->getMessage(), ['reason' => [$e->reason]], 422);
        } catch (DeliveryConfigurationException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function removeItem(Request $request, $id)
    {
        try {
            $item = CartItem::where('id', $id)
                ->whereHas('cart', fn ($q) => $q->where('user_id', $request->user()->id))
                ->first();

            if (! $item) {
                return $this->error('Cart item not found', null, 404);
            }

            $cart = $item->cart;
            $item->delete();

            if ($cart->items()->count() === 0) {
                $cart->update([
                    'subtotal' => 0,
                    'tax' => 0,
                    'discount' => 0,
                    'gold_discount' => 0,
                    'rank_discount' => 0,
                    'delivery_gst_amount' => 0,
                    'total' => 0,
                    'items_count' => 0,
                    'coupon_code' => null,
                    // An emptied cart starts over as an order-now cart.
                    'scheduled_for' => null,
                ]);

                return $this->success($cart->fresh(['items.product', 'items.productVariant']), 'Cart is now empty');
            }

            $this->recalculateCart($cart);

            return $this->success($cart->fresh(['items.product']), 'Item removed');
        } catch (DeliveryConfigurationException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Book the food cart for a later delivery slot (one of the restaurant's
     * `schedule_slots`), or clear it with `scheduled_for: null` to order now.
     */
    public function setSchedule(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'cart_type' => 'sometimes|in:food',
            'scheduled_for' => 'present|nullable|date',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $cart = Cart::where('user_id', $request->user()->id)
            ->where('cart_type', 'food')
            ->with('items.product')
            ->first();

        if (! $cart || $cart->items->isEmpty()) {
            return $this->error('Cart is empty', null, 400);
        }

        if ($request->input('scheduled_for') === null) {
            $cart->update(['scheduled_for' => null]);

            return $this->success($cart->fresh(['items.product', 'items.productVariant']), 'Delivering as soon as possible');
        }

        $restaurantId = $cart->items->pluck('product.restaurant_id')->filter()->first();
        $restaurant = $restaurantId ? Restaurant::find($restaurantId) : null;

        if (! $restaurant) {
            return $this->error('This cart cannot be scheduled.', ['reason' => ['scheduling_not_supported']], 422);
        }

        try {
            $slot = $this->scheduledFoodOrders->assertBookable($restaurant, $request->input('scheduled_for'));
        } catch (OrderRuleException $e) {
            return $this->error($e->getMessage(), array_filter([
                'reason' => [$e->reason],
                'schedule_slots' => $e->context['schedule_slots'] ?? null,
            ], fn ($value) => $value !== null), 422);
        }

        $cart->update(['scheduled_for' => $slot]);

        return $this->success($cart->fresh(['items.product', 'items.productVariant']), 'Delivery time scheduled');
    }

    /**
     * The validated slot a food cart line is being added for: the slot sent
     * with the request, otherwise one already saved on this vendor's cart
     * that is still bookable. Null for an order-now cart.
     *
     * @throws OrderRuleException when a sent slot is not bookable
     */
    private function resolveScheduledSlot(Request $request, Product $product): ?Carbon
    {
        $restaurant = $product->restaurant_id ? Restaurant::find($product->restaurant_id) : null;

        if (! $restaurant) {
            return null;
        }

        if ($request->filled('scheduled_for')) {
            return $this->scheduledFoodOrders->assertBookable($restaurant, $request->input('scheduled_for'));
        }

        $cart = Cart::where('user_id', $request->user()->id)->where('cart_type', 'food')->first();

        if (! $cart || $cart->scheduled_for === null || (int) $cart->vendor_id !== (int) $product->vendor_id) {
            return null;
        }

        try {
            return $this->scheduledFoodOrders->assertBookable($restaurant, $cart->scheduled_for);
        } catch (OrderRuleException) {
            return null;
        }
    }

    public function setDeliveryAddress(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'address_id' => 'nullable|integer',
            'cart_type' => 'sometimes|in:food,grocery',
            'delivery_mode' => 'sometimes|in:instant,scheduled',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $cartType = $request->cart_type ?? 'food';

            $cart = Cart::where('user_id', $request->user()->id)
                ->where('cart_type', $cartType)
                ->first();

            if (! $cart || $cart->items()->doesntExist()) {
                return $this->error('Cart is empty', null, 400);
            }

            if ($request->address_id !== null) {
                $address = $request->user()->addresses()->find($request->address_id);

                if (! $address) {
                    return $this->error('Address not found', null, 404);
                }
            }

            // An omitted mode keeps whatever the customer already selected, so
            // setting only the address cannot silently reset a Scheduled cart.
            $cart->update([
                'address_id' => $request->address_id,
                'delivery_mode' => $cart->cart_type === 'grocery'
                    ? ($request->delivery_mode ?? $cart->delivery_mode ?? GroceryDeliveryConfigService::MODE_INSTANT)
                    : GroceryDeliveryConfigService::MODE_INSTANT,
            ]);

            $this->recalculateCart($cart);

            return $this->success($cart->fresh(['items.product', 'items.productVariant']), 'Delivery address updated');
        } catch (DeliveryConfigurationException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function applyCoupon(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'code' => 'required|string|max:50',
            'cart_type' => 'sometimes|in:food,grocery',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $cart = $this->couponTargetCart($request);

            if ($cart === false) {
                return $this->error('Choose which cart to apply the coupon to', ['cart_type' => ['The cart type field is required when you have more than one cart.']], 422);
            }

            if (! $cart || $cart->items->isEmpty()) {
                return $this->error('Cart is empty', null, 400);
            }

            $coupon = Coupon::where('code', $request->code)->first();

            if (! $coupon) {
                return $this->error('Invalid or expired coupon', null, 400);
            }

            $subtotal = Money::fromMajor($cart->subtotal);

            try {
                $this->couponService->validateForUser($coupon, $request->user(), $subtotal, [
                    'service' => $cart->cart_type,
                    'vendor_id' => $cart->vendor_id,
                    'payment_method' => null,
                    'category_ids' => $cart->items->pluck('product.category_id')->filter()->all(),
                    'product_ids' => $cart->items->pluck('product_id')->all(),
                    'eligible_subtotal' => $this->couponService->eligibleSubtotal($cart->items),
                ]);
            } catch (\Exception $e) {
                return $this->error($this->safeMessage($e), null, 400);
            }

            $cart->update([
                'coupon_code' => $coupon->code,
            ]);

            $this->recalculateCart($cart);

            return $this->success($cart->fresh(['items.product', 'items.productVariant']), 'Coupon applied');
        } catch (DeliveryConfigurationException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function removeCoupon(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'cart_type' => 'sometimes|in:food,grocery',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $cart = $this->couponTargetCart($request);

            if ($cart === false) {
                return $this->error('Choose which cart to remove the coupon from', ['cart_type' => ['The cart type field is required when you have more than one cart.']], 422);
            }

            if (! $cart) {
                return $this->error('Cart not found', null, 404);
            }

            $cart->update([
                'coupon_code' => null,
            ]);

            $this->recalculateCart($cart);

            return $this->success($cart->fresh(), 'Coupon removed');
        } catch (DeliveryConfigurationException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * The cart a coupon call targets. A customer can hold a food and a grocery
     * cart at once, so the call names its cart with `cart_type`. Older clients
     * that omit it still work while only one cart exists; with both carts the
     * request is ambiguous when both carts hold items, and `false` is returned so the caller can reject it
     * instead of silently changing the wrong cart.
     */
    private function couponTargetCart(Request $request): Cart|false|null
    {
        $query = Cart::where('user_id', $request->user()->id)->with('items.product');

        if ($request->filled('cart_type')) {
            return $query->where('cart_type', $request->input('cart_type'))->first();
        }

        $carts = $query->get();
        $withItems = $carts->filter(fn (Cart $cart) => $cart->items->isNotEmpty());

        if ($withItems->count() > 1) {
            return false;
        }

        return $withItems->first() ?? $carts->first();
    }

    public function clear(Request $request)
    {
        try {
            Cart::where('user_id', $request->user()->id)->each(function ($cart) {
                $cart->items()->delete();
                $cart->delete();
            });

            return $this->success(null, 'Cart cleared');
        } catch (DeliveryConfigurationException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    private function invalidOptionSelection(Cart $cart): bool
    {
        foreach ($cart->items as $item) {
            $product = $item->product;

            if (! $product || ! $product->is_active || ! $product->is_available) {
                return true;
            }

            $selections = $this->optionService->normalizeSelections($item->selected_options);

            if ($selections === []) {
                continue;
            }

            try {
                $this->optionService->validateSelections($product, $selections);
            } catch (\InvalidArgumentException) {
                return true;
            }
        }

        return false;
    }

    private function signatureForItem(CartItem $item): string
    {
        return $this->optionService->selectionSignature(
            $this->optionService->normalizeSelections($item->selected_options)
        );
    }

    /**
     * Re-price a cart and freeze its pricing quote. Public so the reorder
     * flow can price a rebuilt cart exactly like the cart endpoints do.
     */
    public function recalculateCart(Cart $cart): void
    {
        $cart->load(['items.product.variationOptions.values']);

        foreach ($cart->items as $item) {
            $product = $item->product;

            if ($product && $product->variationOptions->contains(fn ($group) => $group->is_active)) {
                $selections = $this->optionService->normalizeSelections($item->selected_options);

                if ($selections !== []) {
                    $item->update([
                        'unit_price' => $this->optionService->resolveUnitPrice($product, $selections),
                        'selected_options' => $this->optionService->enrichSelections($product, $selections),
                        'line_signature' => $this->optionService->selectionSignature($selections),
                        'line_total' => round((float) $this->optionService->resolveUnitPrice($product, $selections) * $item->quantity, 2),
                    ]);

                    continue;
                }
            }

            $item->update(['line_signature' => $this->optionService->selectionSignature([])]);
        }

        $subtotal = (float) $cart->items->sum('line_total');
        $tax = 0.0;

        $discountPaise = 0;
        $couponCode = $cart->coupon_code;

        if ($couponCode) {
            $coupon = Coupon::where('code', $couponCode)->first();

            if ($coupon && $cart->user) {
                try {
                    $eligibleSubtotal = $this->couponService->eligibleSubtotal($cart->items);
                    $this->couponService->validateForUser($coupon, $cart->user, Money::fromMajor($subtotal), [
                        'service' => $cart->cart_type,
                        'vendor_id' => $cart->vendor_id,
                        'payment_method' => null,
                        'category_ids' => $cart->items->pluck('product.category_id')->filter()->all(),
                        'product_ids' => $cart->items->pluck('product_id')->all(),
                        'eligible_subtotal' => $eligibleSubtotal,
                    ]);
                    $discountPaise = $this->couponService->calculateDiscount($coupon, $eligibleSubtotal)->paise();
                } catch (\Exception $e) {
                    $couponCode = null;
                }
            } else {
                $couponCode = null;
            }
        }

        $deliveryDistance = null;
        $deliveryZone = null;

        // One delivery destination per cart: the address the customer picked,
        // or — while nothing is selected — the default saved address falling
        // back to any saved address. Pricing has always used that rule, but the
        // resolved address was never written back, so `cart.address_id` stayed
        // null: the cart then asked the customer to "Choose address" forever
        // and the order payload carried no destination. Persist the resolution
        // here so the cart row, the quote and the order request all agree.
        $deliveryAddress = $cart->address_id
            ? $cart->user?->addresses()->find($cart->address_id)
            : null;

        if ($deliveryAddress === null && $cart->user) {
            $deliveryAddress = $cart->user->addresses()
                ->where('is_default', true)
                ->first()
                ?? $cart->user->addresses()->first();

            $resolvedAddressId = $deliveryAddress?->id ?? null;

            // Also clears a stale id whose address has since been deleted.
            if ($cart->address_id !== $resolvedAddressId) {
                $cart->update(['address_id' => $resolvedAddressId]);
            }
        }

        if ($cart->vendor?->latitude !== null && $cart->vendor?->longitude !== null) {
            if ($deliveryAddress?->latitude !== null && $deliveryAddress?->longitude !== null) {
                $deliveryDistance = $this->deliveryFeeService->distanceKm(
                    (float) $cart->vendor->latitude,
                    (float) $cart->vendor->longitude,
                    (float) $deliveryAddress->latitude,
                    (float) $deliveryAddress->longitude,
                );

                // The delivery DESTINATION decides which zone's configuration
                // prices this cart. A client-supplied zone is never consulted.
                $deliveryZone = $this->zoneService->resolve(
                    (float) $deliveryAddress->latitude,
                    (float) $deliveryAddress->longitude,
                    $cart->cart_type
                );
            }
        }

        // Without a destination we cannot resolve a mandatory zone config. Keep
        // the cart usable (no delivery line yet) and require an address at
        // checkout; do NOT silently price the cart with global settings.
        $pricingUnavailable = $deliveryAddress?->latitude === null
            || $deliveryAddress?->longitude === null;

        $pricingUnavailable = $pricingUnavailable && $this->zoneConfigs->zonesConfigured();

        // Grocery resolves through the Instant/Scheduled configuration so the cart
        // preview matches what checkout will charge. Food adds its own configured
        // packaging/handling line items on top of the unchanged distance fee.
        $pricingConfig = null;
        $foodSettings = null;

        if ($pricingUnavailable) {
            $deliveryFee = 0.0;
            $deliveryGstPercent = 0.0;
            $packagingFee = 0.0;
            $handlingFee = 0.0;
        } elseif ($cart->cart_type === 'grocery') {
            $config = $this->groceryDeliveryConfig->resolve(
                $cart->delivery_mode === GroceryDeliveryConfigService::MODE_SCHEDULED
                    ? GroceryDeliveryConfigService::MODE_SCHEDULED
                    : GroceryDeliveryConfigService::MODE_INSTANT,
                $deliveryZone
            );
            $pricingConfig = $config;

            $deliveryFee = $this->groceryDeliveryConfig->customerDeliveryFee(
                $this->deliveryFeeService,
                $config,
                $subtotal,
                $deliveryDistance
            );
            $deliveryGstPercent = (float) $config['gst_percent'];
            $packagingFee = PlatformMarkupService::roundCustomerAmount($config['packaging_charge']);
            $handlingFee = PlatformMarkupService::roundCustomerAmount($config['handling_fee']);
        } else {
            $foodSettings = $this->deliveryFeeService->settings($cart->cart_type, $deliveryZone);
            $deliveryFee = $this->deliveryFeeService->calculateWithSettings($foodSettings, $subtotal, $deliveryDistance);
            $deliveryGstPercent = (float) $foodSettings['gst_percent'];
            $charges = $this->deliveryFeeService->serviceCharges($cart->cart_type, $deliveryZone);
            $packagingFee = PlatformMarkupService::roundCustomerAmount($charges['packaging_charge']);
            $handlingFee = PlatformMarkupService::roundCustomerAmount($charges['handling_fee']);
        }

        $discount = $discountPaise / 100;

        // Delivery distance rules (max distance, extra charge beyond the base
        // distance, cash on delivery radius) for the destination zone. A cart
        // beyond the maximum distance stays viewable but is flagged so the
        // customer sees why it cannot be ordered; checkout refuses it.
        $distanceRules = $pricingUnavailable
            ? null
            : $this->distanceRules->forService($deliveryZone, $cart->cart_type, $cart->delivery_mode);
        $deliverable = $distanceRules === null || $this->distanceRules->isDeliverable($distanceRules, $deliveryDistance);
        $codAvailable = $distanceRules === null || $this->distanceRules->codAllowed($distanceRules, $deliveryDistance);
        $extraDistanceFee = $distanceRules === null
            || ($pricingConfig !== null && ($pricingConfig['scheduled_delivery_type'] ?? null) === 'free')
            ? 0.0
            : $this->distanceRules->extraDistanceFee($distanceRules, $deliveryDistance);

        // While the destination zone is in a weather mode the active
        // DeliveryFeeRule weather surcharge is its own bill line, after the
        // base delivery fee and the extra distance charge.
        $weatherSurcharge = $pricingUnavailable
            ? 0.0
            : PlatformMarkupService::roundCustomerAmount(
                app(ZoneWeatherService::class)->surcharge($cart->cart_type === 'grocery' ? 'grocery' : 'food', $deliveryZone)
            );

        // Every customer-facing bill line is whole rupees (client rule). The
        // extra distance charge is a delivery charge, so delivery GST covers
        // it; the weather surcharge joins the GST base only when an admin
        // turned that on (Settings > Pricing options).
        $deliveryGst = app(PricingOptionsService::class)->deliveryGst($deliveryFee + $extraDistanceFee, $weatherSurcharge, $deliveryGstPercent);
        $deliveryGstAmount = $deliveryGst['amount'];

        // Vooket Gold: one separate "Gold discount" line (platform-funded),
        // priced on the item total before or after the coupon (admin
        // option). Gold free delivery waives every delivery charge (base
        // fee, extra distance charge and their GST) but never the weather
        // surcharge or the GST on it.
        $gold = app(GoldMembershipService::class)->quote(
            $cart->user,
            $deliveryZone?->id,
            $subtotal,
            $discount,
            $deliveryFee + $extraDistanceFee,
            $deliveryGst['on_delivery_charges'],
        );
        $goldDiscount = (float) ($gold['amount'] ?? 0);

        // Customer rank: one separate "<Rank> member discount" line after
        // Gold and before the coupon, on the same base as Gold (admin
        // option). It never double-waives a delivery Gold already waived.
        $rankBenefit = app(CustomerRankBenefitService::class)->quote(
            $cart->user,
            $subtotal,
            $discount,
            $gold,
            $deliveryFee + $extraDistanceFee,
            $deliveryGst['on_delivery_charges'],
        );
        $rankDiscount = (float) ($rankBenefit['amount'] ?? 0);

        $total = round($subtotal + $tax + $deliveryFee + $extraDistanceFee + $weatherSurcharge + $deliveryGstAmount + $packagingFee + $handlingFee - $goldDiscount - $rankDiscount - $discount, 2);

        // Freeze the quote the customer is looking at. Order creation resolves
        // the zone and configuration again; if either moved, the order is
        // rejected with a "refresh your cart" message instead of silently
        // charging a price the customer never saw.
        $quoteModule = $cart->cart_type === 'grocery' ? 'grocery' : 'food';
        $quoteMode = $cart->cart_type === 'grocery'
            ? ($cart->delivery_mode === GroceryDeliveryConfigService::MODE_SCHEDULED
                ? 'scheduled'
                : 'instant')
            : 'standard';

        $zoneConfig = $pricingUnavailable
            ? null
            : $this->zoneConfigs->find($deliveryZone, $quoteModule, $quoteMode);

        if ($pricingUnavailable) {
            $freeReason = null;
        } elseif ($pricingConfig !== null && ($pricingConfig['scheduled_delivery_type'] ?? null) === 'free') {
            $freeReason = 'scheduled_free';
        } else {
            $quoteSettings = $pricingConfig !== null
                ? [
                    'per_km' => (float) $pricingConfig['per_km'],
                    'free_above' => $pricingConfig['free_above'],
                    'free_km' => $pricingConfig['free_km'],
                    'gst_percent' => (float) $pricingConfig['gst_percent'],
                ]
                : $foodSettings;

            $freeReason = $this->deliveryFeeService
                ->explainWithSettings($quoteSettings, $subtotal, $deliveryDistance)['reason'];
        }

        // A service paused by an admin in the delivery zone (or the store's
        // zone) is surfaced on the cart so checkout can show the closed state;
        // order placement refuses it regardless.
        $closures = app(ZoneClosureService::class);
        $serviceClosure = $closures->activeClosure($deliveryZone, $cart->cart_type)
            ?? $closures->activeClosure($cart->vendor?->zone_id, $cart->cart_type);

        $pricingQuote = [
            'version' => 1,
            'service_closure' => $serviceClosure !== null ? $closures->payload($serviceClosure) : null,
            'priced_at' => now()->toIso8601String(),
            'module' => $quoteModule,
            'delivery_mode' => $quoteMode,
            'zone' => $deliveryZone === null ? null : [
                'id' => $deliveryZone->id,
                'name' => $deliveryZone->name,
            ],
            'config_source' => $pricingUnavailable
                ? 'address_required'
                : ($pricingConfig['config_source'] ?? $zoneConfig['source'] ?? ZoneDeliveryConfigService::SOURCE_GLOBAL),
            'requires_delivery_address' => $pricingUnavailable,
            'zone_config_id' => $pricingConfig['zone_config_id'] ?? $zoneConfig['id'] ?? null,
            'distance_km' => $deliveryDistance,
            'subtotal' => $subtotal,
            'delivery_fee' => $deliveryFee,
            'delivery_gst_percent' => $deliveryGstPercent,
            'delivery_gst_amount' => $deliveryGstAmount,
            'packaging_fee' => $packagingFee,
            'handling_fee' => $handlingFee,
            'extra_distance_fee' => $extraDistanceFee,
            'extra_distance_km' => $distanceRules === null ? 0.0 : $this->distanceRules->extraDistanceKm($distanceRules, $deliveryDistance),
            'distance_rules' => $distanceRules === null ? null : [
                'max_delivery_distance_km' => $distanceRules['max_delivery_distance_km'],
                'extra_distance_after_km' => $distanceRules['extra_distance_after_km'],
                'extra_distance_fee_per_km' => $distanceRules['extra_distance_fee_per_km'],
                'cod_max_distance_km' => $distanceRules['cod_max_distance_km'],
            ],
            'deliverable' => $deliverable,
            'undeliverable_message' => $deliverable
                ? null
                : DeliveryConfigurationException::beyondMaxDistance((float) $distanceRules['max_delivery_distance_km'])->getMessage(),
            'cod_available' => $codAvailable,
            'cod_unavailable_message' => $codAvailable
                ? null
                : DeliveryConfigurationException::codNotAllowed((float) $distanceRules['cod_max_distance_km'])->getMessage(),
            'weather_surcharge' => $weatherSurcharge,
            'weather_mode' => $weatherSurcharge > 0 && $deliveryZone !== null ? app(ZoneWeatherService::class)->modeOf($deliveryZone) : null,
            'weather_surcharge_gst_included' => $deliveryGst['weather_surcharge_included'],
            'weather_surcharge_gst_amount' => $deliveryGst['on_weather_surcharge'],
            'gold_discount' => $goldDiscount,
            'gold' => $gold,
            'rank_discount' => $rankDiscount,
            'rank_benefit' => $rankBenefit,
            'total' => max(0, $total),
            'free_delivery_applied' => ! $pricingUnavailable && $deliveryFee <= 0.0,
            'free_delivery_reason' => $freeReason,
            'resolved_settings' => $pricingUnavailable
                ? null
                : ($pricingConfig !== null
                    ? [
                        'per_km' => (float) $pricingConfig['per_km'],
                        'admin_per_km' => (float) $pricingConfig['admin_per_km'],
                        'admin_per_parcel' => $pricingConfig['admin_per_parcel'],
                        'free_above' => $pricingConfig['free_above'],
                        'free_km' => $pricingConfig['free_km'],
                        'gst_percent' => (float) $pricingConfig['gst_percent'],
                        'packaging_charge' => (float) $pricingConfig['packaging_charge'],
                        'handling_fee' => (float) $pricingConfig['handling_fee'],
                    ]
                    : $foodSettings),
        ];

        $cart->update([
            'subtotal' => $subtotal,
            'tax' => $tax,
            'discount' => round($discount, 2),
            'gold_discount' => $goldDiscount,
            'rank_discount' => $rankDiscount,
            'coupon_code' => $couponCode,
            'delivery_fee' => $deliveryFee,
            'delivery_gst_percent' => $deliveryGstPercent,
            'delivery_gst_amount' => $deliveryGstAmount,
            'packaging_fee' => $packagingFee,
            'handling_fee' => $handlingFee,
            'extra_distance_fee' => $extraDistanceFee,
            'weather_surcharge' => $weatherSurcharge,
            'pricing_quote' => $pricingQuote,
            'total' => max(0, $total),
            'items_count' => $cart->items->sum('quantity'),
        ]);
    }
}
