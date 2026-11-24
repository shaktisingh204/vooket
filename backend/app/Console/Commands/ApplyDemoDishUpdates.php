<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Support\MealTimes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Apply catalog meal tags and replaced dish photos to demo dishes that were
 * already seeded by `demo:seed-zone`, WITHOUT re-seeding: only `meal_times`
 * (and `meal_times_inferred`) and, when the catalog's image file is present
 * in --images, `image` are written. Prices, availability, names, options,
 * stock and everything a vendor changed since stay as they are.
 *
 * Dishes are found like the seeder finds them: vendor by the restaurant's
 * account email, dish by vendor + catalog key (slug). Safe to re-run: an
 * image already on the public disk with the same contents is not rewritten
 * and a dish already up to date is not saved.
 */
class ApplyDemoDishUpdates extends Command
{
    protected $signature = 'demo:apply-dish-updates
        {zone_code : Code of the zone the demo was seeded into, e.g. BLS-ARJUNPUR}
        {--catalog= : Path to the catalog JSON file}
        {--images= : Directory the catalog image paths are relative to (defaults to the catalog directory)}
        {--only= : Comma-separated dish keys to update (default: every dish in the catalog)}
        {--no-images : Only apply meal tags}
        {--dry-run : Show what would change without saving}
        {--force : Allow running in production}';

    protected $description = 'Apply catalog meal tags and replaced photos to already-seeded demo dishes without resetting anything else';

    private const IMAGE_EXTENSIONS = ['webp', 'jpg', 'jpeg', 'png'];

    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Refusing to update demo data in production without --force.');

            return self::FAILURE;
        }

        $catalogPath = (string) $this->option('catalog');
        $catalog = is_file($catalogPath) ? json_decode((string) file_get_contents($catalogPath), true) : null;
        if (! is_array($catalog)) {
            $this->error('Pass --catalog=<path to a readable catalog JSON file>.');

            return self::FAILURE;
        }

        $zone = Zone::where('code', $this->argument('zone_code'))->first();
        if (! $zone) {
            $this->error("Zone {$this->argument('zone_code')} not found.");

            return self::FAILURE;
        }

        $imagesDirectory = rtrim((string) ($this->option('images') ?: dirname($catalogPath)), '/');
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        $dryRun = (bool) $this->option('dry-run');
        $withImages = ! $this->option('no-images');
        $zoneDirectory = preg_replace('/[^A-Za-z0-9_-]+/', '-', $zone->code);

        $rows = [];
        $stats = ['updated' => 0, 'unchanged' => 0, 'missing' => 0];

        foreach ($catalog['restaurants'] ?? [] as $restaurant) {
            $userId = User::where('email', (string) ($restaurant['email'] ?? ''))->value('id');
            $vendor = $userId ? Vendor::where('user_id', $userId)->first() : null;

            foreach ($restaurant['categories'] ?? [] as $category) {
                foreach ($category['items'] ?? [] as $item) {
                    $key = (string) ($item['key'] ?? '');
                    if ($key === '' || ($only !== [] && ! in_array($key, $only, true))) {
                        continue;
                    }

                    $product = $vendor ? Product::where('vendor_id', $vendor->id)->where('slug', $key)->first() : null;
                    if (! $product) {
                        $stats['missing']++;
                        $rows[] = [$key, $restaurant['name'] ?? '?', 'not seeded: skipped'];

                        continue;
                    }

                    $changes = [];
                    $tags = MealTimes::normaliseTags($item['meal_times'] ?? null);
                    if ($tags !== [] && ($product->meal_times !== $tags || $product->meal_times_inferred)) {
                        $changes['meal_times'] = $tags;
                        $changes['meal_times_inferred'] = false;
                    }

                    if ($withImages) {
                        $image = $this->storeImage((string) ($item['image'] ?? ''), $imagesDirectory, $zoneDirectory, $dryRun);
                        if ($image !== null && $product->getRawOriginal('image') !== $image) {
                            $changes['image'] = $image;
                        }
                    }

                    if ($changes === []) {
                        $stats['unchanged']++;

                        continue;
                    }

                    $stats['updated']++;
                    $summary = [];
                    if (isset($changes['meal_times'])) {
                        $summary[] = 'meals: '.implode('/', $changes['meal_times']);
                    }
                    if (isset($changes['image'])) {
                        $summary[] = 'image: '.$changes['image'];
                    }
                    $rows[] = [$key, $restaurant['name'] ?? '?', implode(', ', $summary)];

                    if (! $dryRun) {
                        $product->forceFill($changes)->save();
                    }
                }
            }
        }

        if ($rows !== []) {
            $this->table(['Dish', 'Restaurant', $dryRun ? 'Would change' : 'Changed'], $rows);
        }

        $this->info(sprintf('%d dish(es) %s, %d already up to date, %d not found.', $stats['updated'], $dryRun ? 'would change' : 'updated', $stats['unchanged'], $stats['missing']));

        return self::SUCCESS;
    }

    /**
     * Copy a catalog image to the public disk exactly where demo:seed-zone
     * puts it (`demo/<zone>/<path>`) and return its stored path, or null
     * when the source file is not available (the dish keeps its image).
     */
    private function storeImage(string $relativePath, string $imagesDirectory, string $zoneDirectory, bool $dryRun): ?string
    {
        $relativePath = ltrim(str_replace('\\', '/', trim($relativePath)), '/');

        if ($relativePath === '' || str_contains($relativePath, '..')
            || ! in_array(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)) {
            return null;
        }

        $source = $imagesDirectory.'/'.$relativePath;
        if (! is_file($source)) {
            return null;
        }

        $target = 'demo/'.$zoneDirectory.'/'.preg_replace('#^images/#', '', $relativePath);
        $disk = Storage::disk('public');
        $contents = (string) file_get_contents($source);

        if (! $dryRun && (! $disk->exists($target) || md5((string) $disk->get($target)) !== md5($contents))) {
            if (! $disk->put($target, $contents)) {
                $this->warn("Image {$relativePath} could not be written to the public disk.");

                return null;
            }
        }

        return '/storage/'.$target;
    }
}
