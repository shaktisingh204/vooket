<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Unpaid prepaid orders
    |--------------------------------------------------------------------------
    |
    | An online (or wallet) order holds its stock reservation and delivery
    | slot from the moment it is placed, but stays hidden from the vendor
    | until its payment succeeds. `orders:expire-unpaid` cancels such an
    | order once it has gone this many minutes without a successful payment
    | and without a fresh payment attempt, releasing everything it holds.
    |
    */

    'unpaid_timeout_minutes' => (int) env('ORDER_UNPAID_TIMEOUT_MINUTES', 20),

    /*
    |--------------------------------------------------------------------------
    | Store acceptance timeout
    |--------------------------------------------------------------------------
    |
    | A food/grocery order the store has not accepted this many minutes after
    | it reached the store is cancelled by `orders:expire-unaccepted`, and the
    | store is charged the "store closed" penalty when its outlet was open and
    | inside its operating hours. 0 switches the timeout off.
    |
    */

    'vendor_acceptance_timeout_minutes' => (int) env('ORDER_VENDOR_ACCEPTANCE_TIMEOUT_MINUTES', 10),

    /*
    |--------------------------------------------------------------------------
    | Scheduled food orders
    |--------------------------------------------------------------------------
    |
    | A food order may be booked for a later 30-minute delivery slot inside
    | the restaurant's opening hours, at least `min_lead_minutes` ahead, over
    | the next `booking_days` local days. It is held as SCHEDULED (invisible
    | to the vendor) until slot start minus the restaurant's average
    | preparation time minus `release_buffer_minutes`, then released into the
    | normal vendor flow by `food:release-scheduled-orders`.
    |
    */

    'scheduled_food' => [
        'slot_minutes' => (int) env('FOOD_SCHEDULE_SLOT_MINUTES', 30),
        'min_lead_minutes' => (int) env('FOOD_SCHEDULE_MIN_LEAD_MINUTES', 45),
        'booking_days' => (int) env('FOOD_SCHEDULE_BOOKING_DAYS', 2),
        'release_buffer_minutes' => (int) env('FOOD_SCHEDULE_RELEASE_BUFFER_MINUTES', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Restaurant listing insights
    |--------------------------------------------------------------------------
    |
    | Thresholds for the feature chips and dish badges derived from order
    | history (only shown when the data supports them).
    |
    */

    'insights' => [
        'lookback_days' => (int) env('FOOD_INSIGHTS_LOOKBACK_DAYS', 90),
        'cache_minutes' => (int) env('FOOD_INSIGHTS_CACHE_MINUTES', 10),
        'min_prep_samples' => 5,
        'min_repeat_customers_base' => 5,
        'frequently_reordered_rate' => 0.3,
        'dish_min_customers' => 3,
        'dish_highly_reordered_ratio' => 0.25,
        'bestseller_top_n' => 3,
        'bestseller_min_units' => 10,
        'max_photos' => 8,
    ],

    /*
    |--------------------------------------------------------------------------
    | Vendor order bills
    |--------------------------------------------------------------------------
    |
    | Printable bills for the vendor panel and vendor app (A4 and 58mm / 80mm
    | thermal receipts). Times on the bill are shown in `display_timezone`.
    | The vendor app opens a bill in the system browser through a signed link
    | that stays valid for `signed_link_minutes`.
    |
    */

    'bills' => [
        'display_timezone' => env('ORDER_BILL_TIMEZONE', 'Asia/Kolkata'),
        'signed_link_minutes' => (int) env('ORDER_BILL_LINK_MINUTES', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | New-order ring
    |--------------------------------------------------------------------------
    |
    | How long the vendor panel and vendor app keep ringing for a new order
    | that has not been accepted, rejected or acknowledged. The admin setting
    | `vendor_new_order_ring_minutes` overrides this default.
    |
    */

    'new_order_ring_minutes' => (int) env('VENDOR_NEW_ORDER_RING_MINUTES', 5),

    /*
    |--------------------------------------------------------------------------
    | Delivery partner tips
    |--------------------------------------------------------------------------
    |
    | Largest tip a customer may add from the order tracking screen. The tip
    | goes in full to the delivery partner's earning for the order.
    |
    */

    'tips' => [
        'max_amount' => (float) env('ORDER_TIP_MAX_AMOUNT', 500),

        /*
         * An open online "Pay now" checkout (INITIATED / PENDING) freezes the
         * tip, because it was priced at the current total. One untouched for
         * longer than this many minutes is treated as abandoned and no longer
         * blocks raising the tip; a late capture of it is still reconciled
         * (see OrderTipService::setTip and PaymentService::capturePayment).
         */
        'payment_lock_minutes' => (int) env('ORDER_TIP_PAYMENT_LOCK_MINUTES', 30),
    ],

];
