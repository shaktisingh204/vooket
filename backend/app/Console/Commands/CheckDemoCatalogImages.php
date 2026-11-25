<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Guard against one photo standing in for several things: fails when two
 * different catalog entries — dishes and grocery products (by catalog key),
 * restaurant / store logos and covers, home banners, grocery category and
 * Food category images — point at the same image path, at byte-identical
 * files, or at look-alike files (a re-encoded or resized copy of the same
 * photo, found with a 256-bit difference hash computed with GD).
 *
 * Only image files present under --images can be compared (the repository
 * holds the committed photos; a server's deploy directory holds every
 * downloaded one too), so run it there for the full check. The same key in
 * several outlets (e.g. Prawn Biryani at two restaurants, Refined Sunflower
 * Oil at every store) is one product and may share its photo.
 */
class CheckDemoCatalogImages extends Command
{
    protected $signature = 'demo:check-catalog-images
        {--catalog= : Path to the catalog JSON file}
        {--images= : Directory the catalog image paths are relative to (defaults to the catalog directory)}';

    protected $description = 'Fail when different demo catalog dishes, products, logos, covers, banners or categories share one photo (same path, identical bytes or a look-alike copy)';

    /**
     * Groups of entry ids that are one thing and may share a photo. Gulab
     * Jamun (2 pcs) and Gulab Jamun (4 pcs) are listed under the single key
     * `gulab-jamun`; per-size keys would go here.
     *
     * @var array<int, array<int, string>>
     */
    public const MAY_SHARE_A_PHOTO = [
        ['gulab-jamun', 'gulab-jamun-2-pcs', 'gulab-jamun-4-pcs'],
    ];

    /**
     * Two photos whose 256-bit difference hashes differ in at most this many
     * bits are the same picture (re-encoded / resized copies land at 0-4;
     * different photos in the demo catalog are 38+ bits apart).
     */
    public const LOOK_ALIKE_MAX_DISTANCE = 16;

    private const HASH_SIZE = 16;

    public function handle(): int
    {
        $catalogPath = (string) $this->option('catalog');
        $catalog = is_file($catalogPath) ? json_decode((string) file_get_contents($catalogPath), true) : null;
        if (! is_array($catalog)) {
            $this->error('Pass --catalog=<path to a readable catalog JSON file>.');

            return self::FAILURE;
        }

        $imagesDirectory = rtrim((string) ($this->option('images') ?: dirname($catalogPath)), '/');

        /** @var array<string, array<string, string>> $entriesByPath image path => [entry id => label] */
        $entriesByPath = [];
        foreach ($this->entries($catalog) as [$id, $label, $image]) {
            $entriesByPath[$image][$this->shareGroup($id)] ??= $label;
        }

        $problems = [];
        /** @var array<string, array{entries: array<string, string>, hash: ?string}> $files md5 => entries + perceptual hash */
        $files = [];

        foreach ($entriesByPath as $path => $entries) {
            if (count($entries) > 1) {
                $problems[] = [$path, implode(', ', $entries), 'same image path'];
            }

            $file = $imagesDirectory.'/'.$path;
            if (str_contains($path, '..') || ! is_file($file)) {
                continue;
            }

            $md5 = (string) md5_file($file);
            $files[$md5] ??= ['entries' => [], 'hash' => $this->differenceHash($file), 'paths' => []];
            $files[$md5]['paths'][] = $path;
            foreach ($entries as $id => $label) {
                $files[$md5]['entries'][$id] ??= $label.' ('.$path.')';
            }
        }

        foreach ($files as $file) {
            if (count($file['entries']) > 1) {
                $problems[] = [implode(', ', array_unique($file['paths'])), implode(', ', $file['entries']), 'byte-identical files'];
            }
        }

        $hashed = array_values(array_filter($files, fn (array $file) => $file['hash'] !== null));
        $count = count($hashed);
        for ($a = 0; $a < $count; $a++) {
            for ($b = $a + 1; $b < $count; $b++) {
                $distance = $this->distance((string) $hashed[$a]['hash'], (string) $hashed[$b]['hash']);
                $sameEntries = array_diff_key($hashed[$a]['entries'], $hashed[$b]['entries']) === []
                    && array_diff_key($hashed[$b]['entries'], $hashed[$a]['entries']) === [];
                if ($distance <= self::LOOK_ALIKE_MAX_DISTANCE && ! $sameEntries) {
                    $problems[] = [
                        implode(', ', array_unique([...$hashed[$a]['paths'], ...$hashed[$b]['paths']])),
                        implode(', ', array_unique([...array_values($hashed[$a]['entries']), ...array_values($hashed[$b]['entries'])])),
                        "look-alike copies ({$distance} of 256 bits differ)",
                    ];
                }
            }
        }

        if ($problems !== []) {
            $this->table(['Image', 'Used by', 'Problem'], $problems);
            $this->error(sprintf('%d image(s) are shared by different catalog entries; give each its own photo.', count($problems)));

            return self::FAILURE;
        }

        $present = array_sum(array_map(fn (array $file) => count(array_unique($file['paths'])), $files));
        $this->info(sprintf(
            'Every dish, product, logo, cover, banner and category has its own photo: %d image path(s), %d compared (bytes and look-alikes), %d not present under %s.',
            count($entriesByPath), $present, count($entriesByPath) - $present, $imagesDirectory,
        ));

        return self::SUCCESS;
    }

