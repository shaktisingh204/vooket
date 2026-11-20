<?php

/**
 * Hosts allowed to open a Reverb socket.
 *
 * Reverb compares only the host part of the Origin header (Str::is, so
 * `*.example.com` works). Entries may therefore be written as bare hosts or
 * as full origins (`https://admin.example.com`, as in CORS_ALLOWED_ORIGINS);
 * the scheme, port and path are stripped here.
 *
 * React Native's WebSocket (Android OkHttp and iOS) has no page origin, so it
 * sends an Origin built from the socket URL itself, i.e. the public API/Reverb
 * host. Unless `*` is configured, the hosts of APP_URL and REVERB_PUBLIC_HOST
 * are always added so the mobile apps are never refused with
 * "4009 Origin not allowed".
 *
 * @return list<string>
 */
$reverbAllowedOrigins = static function (): array {
    $toHost = static function (?string $value): string {
        $value = trim((string) $value);
        $value = (string) preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', $value);

        return strtolower((string) preg_replace('#[:/?].*$#', '', $value));
    };

    $configured = array_values(array_filter(array_map(
        $toHost,
        explode(',', (string) env('REVERB_ALLOWED_ORIGINS', '*')),
    ), static fn (string $host): bool => $host !== ''));

    if ($configured === [] || in_array('*', $configured, true)) {
        return ['*'];
    }

    foreach ([env('APP_URL'), env('REVERB_PUBLIC_HOST')] as $ownHost) {
        $host = $toHost(is_string($ownHost) ? $ownHost : null);

        if ($host !== '' && $host !== 'localhost' && ! in_array($host, $configured, true)) {
            $configured[] = $host;
        }
    }

    return $configured;
};

return [

    /*
    |--------------------------------------------------------------------------
    | Default Reverb Server
    |--------------------------------------------------------------------------
    |
    | This option controls the default server used by Reverb to handle
    | incoming messages as well as broadcasting message to all your
    | connected clients. At this time only "reverb" is supported.
    |
    */

    'default' => env('REVERB_SERVER', 'reverb'),

    /*
    |--------------------------------------------------------------------------
    | Reverb Servers
    |--------------------------------------------------------------------------
    |
    | Here you may define details for each of the supported Reverb servers.
    | Each server has its own configuration options that are defined in
    | the array below. You should ensure all the options are present.
    |
    */

    'servers' => [

        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => env('REVERB_SERVER_PORT', 8080),
            'path' => env('REVERB_SERVER_PATH', ''),
            'hostname' => env('REVERB_HOST'),
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => env('REVERB_MAX_REQUEST_SIZE', 10_000),
            'scaling' => [
                'enabled' => env('REVERB_SCALING_ENABLED', false),
                'channel' => env('REVERB_SCALING_CHANNEL', 'reverb'),
                'server' => [
                    'url' => env('REDIS_URL'),
                    'host' => env('REDIS_HOST', '127.0.0.1'),
                    'port' => env('REDIS_PORT', '6379'),
                    'username' => env('REDIS_USERNAME'),
                    'password' => env('REDIS_PASSWORD'),
                    'database' => env('REDIS_DB', '0'),
                    'timeout' => env('REDIS_TIMEOUT', 60),
                ],
            ],
            'pulse_ingest_interval' => env('REVERB_PULSE_INGEST_INTERVAL', 15),
            'telescope_ingest_interval' => env('REVERB_TELESCOPE_INGEST_INTERVAL', 15),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Public Socket Address
    |--------------------------------------------------------------------------
    |
    | Where browsers and the mobile apps reach Reverb (through the edge
    | proxy). REVERB_HOST/PORT/SCHEME are only the API's internal hop to the
    | Reverb process (e.g. `reverb:8080` in Docker), so they must never be
    | handed to clients. Unset values fall back to APP_URL when it is https
    | (nginx proxies /app and /apps on the API host), otherwise to the
    | internal address, which is what local development uses.
    |
    */

    'public' => [
        'host' => env('REVERB_PUBLIC_HOST'),
        'port' => env('REVERB_PUBLIC_PORT'),
        'scheme' => env('REVERB_PUBLIC_SCHEME'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reverb Applications
    |--------------------------------------------------------------------------
    |
    | Here you may define how Reverb applications are managed. If you choose
    | to use the "config" provider, you may define an array of apps which
    | your server will support, including their connection credentials.
    |
    */

    'apps' => [

        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID'),
                'options' => [
                    'host' => env('REVERB_HOST'),
                    'port' => env('REVERB_PORT', 443),
                    'scheme' => env('REVERB_SCHEME', 'https'),
                    'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
                ],
                'allowed_origins' => $reverbAllowedOrigins(),
                'ping_interval' => env('REVERB_APP_PING_INTERVAL', 60),
                'activity_timeout' => env('REVERB_APP_ACTIVITY_TIMEOUT', 30),
                'max_connections' => env('REVERB_APP_MAX_CONNECTIONS'),
                'max_message_size' => env('REVERB_APP_MAX_MESSAGE_SIZE', 10_000),
                'accept_client_events_from' => env('REVERB_APP_ACCEPT_CLIENT_EVENTS_FROM', 'members'),
                'rate_limiting' => [
                    'enabled' => env('REVERB_APP_RATE_LIMITING_ENABLED', false),
                    'max_attempts' => env('REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS', 60),
                    'decay_seconds' => env('REVERB_APP_RATE_LIMIT_DECAY_SECONDS', 60),
                    'terminate_on_limit' => env('REVERB_APP_RATE_LIMIT_TERMINATE', false),
                ],
            ],
        ],

    ],

];
