<?php

/*
|--------------------------------------------------------------------------
| Third-party integrations
|--------------------------------------------------------------------------
|
| Provider selectors and credential fallbacks. Values are loaded from the
| environment here, and are overridden at runtime by rows in the
| integration_settings table (admin integration hub) — see
| App\Services\Integration\IntegrationConfigResolver.
|
| THIRD_PARTY_MODE control:
|   mock  — no external HTTP calls; every provider is its mock implementation
|   test  — real providers, use test credentials
|   live  — real providers, use live credentials
|
*/

return [
    'mode' => env('THIRD_PARTY_MODE', 'mock'),

    /*
    | Go-live guard (App\Services\Integration\GoLiveChecker). In production a
    | mock payment gateway, THIRD_PARTY_MODE=mock, APP_DEBUG=true, or missing
    | SMS/OTP, push, email (SMTP) or maps keys fails the
    | /up health check, `php artisan go-live:check` and the admin Integrations
    | go-live panel. Set GO_LIVE_ALLOW_CASH_ONLY=true only for a deliberate
    | cash/wallet-only launch: online payment then stays switched off (apps
    | show "online payment not configured") but the health check passes.
    */
    'go_live' => [
        'allow_cash_only' => filter_var(env('GO_LIVE_ALLOW_CASH_ONLY', false), FILTER_VALIDATE_BOOL),
    ],

    'provider' => [
        'maps' => env('MAPS_PROVIDER', 'google'),
        'search' => env('SEARCH_PROVIDER', 'mysql'),
        'payments' => env('PAYMENT_PROVIDER', 'razorpay'),
        // Automated payouts are excluded (§10.3); the no-op mock is the default.
        'settlements' => env('SETTLEMENT_PROVIDER', 'mock'),
        'otp' => env('OTP_PROVIDER', 'msg91'),
        'push' => env('PUSH_PROVIDER', 'firebase'),
        'email' => env('EMAIL_PROVIDER', 'brevo'),
        'ai' => env('AI_PROVIDER', 'gemini'),
        'media' => env('MEDIA_PROVIDER', 'cloudinary'),
        'identity' => env('IDENTITY_PROVIDER', 'mock'),
        'face' => env('FACE_VERIFICATION_PROVIDER', 'mock'),
        'captcha' => env('CAPTCHA_PROVIDER', 'turnstile'),
        'analytics' => env('ANALYTICS_PROVIDER', 'posthog'),
        'realtime' => env('REALTIME_PROVIDER', 'reverb'),
        'webhook' => env('WEBHOOK_PROVIDER', 'outbound'),
        'google_oauth' => env('GOOGLE_OAUTH_PROVIDER', 'google'),
        'smtp' => env('SMTP_PROVIDER', 'smtp'),
    ],

    // Wallet top-up limits (server-enforced, in major currency units)
    'wallet' => [
        'topup' => [
            'min_amount' => (float) env('WALLET_TOPUP_MIN_AMOUNT', 10),
            'max_amount' => (float) env('WALLET_TOPUP_MAX_AMOUNT', 50000),
        ],
        // Cash (COD / cash ride) handling. AppSetting rows override these.
        'cash' => [
            'float_required' => (bool) env('CASH_FLOAT_REQUIRED', false),
            'negative_balance_limit' => (float) env('CASH_NEGATIVE_BALANCE_LIMIT', 5000),
        ],
    ],

    'credentials' => [
        'maps' => [
            'server_key' => env('GOOGLE_MAPS_API_KEY'),
            'browser_key' => env('GOOGLE_MAPS_BROWSER_KEY'),
        ],
        'payments' => [
            'key_id' => env('RAZORPAY_KEY_ID'),
            'key_secret' => env('RAZORPAY_KEY_SECRET'),
            'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        ],
        'settlements' => [
            'routing_account' => env('RAZORPAY_ROUTING_ACCOUNT'),
            'account_number' => env('RAZORPAY_ROUTING_ACCOUNT_NUMBER'),
        ],
        'otp' => [
            'auth_key' => env('MSG91_AUTH_KEY'),
            'sender_id' => env('MSG91_SENDER_ID'),
            'otp_template_id' => env('MSG91_TEMPLATE_ID'),
            'delivery_otp_flow_id' => env('MSG91_DELIVERY_OTP_FLOW_ID'),
        ],
        'push' => [
            'project_id' => env('FIREBASE_PROJECT_ID'),
            'client_email' => env('FIREBASE_CLIENT_EMAIL'),
            'private_key' => env('FIREBASE_PRIVATE_KEY'),
            'messaging_sender_id' => env('FIREBASE_MESSAGING_SENDER_ID'),
            'app_id' => env('FIREBASE_APP_ID'),
            'api_key' => env('FIREBASE_API_KEY'),
        ],
        'email' => [
            'api_key' => env('BREVO_API_KEY'),
            'sender_name' => env('BREVO_SENDER_NAME'),
            'sender_email' => env('BREVO_SENDER_EMAIL'),
            'reply_to' => env('BREVO_REPLY_TO'),
        ],
        'ai' => [
            // AI_API_KEY wins; otherwise the key matching AI_PROVIDER.
            'api_key' => env('AI_API_KEY', env('AI_PROVIDER') === 'anthropic' ? env('ANTHROPIC_API_KEY') : env('GEMINI_API_KEY')),
        ],
        'media' => [
            'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
            'api_key' => env('CLOUDINARY_API_KEY'),
            'api_secret' => env('CLOUDINARY_API_SECRET'),
        ],
        'captcha' => [
            'site_key' => env('TURNSTILE_SITE_KEY'),
            'secret_key' => env('TURNSTILE_SECRET_KEY'),
        ],
        'analytics' => [
            'key' => env('POSTHOG_KEY'),
            'host' => env('POSTHOG_HOST'),
        ],
        'google_oauth' => [
            'client_id' => env('GOOGLE_OAUTH_CLIENT_ID'),
            'client_secret' => env('GOOGLE_OAUTH_CLIENT_SECRET'),
        ],
        // Google's published signing keys (JWKS). The default is the value
        // Google advertises in its own OpenID discovery document; it is
        // configurable only so the key endpoint can be pointed at an
        // operator-controlled mirror when Google is unreachable.
        'google_jwks' => [
            'url' => env('GOOGLE_JWKS_URL', 'https://www.googleapis.com/oauth2/v3/certs'),
            // Set true when an outbound filtering proxy blocks the JWKS host.
            // TLS verification is never relaxed; this only stops the request
            // being routed through HTTP_PROXY/HTTPS_PROXY.
            'bypass_proxy' => filter_var(env('GOOGLE_JWKS_BYPASS_PROXY', false), FILTER_VALIDATE_BOOL),
        ],
        'smtp' => [
            'host' => env('SMTP_HOST'),
            'port' => env('SMTP_PORT'),
            'encryption' => env('SMTP_ENCRYPTION'),
            'username' => env('SMTP_USERNAME'),
            'password' => env('SMTP_PASSWORD'),
            'from_email' => env('SMTP_FROM_EMAIL'),
            'from_name' => env('SMTP_FROM_NAME'),
        ],
    ],
];
