<?php

use App\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    |--------------------------------------------------------------------------
    | OTP Security
    |--------------------------------------------------------------------------
    |
    | These options tune the one-time password flow. OTPs are always stored
    | hashed and expire; the values below control how long they remain valid,
    | how many wrong verification attempts are allowed before the record is
    | invalidated, and how long a user must wait before requesting a resend.
    |
    */

    'otp' => [
        'ttl_minutes' => (int) env('OTP_TTL_MINUTES', 10),
        'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),
        'max_resend_attempts' => (int) env('OTP_MAX_RESEND_ATTEMPTS', 3),
        'resend_cooldown_seconds' => (int) env('OTP_RESEND_COOLDOWN_SECONDS', 60),
        // Country code used to build E.164 numbers for SMS providers.
        'default_country_code' => env('OTP_DEFAULT_COUNTRY_CODE', '+91'),
        // Country codes accepted for phone sign-in, registration and phone
        // changes (comma separated). OTPs can only be sent to these countries.
        'allowed_country_codes' => array_values(array_filter(array_map('trim', explode(',', (string) env('OTP_ALLOWED_COUNTRY_CODES', env('OTP_DEFAULT_COUNTRY_CODE', '+91')))))),
        'throttle' => [
            'send' => [
                // Sent per request; keys combine normalized phone + IP.
                'max' => (int) env('OTP_SEND_THROTTLE_MAX', 5),
                'decay_minutes' => (int) env('OTP_SEND_THROTTLE_DECAY_MINUTES', 1),
            ],
            // Extra caps that apply regardless of IP (per phone) and of phone (per IP).
            'send_per_phone' => [
                'max' => (int) env('OTP_SEND_PER_PHONE_THROTTLE_MAX', 10),
                'decay_minutes' => (int) env('OTP_SEND_PER_PHONE_THROTTLE_DECAY_MINUTES', 60),
            ],
            'send_per_ip' => [
                'max' => (int) env('OTP_SEND_PER_IP_THROTTLE_MAX', 30),
                'decay_minutes' => (int) env('OTP_SEND_PER_IP_THROTTLE_DECAY_MINUTES', 60),
            ],
            'verify' => [
                'max' => (int) env('OTP_VERIFY_THROTTLE_MAX', 10),
                'decay_minutes' => (int) env('OTP_VERIFY_THROTTLE_DECAY_MINUTES', 15),
            ],
            // Driver submitting the customer's ride start OTP; keyed by driver + ride.
            'ride_verify' => [
                'max' => (int) env('RIDE_OTP_VERIFY_THROTTLE_MAX', 5),
                'decay_minutes' => (int) env('RIDE_OTP_VERIFY_THROTTLE_DECAY_MINUTES', 10),
                // Wrong guesses on one ride before its OTP is regenerated.
                'max_failures' => (int) env('RIDE_OTP_MAX_FAILURES', 5),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Auth Endpoint Rate Limits
    |--------------------------------------------------------------------------
    |
    | Named RateLimiter definitions live in AppServiceProvider boot(). These
    | values keep the limits high enough for normal development testing while
    | still preventing credential stuffing and registration spam.
    |
    */

    /*
    | Registration (customer, partner, driver, vendor) must carry an OTP
    | (`otp` + `otp_token` from POST /auth/otp/send purpose=verify) proving
    | control of the phone. Prevents pre-account hijacking.
    */

    'registration' => [
        'require_phone_otp' => (bool) env('AUTH_REGISTRATION_REQUIRE_OTP', true),
    ],

    'email_change' => [
        'code_ttl_minutes' => (int) env('EMAIL_CHANGE_CODE_TTL_MINUTES', 30),
    ],

    'rate_limits' => [
        'register' => [
            'max' => (int) env('AUTH_REGISTER_THROTTLE_MAX', 5),
            'decay_minutes' => (int) env('AUTH_REGISTER_THROTTLE_DECAY_MINUTES', 1),
        ],
        'login' => [
            'max' => (int) env('AUTH_LOGIN_THROTTLE_MAX', 10),
            'decay_minutes' => (int) env('AUTH_LOGIN_THROTTLE_DECAY_MINUTES', 1),
        ],
        // Per-account cap regardless of IP (distributed credential stuffing).
        'login_per_account' => [
            'max' => (int) env('AUTH_LOGIN_PER_ACCOUNT_THROTTLE_MAX', 30),
            'decay_minutes' => (int) env('AUTH_LOGIN_PER_ACCOUNT_THROTTLE_DECAY_MINUTES', 60),
        ],
        'refresh' => [
            'max' => (int) env('AUTH_REFRESH_THROTTLE_MAX', 30),
            'decay_minutes' => (int) env('AUTH_REFRESH_THROTTLE_DECAY_MINUTES', 1),
        ],
        'geocode' => [
            'max' => (int) env('GEOCODE_THROTTLE_MAX', 60),
            'decay_minutes' => (int) env('GEOCODE_THROTTLE_DECAY_MINUTES', 1),
        ],
        'email_change_verify' => [
            'max' => (int) env('EMAIL_CHANGE_VERIFY_THROTTLE_MAX', 10),
            'decay_minutes' => (int) env('EMAIL_CHANGE_VERIFY_THROTTLE_DECAY_MINUTES', 15),
        ],
        'login_email' => [
            'max' => (int) env('AUTH_LOGIN_EMAIL_THROTTLE_MAX', 10),
            'decay_minutes' => (int) env('AUTH_LOGIN_EMAIL_THROTTLE_DECAY_MINUTES', 1),
        ],
        'google_login' => [
            'max' => (int) env('AUTH_GOOGLE_LOGIN_THROTTLE_MAX', 10),
            'decay_minutes' => (int) env('AUTH_GOOGLE_LOGIN_THROTTLE_DECAY_MINUTES', 1),
        ],
        'forgot_password' => [
            'max' => (int) env('AUTH_FORGOT_PASSWORD_THROTTLE_MAX', 5),
            'decay_minutes' => (int) env('AUTH_FORGOT_PASSWORD_THROTTLE_DECAY_MINUTES', 10),
        ],
        'reset_password' => [
            'max' => (int) env('AUTH_RESET_PASSWORD_THROTTLE_MAX', 10),
            'decay_minutes' => (int) env('AUTH_RESET_PASSWORD_THROTTLE_DECAY_MINUTES', 10),
        ],
        'partner_register' => [
            'max' => (int) env('AUTH_PARTNER_REGISTER_THROTTLE_MAX', 5),
            'decay_minutes' => (int) env('AUTH_PARTNER_REGISTER_THROTTLE_DECAY_MINUTES', 1),
        ],
        'vendor_register' => [
            'max' => (int) env('AUTH_VENDOR_REGISTER_THROTTLE_MAX', 5),
            'decay_minutes' => (int) env('AUTH_VENDOR_REGISTER_THROTTLE_DECAY_MINUTES', 1),
        ],
    ],

];