    /**
     * Every catalog entry with an image.
     *
     * @param  array<string, mixed>  $catalog
     * @return array<int, array{0: string, 1: string, 2: string}> [entry id, label, relative image path]
     */
    private function entries(array $catalog): array
    {
        $entries = [];
        $add = function (string $id, string $label, mixed $image) use (&$entries): void {
            $image = ltrim(str_replace('\\', '/', trim((string) $image)), '/');
            if ($image !== '') {
                $entries[] = [$id, $label, $image];
            }
        };

        foreach ([['restaurants', 'items'], ['stores', 'products']] as [$outletsKey, $itemsKey]) {
            foreach ((array) ($catalog[$outletsKey] ?? []) as $outlet) {
                $outletKey = (string) ($outlet['key'] ?? '');
                $outletName = (string) ($outlet['name'] ?? $outletKey);
                $add("logo:{$outletKey}", "{$outletName} logo", $outlet['logo'] ?? null);
                $add("cover:{$outletKey}", "{$outletName} cover", $outlet['cover'] ?? null);

                foreach ((array) ($outlet['categories'] ?? []) as $category) {
                    $categoryName = (string) ($category['name'] ?? '');
                    $add('category:'.Str::slug($categoryName), "{$categoryName} category", $category['image'] ?? null);

                    foreach ((array) ($category[$itemsKey] ?? []) as $item) {
                        $key = (string) ($item['key'] ?? '');
                        if ($key !== '') {
                            $add($key, ($item['name'] ?? $key).' @ '.$outletName, $item['image'] ?? null);
                        }
                    }
                }
            }
        }

        foreach ((array) ($catalog['banners'] ?? []) as $banner) {
            $add('banner:'.Str::slug((string) ($banner['title'] ?? '')), ($banner['title'] ?? '?').' banner', $banner['image'] ?? null);
        }

        foreach ((array) ($catalog['food_categories'] ?? []) as $category) {
            $add('food-category:'.($category['slug'] ?? ''), ($category['name'] ?? '?').' Food category', $category['image'] ?? null);
        }

        return $entries;
    }

    private function shareGroup(string $id): string
    {
        foreach (self::MAY_SHARE_A_PHOTO as $index => $ids) {
            if (in_array($id, $ids, true)) {
                return 'shared-group-'.$index;
            }
        }

        return $id;
    }

    /**
     * A 256-bit difference hash (dHash): the image is flattened onto white,
     * shrunk to 17x16 grey pixels and each bit says whether a pixel is
     * brighter than its right neighbour. Re-encoding, resizing and light
     * compression keep it; a different photo does not. Null when GD cannot
     * read the file.
     */
    private function differenceHash(string $file): ?string
    {
        $source = @imagecreatefromstring((string) file_get_contents($file));
        if ($source === false) {
            return null;
        }

        $width = self::HASH_SIZE + 1;
        $height = self::HASH_SIZE;
        $small = imagecreatetruecolor($width, $height);
        imagefill($small, 0, 0, (int) imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        $hash = '';
        for ($y = 0; $y < $height; $y++) {
            $byte = 0;
            for ($x = 0; $x < self::HASH_SIZE; $x++) {
                $byte = ($byte << 1) | ($this->grey($small, $x, $y) > $this->grey($small, $x + 1, $y) ? 1 : 0);
                if ($x % 8 === 7) {
                    $hash .= chr($byte);
                    $byte = 0;
                }
            }
        }

        return $hash;
    }

    private function grey(\GdImage $image, int $x, int $y): float
    {
        $rgb = imagecolorat($image, $x, $y);

        return 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
    }

    /**
     * Number of differing bits between two packed hashes.
     */
    private function distance(string $a, string $b): int
    {
        $distance = 0;
        foreach (str_split($a ^ $b) as $byte) {
            $distance += substr_count(decbin(ord($byte)), '1');
        }

        return $distance;
    }
}
