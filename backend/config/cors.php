<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| Allowed browser origins come from CORS_ALLOWED_ORIGINS (comma separated,
| e.g. "https://admin.example.com,https://vendor.example.com"). The Vite dev
| server origins are only allowed by default when APP_ENV=local; every other
| environment trusts nothing unless explicitly configured. Note that
| app()->environment() is not available while config files load, so the raw
| APP_ENV value is read here.
|
*/

$parseList = static fn (?string $value): array => array_values(array_filter(
    array_map('trim', explode(',', (string) $value)),
    static fn (string $item): bool => $item !== '',
));

$localDevOrigins = [];
foreach ([5173, 5174, 5175, 5176, 5177] as $port) {
    $localDevOrigins[] = "http://localhost:{$port}";
    $localDevOrigins[] = "http://127.0.0.1:{$port}";
}

$configuredOrigins = $parseList(env('CORS_ALLOWED_ORIGINS'));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $configuredOrigins !== []
        ? $configuredOrigins
        : (env('APP_ENV') === 'local' ? $localDevOrigins : []),
    'allowed_origins_patterns' => $parseList(env('CORS_ALLOWED_ORIGIN_PATTERNS')),
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
