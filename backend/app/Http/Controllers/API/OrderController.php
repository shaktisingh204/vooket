<?php

namespace App\Http\Controllers\API;

use App\Exceptions\DeliveryConfigurationException;
use App\Exceptions\DeliveryGateException;
use App\Exceptions\DeliverySlotException;
use App\Exceptions\OnlinePaymentUnavailableException;
use App\Exceptions\OrderRuleException;
use App\Exceptions\PaymentMethodNotAllowedException;
use App\Exceptions\ZoneServiceClosedException;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\Ride;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Services\CustomerPaymentPermissionService;
use App\Services\CustomerRankBenefitService;
use App\Services\DeliveryOtpService;
use App\Services\Integration\GoLiveChecker;
use App\Services\OrderService;
use App\Services\OrderTipService;
use App\Services\PreparationInstructionService;
use App\Services\RefundService;
use App\Services\Ride\CustomerRidePresenter;
use App\Services\Tracking\OrderTrackingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OrderController extends BaseController
{
    /**
     * Vendor columns a customer may see on their own orders.
     */
    private const CUSTOMER_VENDOR_COLUMNS = 'id,business_name,vendor_type,logo,cover_image';

    public function __construct(
        private OrderService $orderService,
        private RefundService $refundService,
        private OrderTrackingService $trackingService,
        private DeliveryOtpService $deliveryOtpService,
    ) {}

    /**
     * Module-scoped order history for the signed-in customer.
     *
     * `module` is the switch the customer apps send: `food` / `grocery` page the
     * orders table filtered on `order_type` inside the SQL query, `rides` pages
     * the separate ride-bookings table, so a module can never receive another
     * module's records. The legacy `order_type` filter is still honoured (and
     * now validated) for older clients, and with neither parameter the response
     * keeps the original "every order" behaviour. Sorting, pagination and the
     * per-user scope are unchanged.
     */
    public function index(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'module' => 'sometimes|nullable|in:food,grocery,rides',
            'order_type' => 'sometimes|nullable|in:food,grocery',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $module = $request->query('module');

        if ($module === 'rides') {
            return $this->success($this->rideHistory($request));
        }

        $query = Order::where('user_id', $request->user()->id);

        if ($request->has('status')) {
            $query->where('status', $request->get('status'));
        }

        // The module filter belongs in the query, never in the client: only
        // rows of the requested module are ever retrieved.
        $orderType = $module ?? $request->query('order_type');
        if ($orderType !== null && $orderType !== '') {
            $query->where('order_type', $orderType);
        }

        // The delivered-at timestamp powers the history card's "Arrived in X
        // minutes" copy. Only the DELIVERED row is eager-loaded so the extra
        // query stays bounded to one small row per order at most.
        $orders = $query
            ->with([
                'items',
                // Customers only ever see the vendor's public identity.
                'restaurant.vendor:'.self::CUSTOMER_VENDOR_COLUMNS,
                'store.vendor:'.self::CUSTOMER_VENDOR_COLUMNS,
                'statusHistory' => fn ($q) => $q->where('status', 'DELIVERED'),
            ])
            ->latest()
            ->paginate($request->get('per_page', 15));

        // Internal pricing (the Admin-funded delivery cost) never reaches a customer.
        $orders->getCollection()->each(fn (Order $order) => $order->hideInternalPricingSnapshot());

        return $this->success($orders);
    }

    /**
     * Ride bookings for `?module=rides`: the `rides` table itself rather than
     * restaurant orders, still scoped to the caller and paginated the same way,
     * eager-loading the driver and vehicle the ride history card renders.
     */
    private function rideHistory(Request $request)
    {
        $presenter = app(CustomerRidePresenter::class);

        return Ride::where('user_id', $request->user()->id)
            ->with(['driver.user', 'driver.vehicleType', 'vehicleType'])
            ->latest()
            ->paginate($request->get('per_page', 15))
            ->through(fn (Ride $ride) => $presenter->present($ride));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_type' => 'required|in:food,grocery',
            'idempotency_key' => 'sometimes|string|max:100',
            'address_id' => 'sometimes|exists:addresses,id',
            'payment_method' => 'sometimes|in:cash_on_delivery,wallet,online',
            // Same cap as the tracking-screen tip: the whole tip becomes partner
            // earnings, so an unbounded one would turn wallet credit into payout.
            'tip_amount' => 'sometimes|numeric|min:0|max:'.app(OrderTipService::class)->maxTip(),
            'customer_note' => 'sometimes|string|max:500',
            'substitution_preference' => 'sometimes|nullable|in:'.implode(',', OrderService::SUBSTITUTION_PREFERENCES),
            'scheduled_at' => 'sometimes|date|after:now',
            // Food only: one of the restaurant's `schedule_slots` values. The
            // order is held as SCHEDULED until shortly before that slot.
            'scheduled_for' => 'prohibited_unless:order_type,food|nullable|date',
            'delivery_slot_id' => 'prohibited_unless:order_type,grocery|nullable|integer|exists:delivery_slots,id',
            // Food-only pre-order preparation instructions. Optional, and the
            // only two keys a customer may ever store.
            PreparationInstructionService::NOTE_KEY => 'prohibited_unless:order_type,food|nullable|string|max:'.PreparationInstructionService::MAX_NOTE_LENGTH,
            PreparationInstructionService::CUTLERY_KEY => 'prohibited_unless:order_type,food|nullable|boolean',
            // Order meta is assembled server-side only, so a customer can never
            // inject an arbitrary instruction (or any other) structure.
            'meta' => 'prohibited',
            'preparation_instructions' => 'prohibited',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        // Never create an order the customer cannot pay: without a real
        // payment gateway an online order would sit unpaid until it expires.
        if ($request->input('payment_method') === 'online' && ! app(GoLiveChecker::class)->onlinePaymentsAvailable()) {
            $unavailable = new OnlinePaymentUnavailableException;

            return $this->error($unavailable->getMessage(), OnlinePaymentUnavailableException::errors(), 422);
        }

        // Per-customer payment permissions set by an admin or an automatic
        // rule. An order without a method is cash on delivery.
        try {
            app(CustomerPaymentPermissionService::class)
                ->assertAllowed($request->user(), $request->input('payment_method', 'cash_on_delivery'));
        } catch (PaymentMethodNotAllowedException $e) {
            return $this->error($e->getMessage(), $e->errors(), 422);
        }

        if ($request->input('order_type') === 'grocery'
            && $request->filled('scheduled_at')
            && ! $request->filled('delivery_slot_id')) {
            return $this->error('Select a delivery slot to schedule this order.', null, 422);
        }

        $data = $request->all();

        try {
            if ($request->input('order_type') === 'food') {
                $data['meta'] = [
                    PreparationInstructionService::META_KEY => app(PreparationInstructionService::class)
                        ->buildCartSnapshot([
                            PreparationInstructionService::NOTE_KEY => $request->input(PreparationInstructionService::NOTE_KEY),
                            PreparationInstructionService::CUTLERY_KEY => $request->input(PreparationInstructionService::CUTLERY_KEY),
                        ]),
                ];
            }

            $order = $this->orderService->createOrder($request->user(), $data);

            return $this->success(
                $order->hideInternalPricingSnapshot(),
                $order->isHeldForSchedule() ? 'Order scheduled successfully' : 'Order placed successfully',
                201
            );
        } catch (OrderRuleException $e) {
            $errors = ['reason' => [$e->reason]];

            if (isset($e->context['schedule_slots'])) {
                $errors['schedule_slots'] = $e->context['schedule_slots'];
            }

            return $this->error($e->getMessage(), $errors, 422);
        } catch (DeliverySlotException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (DeliveryConfigurationException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (ZoneServiceClosedException $e) {
            return $e->render();
        } catch (ValidationException $e) {
            return $this->error('Validation failed', $e->errors(), 422);
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    public function show(Request $request, $id)
    {
        $order = Order::where('user_id', $request->user()->id)
            ->with([
                'items',
                'statusHistory',
                'deliveryPartner.user',
                'restaurant.vendor:'.self::CUSTOMER_VENDOR_COLUMNS,
                'store.vendor:'.self::CUSTOMER_VENDOR_COLUMNS,
            ])
            ->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        $snapshot = $order->hideInternalPricingSnapshot()->toArray();

        // The assigned partner is reduced to the same contact-safe profile the
        // tracking screen uses: never KYC, bank or document data.
        $snapshot['delivery_partner'] = $order->deliveryPartner
            ? $this->trackingService->partnerSafe($order->deliveryPartner, (string) $order->status)
            : null;

        $tickets = SupportTicket::where('user_id', $request->user()->id)
            ->where('reference_type', 'order')
            ->where('reference_id', $id)
            ->get();

        $resolvedRefunded = $tickets->contains(function ($ticket) {
            if (strtolower((string) $ticket->status) !== 'resolved') {
                return false;
            }

            $refundId = $ticket->meta['refund_id'] ?? null;
            if (! $refundId) {
                return false;
            }

            $refund = Refund::find($refundId);

            return $refund !== null && strtolower((string) $refund->status) === 'completed';
        });

        $snapshot['help_available'] = ! $resolvedRefunded;
        $snapshot['tip_allowed'] = app(OrderTipService::class)->canTip($order);
        $snapshot['tip_max_amount'] = app(OrderTipService::class)->maxTip();

        return $this->success($snapshot);
    }

    /**
     * Add, change or remove (amount 0) the delivery-partner tip on a live
     * order from the tracking screen. See OrderTipService for the rules.
     */
    public function tip(Request $request, OrderTipService $tipService, $id)
    {
        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:0|max:'.$tipService->maxTip(),
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $order = Order::where('user_id', $request->user()->id)->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        try {
            $order = $tipService->setTip($order, (float) $request->input('amount'));
        } catch (OrderRuleException $e) {
            return $this->error($e->getMessage(), ['reason' => [$e->reason]], 422);
        }

        $snapshot = $order->hideInternalPricingSnapshot()->toArray();
        $snapshot['tip_allowed'] = $tipService->canTip($order);
        $snapshot['tip_max_amount'] = $tipService->maxTip();

        $message = (float) $order->tip_amount > 0 ? 'Thanks! Your tip goes fully to your delivery partner.' : 'Tip removed';

        return $this->success($snapshot, $message);
    }

    /**
     * Food preparation instructions for an order the customer owns.
     *
     * Returns the server-approved option list so the customer UI never has to
     * hardcode instruction keys, plus the stored snapshot and whether the
     * current order status still allows changes.
     */
    public function preparationInstructions(Request $request, $id)
    {
        $order = Order::where('user_id', $request->user()->id)
            ->with('items')
            ->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        $service = app(PreparationInstructionService::class);

        if (! $service->supports($order)) {
            return $this->error('Food preparation instructions are only available for food orders', null, 422);
        }

        return $this->success($service->payload($order));
    }

    public function updatePreparationInstructions(Request $request, $id)
    {
        $order = Order::where('user_id', $request->user()->id)
            ->with('items')
            ->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        $service = app(PreparationInstructionService::class);

        if (! $service->supports($order)) {
            return $this->error('Food preparation instructions are only available for food orders', null, 422);
        }

        if (! $service->canEdit($order)) {
            return $this->error(
                'Preparation instructions can no longer be changed because the restaurant has started preparing your order.',
                null,
                422
            );
        }

        $validator = Validator::make($request->all(), [
            'selected' => ['sometimes', 'array'],
            'selected.*' => ['string', 'distinct'],
            'note' => ['nullable', 'string', 'max:'.PreparationInstructionService::MAX_NOTE_LENGTH],
            'items' => ['sometimes', 'array', 'max:50'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.selected' => ['sometimes', 'array'],
            'items.*.selected.*' => ['string', 'distinct'],
            'items.*.note' => ['nullable', 'string', 'max:'.PreparationInstructionService::MAX_NOTE_LENGTH],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $selected = $request->input('selected', []);
        $note = $request->input('note');
        $items = $request->has('items') ? $request->input('items') : null;

        try {
            $service->validate(is_array($selected) ? $selected : [], is_string($note) ? $note : null);
            $this->validateItems($service, is_array($items) ? $items : []);
        } catch (ValidationException $e) {
            return $this->error('Validation failed', $e->errors(), 422);
        }

        $service->write(
            $order,
            is_array($selected) ? $selected : [],
            is_string($note) ? $note : null,
            is_array($items) ? $items : null
        );

        return $this->success(
            $service->payload($order->refresh()->load('items')),
            'Food preparation instructions saved'
        );
    }

    /**
     * Apply the same whitelist and length rules to per-item instructions.
     *
     * @param  array<int, mixed>  $items
     */
    private function validateItems(PreparationInstructionService $service, array $items): void
    {
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $service->validate(
                is_array($item['selected'] ?? null) ? $item['selected'] : [],
                isset($item['note']) && is_string($item['note']) ? $item['note'] : null
            );
        }
    }

    public function deliveryOtp(Request $request, $id)
    {
        $order = Order::where('user_id', $request->user()->id)->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        try {
            $otp = $this->deliveryOtpService->getActiveOtp($order);

            return $this->success($otp, 'Delivery OTP');
        } catch (DeliveryGateException $e) {
            return $this->error($this->safeMessage($e), null, 422);
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    public function cancel(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'sometimes|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $order = Order::where('user_id', $request->user()->id)->find($id);

            if (! $order) {
                return $this->error('Order not found', null, 404);
            }

            $order = $this->orderService->cancelOrder($order, $request->user(), $request->reason ?? null);

            return $this->success($order->hideInternalPricingSnapshot(), 'Order cancelled');
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    public function reorder(Request $request, $id)
    {
        try {
            $originalOrder = Order::where('user_id', $request->user()->id)
                ->with('items')
                ->find($id);

            if (! $originalOrder) {
                return $this->error('Order not found', null, 404);
            }

            // C6: rebuild the cart from the order's still-available items
            // (replacing the cart of that vertical); the customer reviews it
            // and checks out normally.
            $result = $this->orderService->rebuildCartFromOrder($request->user(), $originalOrder);
            $cart = $result['cart'];

            // Nothing could be added back; the current cart was left as it is.
            if ($cart === null) {
                return $this->error('None of the items from this order are available right now. Your cart was not changed.', [
                    'reason' => ['nothing_available'],
                    'unavailable_items' => $result['unavailable_items'],
                ], 422);
            }

            if ($cart->items()->exists()) {
                app(CartController::class)->recalculateCart($cart);
            }

            $message = $result['unavailable_items'] === []
                ? 'Items added to your cart'
                : 'Some items are no longer available and were not added';

            return $this->success([
                'cart' => $cart->fresh(['items.product', 'items.productVariant']),
                'unavailable_items' => $result['unavailable_items'],
            ], $message);
        } catch (OrderRuleException $e) {
            return $this->error($e->getMessage(), ['reason' => [$e->reason]], 422);
        } catch (ValidationException $e) {
            return $this->error('Validation failed', $e->errors(), 422);
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }

    public function rate(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'rating' => 'required_without:partner_rating|numeric|min:1|max:5',
            'comment' => 'sometimes|nullable|string|max:1000',
            'partner_rating' => 'sometimes|numeric|min:1|max:5',
            'partner_comment' => 'sometimes|nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $order = Order::where('user_id', $request->user()->id)->find($id);

            if (! $order) {
                return $this->error('Order not found', null, 404);
            }

            if ($order->status !== 'DELIVERED') {
                return $this->error('Can only rate delivered orders', null, 400);
            }

            $ratesOutlet = $request->filled('rating');
            $ratesPartner = $request->filled('partner_rating');

            if ($ratesPartner && ! $order->delivery_partner_id) {
                return $this->error('This order has no delivery partner to rate', null, 422);
            }

            $existingOutletReview = $ratesOutlet && Review::where('user_id', $request->user()->id)
                ->where('order_id', $order->id)
                ->where('reviewable_type', '!=', DeliveryPartner::class)
                ->exists();

            $existingPartnerReview = $ratesPartner && Review::where('user_id', $request->user()->id)
                ->where('order_id', $order->id)
                ->where('reviewable_type', DeliveryPartner::class)
                ->exists();

            if ($existingOutletReview || $existingPartnerReview) {
                return $this->error('Already rated this order', null, 400);
            }

            [$review, $partnerReview] = DB::transaction(function () use ($request, $order, $ratesOutlet, $ratesPartner) {
                $review = null;
                $partnerReview = null;

                if ($ratesOutlet) {
                    $review = Review::create([
                        'user_id' => $request->user()->id,
                        'reviewable_type' => $order->restaurant_id ? Restaurant::class : Store::class,
                        'reviewable_id' => $order->restaurant_id ?? $order->store_id,
                        'order_id' => $order->id,
                        'rating' => $request->rating,
                        'comment' => $request->comment,
                        'status' => 'approved',
                    ]);
                }

                if ($ratesPartner) {
                    $partnerReview = Review::create([
                        'user_id' => $request->user()->id,
                        'reviewable_type' => DeliveryPartner::class,
                        'reviewable_id' => $order->delivery_partner_id,
                        'order_id' => $order->id,
                        'rating' => $request->partner_rating,
                        'comment' => $request->partner_comment,
                        'status' => 'approved',
                    ]);

                    $aggregate = Review::where('reviewable_type', DeliveryPartner::class)
                        ->where('reviewable_id', $order->delivery_partner_id)
                        ->whereIn('status', ['approved', 'published'])
                        ->selectRaw('AVG(rating) as average, COUNT(*) as total')
                        ->first();

                    DeliveryPartner::whereKey($order->delivery_partner_id)->update([
                        'rating' => round((float) $aggregate->average, 2),
                        'rating_count' => (int) $aggregate->total,
                    ]);
                }

                return [$review, $partnerReview];
            });

            return $this->success($review ?? $partnerReview, 'Rating submitted', 201, [
                'partner_review' => $partnerReview,
            ]);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function invoice(Request $request, $id)
    {
        $order = Order::where('user_id', $request->user()->id)
            ->with(['items', 'address'])
            ->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        return $this->success([
            'order_number' => $order->order_number,
            'date' => $order->created_at,
            'items' => $order->items,
            'subtotal' => $order->subtotal,
            'tax_amount' => $order->tax_amount,
            'delivery_fee' => $order->delivery_fee,
            'delivery_gst_percent' => $order->delivery_gst_percent,
            'delivery_gst_amount' => $order->delivery_gst_amount,
            'delivery_gst_covers_weather_surcharge' => $order->deliveryGstCoversWeatherSurcharge(),
            'packaging_fee' => $order->packaging_fee,
            'handling_fee' => $order->handling_fee,
            'extra_distance_fee' => $order->extra_distance_fee,
            'weather_surcharge' => $order->weather_surcharge,
            'discount_amount' => $order->discount_amount,
            'coupon_discount' => $order->coupon_discount,
            'gold_discount' => $order->gold_discount,
            'rank_discount' => $order->rank_discount,
            'rank_discount_label' => CustomerRankBenefitService::label($order->meta['rank_benefit']['rank_name'] ?? null),
            'tip_amount' => $order->tip_amount,
            'total_amount' => $order->total_amount,
            'payment_method' => $order->payment_method,
            'payment_status' => $order->payment_status,
            'delivery_address' => $order->delivery_address_snapshot,
        ]);
    }

    public function refundRequest(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $order = Order::where('user_id', $request->user()->id)->find($id);

            if (! $order) {
                return $this->error('Order not found', null, 404);
            }

            if (! in_array($order->status, ['DELIVERED', 'CANCELLED'], true)) {
                return $this->error('Order is not eligible for refund', null, 400);
            }

            $openRefund = Refund::where('refundable_type', Order::class)
                ->where('refundable_id', $order->id)
                ->whereIn('status', ['REQUESTED', 'APPROVED', 'PROCESSING'])
                ->first();

            if ($openRefund) {
                return $this->error('Refund already requested', null, 400);
            }

            $payment = Payment::where('payable_type', Order::class)
                ->where('payable_id', $order->id)
                ->whereIn('status', ['SUCCESS', 'PARTIALLY_REFUNDED'])
                ->latest()
                ->first();

            if (! $payment) {
                return $this->error('No refundable payment found for this order', null, 400);
            }

            $amount = $this->refundService->refundableAmount($payment);

            if ($amount->isZero()) {
                return $this->error('Nothing left to refund', null, 400);
            }

            $refund = $this->refundService->request(
                $request->user(),
                $payment,
                $amount,
                $request->input('reason'),
                null,
                null
            );

            return $this->success($refund, 'Refund request submitted', 201);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function tracking(Request $request, $id)
    {
        $order = Order::where('user_id', $request->user()->id)
            ->with(['deliveryPartner.user'])
            ->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        if (! $this->trackingService->canTrack($request->user(), $order)) {
            return $this->error('Forbidden', null, 403);
        }

        return $this->success($this->trackingService->payload($order));
    }
}
