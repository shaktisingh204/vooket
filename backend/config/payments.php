<?php

/*
 * Customer payment options.
 */
return [
    /*
     * `payments:expire-stale` marks an INITIATED checkout FAILED once it is
     * this many minutes old and the gateway confirms nothing was paid on it
     * (or it never reached the gateway). There is no gateway-side session
     * expiry setting; the only existing window is the 30-minute reuse window
     * of an open checkout (PaymentService::OPEN_CHECKOUT_REUSE_MINUTES), and
     * this value is never allowed below it. A FAILED checkout can still be
     * captured late, so expiring one never loses a payment.
     */
    'stale_checkout_minutes' => (int) env('PAYMENT_STALE_CHECKOUT_MINUTES', 60),

    'saved_cards' => [
        /*
         * Card-on-file tokenisation through the payment gateway (Razorpay
         * tokens). Off by default; turn on once the live Razorpay account has
         * tokenisation enabled. It only takes effect when the active payment
         * gateway supports saved cards (the mock gateway does not).
         */
        'enabled' => filter_var(env('PAYMENTS_SAVED_CARDS_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],
];
