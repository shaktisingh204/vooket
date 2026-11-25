<?php

namespace App\Support;

/**
 * Which stored images the demo tooling may overwrite.
 *
 * Demo seeding copies catalog images to the public disk under `demo/<zone>/`
 * and stores them as `/storage/demo/...` (or a full URL ending in that path);
 * vendor and admin uploads are stored elsewhere (`products/`,
 * `category-images/`, ...). Only an empty image, a stock placeholder
 * (picsum) or an image that demo tooling itself stored may be replaced, so
 * an image a vendor or an admin uploaded is never touched.
 */
final class DemoImage
{
    public static function isReplaceable(?string $stored): bool
    {
        $stored = strtolower(trim((string) $stored));

        if ($stored === '') {
            return true;
        }

        if (str_contains($stored, 'picsum.photos')) {
            return true;
        }

        $path = (string) (parse_url($stored, PHP_URL_PATH) ?? '');

        return str_starts_with($path, '/storage/demo/');
    }
}
