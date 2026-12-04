<?php

/**
 * R4-11: configuration for the Exotel number-masking (masked IVR) driver.
 *
 * `proxy_ttl_seconds` is how long a provisioned proxy number stays valid; the
 * value is echoed back to the client so the UI can hide the call button after
 * it expires. `status_callback_url` is handed to Exotel as the StatusCallback
 * when a Connect call is initiated so Exotel POSTs call-state updates to our
 * webhook.
 */
return [
    'proxy_ttl_seconds' => (int) env('EXOTEL_PROXY_TTL_SECONDS', 600),

    // Shared secret / signature used to validate inbound Exotel status callbacks.
    'webhook_signing_key' => env('EXOTEL_WEBHOOK_SIGNING_KEY'),

    // Public HTTPS URL Exotel should POST call-state updates to.
    'status_callback_url' => env('EXOTEL_STATUS_CALLBACK_URL', env('APP_URL').'/api/v1/webhooks/exotel/calls'),

    // Rate-limit knobs for `POST /orders/{order}/call` (per-order, per window).
    'rate_limit' => [
        'max_attempts' => (int) env('EXOTEL_RATE_LIMIT_MAX', 5),
        'decay_seconds' => (int) env('EXOTEL_RATE_LIMIT_DECAY', 600),
    ],
];
