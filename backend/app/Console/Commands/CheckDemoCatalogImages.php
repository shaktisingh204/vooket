<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Guard against one photo standing in for several dishes: fails when two
 * different catalog products (by catalog key) point at the same image path
 * or at byte-identical image files.
 *
 * Only image files present under --images can be compared byte for byte (the
 * repository holds the committed photos; a server's deploy directory holds
 * every downloaded one too), so run it there for the full check. The same
 * key in several outlets (e.g. Prawn Biryani at two restaurants, Refined
 * Sunflower Oil at every store) is one product and may share its photo.
 */
class CheckDemoCatalogImages extends Command
{
    protected $signature = 'demo:check-catalog-images
        {--catalog= : Path to the catalog JSON file}
        {--images= : Directory the catalog image paths are relative to (defaults to the catalog directory)}';

    protected $description = 'Fail when different demo catalog dishes or products share one photo (same path or byte-identical file)';

    /**
     * Groups of catalog keys that are one dish in different sizes and may
     * share a photo. Gulab Jamun (2 pcs) and Gulab Jamun (4 pcs) are listed
     * under the single key `gulab-jamun`; per-size keys would go here.
     *
     * @var array<int, array<int, string>>
     */
    public const MAY_SHARE_A_PHOTO = [
        ['gulab-jamun', 'gulab-jamun-2-pcs', 'gulab-jamun-4-pcs'],
    ];

    public function handle(): int
    {
        $catalogPath = (string) $this->option('catalog');
        $catalog = is_file($catalogPath) ? json_decode((string) file_get_contents($catalogPath), true) : null;
        if (! is_array($catalog)) {
            $this->error('Pass --catalog=<path to a readable catalog JSON file>.');

            return self::FAILURE;
        }

        $imagesDirectory = rtrim((string) ($this->option('images') ?: dirname($catalogPath)), '/');

        /** @var array<string, array<string, string>> $dishesByPath image path => [dish id => label] */
        $dishesByPath = [];
        foreach ($this->products($catalog) as [$key, $label, $image]) {
            $dishesByPath[$image][$this->dishId($key)] ??= $label;
        }

        $problems = [];
        $dishesByHash = [];
        $compared = 0;

        foreach ($dishesByPath as $path => $dishes) {
            if (count($dishes) > 1) {
                $problems[] = [$path, implode(', ', $dishes), 'same image path'];
            }

            $file = $imagesDirectory.'/'.$path;
            if (str_contains($path, '..') || ! is_file($file)) {
                continue;
            }

            $compared++;
            $hash = (string) md5_file($file);
            foreach ($dishes as $dishId => $label) {
                $dishesByHash[$hash][$dishId] ??= $label.' ('.$path.')';
            }
        }

        foreach ($dishesByHash as $dishes) {
            if (count($dishes) > 1) {
                $problems[] = ['-', implode(', ', $dishes), 'byte-identical files'];
            }
        }

        if ($problems !== []) {
            $this->table(['Image', 'Dishes', 'Problem'], $problems);
            $this->error(sprintf('%d image(s) are shared by different dishes; give each dish its own photo.', count($problems)));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Every dish has its own photo: %d image path(s), %d file(s) compared byte for byte, %d not present under %s.',
            count($dishesByPath), $compared, count($dishesByPath) - $compared, $imagesDirectory,
        ));

        return self::SUCCESS;
    }

    /**
     * Every restaurant dish and store product with an image.
     *
     * @param  array<string, mixed>  $catalog
     * @return array<int, array{0: string, 1: string, 2: string}> [key, label, relative image path]
     */
    private function products(array $catalog): array
    {
        $products = [];
        $outlets = [
            ['restaurants', 'items'],
            ['stores', 'products'],
        ];

        foreach ($outlets as [$outletsKey, $itemsKey]) {
            foreach ((array) ($catalog[$outletsKey] ?? []) as $outlet) {
                foreach ((array) ($outlet['categories'] ?? []) as $category) {
                    foreach ((array) ($category[$itemsKey] ?? []) as $item) {
                        $key = (string) ($item['key'] ?? '');
                        $image = ltrim(str_replace('\\', '/', trim((string) ($item['image'] ?? ''))), '/');
                        if ($key !== '' && $image !== '') {
                            $products[] = [$key, ($item['name'] ?? $key).' @ '.($outlet['name'] ?? '?'), $image];
                        }
                    }
                }
            }
        }

        return $products;
    }

    private function dishId(string $key): string
    {
        foreach (self::MAY_SHARE_A_PHOTO as $index => $keys) {
            if (in_array($key, $keys, true)) {
                return 'shared-group-'.$index;
            }
        }

        return $key;
    }
}
