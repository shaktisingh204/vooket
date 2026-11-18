<?php

namespace App\Support;

/**
 * Resolves stored media references to a URL on the current public storage
 * origin at read time.
 *
 * Seed data and older uploads stored absolute URLs such as
 * `http://localhost:8001/storage/products/abc.webp`. Those break the moment
 * the API runs anywhere else, so instead of trusting the stored origin we
 * rebuild any `/storage/...` reference against `filesystems.disks.public.url`
 * (APP_URL/storage):
 *
 *  - `/storage/x` and `storage/x` become `<public url>/x`;
 *  - absolute URLs whose path starts with `/storage/` are rewritten when their
 *    host is a development host (localhost, 127.0.0.1, 0.0.0.0, ::1), the
 *    current APP_URL host, or listed in `filesystems.media_rewrite_hosts`
 *    (an old production host after a domain move);
 *  - everything else (external CDNs, data URIs, bare paths, emoji) is returned
 *    unchanged.
 *
 * The function is idempotent, so it is safe to apply to values that were
 * already resolved.
 */
final class MediaUrl
{
    private const DEV_HOSTS = ['localhost', '127.0.0.1', '0.0.0.0', '::1', '[::1]'];

    public static function resolve(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return $value;
        }

        if (str_starts_with($trimmed, '/storage/')) {
            return self::publicBase().'/'.substr($trimmed, strlen('/storage/'));
        }

        if (str_starts_with($trimmed, 'storage/')) {
            return self::publicBase().'/'.substr($trimmed, strlen('storage/'));
        }

        if (! preg_match('#^https?://#i', $trimmed)) {
            return $value;
        }

        $parts = parse_url($trimmed);

        if ($parts === false || ! isset($parts['host'], $parts['path'])) {
            return $value;
        }

        if (! str_starts_with($parts['path'], '/storage/')) {
            return $value;
        }

        if (! in_array(strtolower($parts['host']), self::rewritableHosts(), true)) {
            return $value;
        }

        $resolved = self::publicBase().'/'.substr($parts['path'], strlen('/storage/'));

        if (isset($parts['query'])) {
            $resolved .= '?'.$parts['query'];
        }

        return $resolved;
    }

    private static function publicBase(): string
    {
        return rtrim((string) config('filesystems.disks.public.url', '/storage'), '/');
    }

    /**
     * @return list<string>
     */
    private static function rewritableHosts(): array
    {
        $hosts = self::DEV_HOSTS;

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (is_string($appHost) && $appHost !== '') {
            $hosts[] = strtolower($appHost);
        }

        $extra = config('filesystems.media_rewrite_hosts', []);
        if (is_string($extra)) {
            $extra = explode(',', $extra);
        }

        foreach ((array) $extra as $host) {
            $host = strtolower(trim((string) $host));
            if ($host !== '') {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }
}
