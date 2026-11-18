<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Transactional notifications (proposal §7.2)
    |--------------------------------------------------------------------------
    |
    | The NotificationDispatcher writes the in-app inbox, sends push and
    | (optionally) SMS for every lifecycle event. All outbound providers are
    | credential-gated: without credentials the inbox is still written and
    | push/SMS are skipped with a log line.
    |
    */

    'enabled' => (bool) env('NOTIFICATIONS_ENABLED', true),

    // Queue the dispatcher job is pushed to (null = default queue).
    'queue' => env('NOTIFICATIONS_QUEUE'),

    'fcm' => [
        // FCM HTTP v1. Either a full service-account JSON (inline JSON or a
        // path to the file) or the discrete project_id/client_email/private_key
        // credentials of the "push" integration (IntegrationSetting / env).
        'service_account' => env('FIREBASE_CREDENTIALS'),
        'token_uri' => 'https://oauth2.googleapis.com/token',
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'endpoint' => 'https://fcm.googleapis.com/v1/projects/%s/messages:send',
        'timeout' => (int) env('FCM_TIMEOUT', 10),
    ],

    'expo' => [
        'endpoint' => env('EXPO_PUSH_ENDPOINT', 'https://exp.host/--/api/v2/push/send'),
        // Optional: only required when "Enhanced push security" is enabled
        // for the Expo project.
        'access_token' => env('EXPO_ACCESS_TOKEN'),
        'timeout' => (int) env('EXPO_PUSH_TIMEOUT', 10),
    ],

    'sms' => [
        // Text the delivery OTP to the customer's phone when it is issued.
        'delivery_otp' => (bool) env('NOTIFICATIONS_SMS_DELIVERY_OTP', false),
    ],
];
