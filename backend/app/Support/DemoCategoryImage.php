<?php

namespace App\Support;

/**
 * Which stored category images the demo tooling may overwrite: the same
 * rule as every demo image ({@see DemoImage::isReplaceable()}). Admin
 * uploads are stored under `category-images/` and are never replaced.
 */
final class DemoCategoryImage
{
    public static function isReplaceable(?string $stored): bool
    {
        return DemoImage::isReplaceable($stored);
    }
}
