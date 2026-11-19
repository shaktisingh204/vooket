<?php

/*
 * Customer payment options.
 */
return [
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
