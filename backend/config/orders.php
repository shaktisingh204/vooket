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

];
