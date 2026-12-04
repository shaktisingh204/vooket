<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Vendor onboarding fee
    |--------------------------------------------------------------------------
    |
    | One-time listing fee a new vendor commits to before they can accept
    | orders. Vendors pick one of two payment modes on the onboarding screen:
    |
    |  - 'prepay': the full fee_amount is collected once through the payment
    |    gateway. The vendor goes live immediately on success.
    |  - 'emi'   : the vendor picks a term from `emi_months`. The per-
    |    installment amount is deducted automatically from each payout as it
    |    settles, until the total is covered. Vendor goes live immediately on
    |    schedule acceptance.
    |
    */

    'fee_amount' => env('VENDOR_ONBOARDING_FEE', 2500),

    'emi_months' => [3, 6, 12],
];
