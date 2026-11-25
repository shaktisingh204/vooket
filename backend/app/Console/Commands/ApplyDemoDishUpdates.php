<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Support\DemoImage;
use App\Support\MealTimes;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Apply catalog meal tags and replaced photos to demo data that was already
 * seeded by `demo:seed-zone`, WITHOUT re-seeding: dishes and grocery products
 * (`meal_times` / `meal_times_inferred` for dishes, `image`), restaurant and
 * store logos and covers (on the vendor and its outlet row) and home banners
 * (`image`). Images are only written when the catalog's file is present in
 * --images. Prices, availability, names, options, stock and everything a
 * vendor changed since stay as they are.
 *
 * An image is only replaced while the record still shows a demo-managed
 * image ({@see DemoImage::isReplaceable()}: empty, a placeholder or one demo
 * tooling stored under `/storage/demo/`); a photo, logo, cover or banner the
 * vendor or an admin uploaded is never overwritten.
 *
 * Records are found like the seeder finds them: vendor by the restaurant's
 * or store's account email, product by vendor + catalog key (slug), outlet by
 * vendor, banner by title + service. Safe to re-run: an image already on the
 * public disk with the same contents is not rewritten and a record already
 * up to date is not saved.
 */
class ApplyDemoDishUpdates extends Command
{
    protected $signature = 'demo:apply-dish-updates
        {zone_code : Code of the zone the demo was seeded into, e.g. BLS-ARJUNPUR}
        {--catalog= : Path to the catalog JSON file}
        {--images= : Directory the catalog image paths are relative to (defaults to the catalog directory)}
        {--only= : Comma-separated dish / product keys, outlet keys (logo and cover) or banner slugs to update (default: everything in the catalog)}
        {--no-images : Only apply meal tags}
        {--dry-run : Show what would change without saving}
        {--force : Allow running in production}';

    protected $description = 'Apply catalog meal tags and replaced photos, logos, covers and banners to already-seeded demo data without resetting anything else';

    private const IMAGE_EXTENSIONS = ['webp', 'jpg', 'jpeg', 'png'];

    private const KEPT = 'kept the vendor/admin image';

    private string $imagesDirectory;

    private string $zoneDirectory;

    private bool $dryRun;

    /** @var array<int, array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    /** @var array{updated: int, unchanged: int, missing: int, kept: int, outlets: int, banners: int} */
    private array $stats = ['updated' => 0, 'unchanged' => 0, 'missing' => 0, 'kept' => 0, 'outlets' => 0, 'banners' => 0];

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

        // The command object is reused by repeated calls in one process.
        $this->rows = [];
        $this->stats = ['updated' => 0, 'unchanged' => 0, 'missing' => 0, 'kept' => 0, 'outlets' => 0, 'banners' => 0];
        $this->imagesDirectory = rtrim((string) ($this->option('images') ?: dirname($catalogPath)), '/');
        $this->zoneDirectory = (string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $zone->code);
        $this->dryRun = (bool) $this->option('dry-run');
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        $withImages = ! $this->option('no-images');
        $wanted = fn (string $key) => $key !== '' && ($only === [] || in_array($key, $only, true));

        $outlets = array_merge(
            array_map(fn (array $restaurant) => [$restaurant, 'items'], (array) ($catalog['restaurants'] ?? [])),
            array_map(fn (array $store) => [$store, 'products'], (array) ($catalog['stores'] ?? [])),
        );

        foreach ($outlets as [$outlet, $itemsKey]) {
            $userId = User::where('email', (string) ($outlet['email'] ?? ''))->value('id');
            $vendor = $userId ? Vendor::where('user_id', $userId)->first() : null;

            if ($withImages && $wanted((string) ($outlet['key'] ?? ''))) {
                $this->applyOutletImages($outlet, $vendor);
            }

            foreach ($outlet['categories'] ?? [] as $category) {
                foreach ($category[$itemsKey] ?? [] as $item) {
                    $key = (string) ($item['key'] ?? '');
                    if ($wanted($key)) {
                        $this->applyProduct($item, $outlet, $vendor, $withImages);
                    }
                }
            }
        }

        if ($withImages) {
            foreach ((array) ($catalog['banners'] ?? []) as $banner) {
                if ($wanted(Str::slug((string) ($banner['title'] ?? '')))) {
                    $this->applyBanner($banner);
                }
            }
        }

        if ($this->rows !== []) {
            $this->table(['Item', 'Outlet', $this->dryRun ? 'Would change' : 'Changed'], $this->rows);
        }

        $this->info(sprintf(
            '%d dish(es) %s, %d already up to date, %d not found, %d vendor/admin image(s) kept; %d outlet logo/cover and %d banner image(s) %s.',
            $this->stats['updated'], $this->dryRun ? 'would change' : 'updated', $this->stats['unchanged'], $this->stats['missing'], $this->stats['kept'],
            $this->stats['outlets'], $this->stats['banners'], $this->dryRun ? 'would change' : 'updated',
        ));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $outlet
     */
    private function applyProduct(array $item, array $outlet, ?Vendor $vendor, bool $withImages): void
    {
        $key = (string) $item['key'];
        $product = $vendor ? Product::where('vendor_id', $vendor->id)->where('slug', $key)->first() : null;
        if (! $product) {
            $this->stats['missing']++;
            $this->rows[] = [$key, $outlet['name'] ?? '?', 'not seeded: skipped'];

            return;
        }

        $changes = [];
        $tags = MealTimes::normaliseTags($item['meal_times'] ?? null);
        if ($tags !== [] && ($product->meal_times !== $tags || $product->meal_times_inferred)) {
            $changes['meal_times'] = $tags;
            $changes['meal_times_inferred'] = false;
        }

        $keptOwnImage = false;
        if ($withImages) {
            $image = $this->replacement($product, 'image', (string) ($item['image'] ?? ''));
            $keptOwnImage = $image === self::KEPT;
            if ($image !== null && ! $keptOwnImage) {
                $changes['image'] = $image;
            }
        }

        if ($keptOwnImage) {
            $this->stats['kept']++;
        }

        if ($changes === []) {
            $this->stats['unchanged']++;
            if ($keptOwnImage) {
                $this->rows[] = [$key, $outlet['name'] ?? '?', self::KEPT];
            }

            return;
        }

        $this->stats['updated']++;
        $summary = [];
        if (isset($changes['meal_times'])) {
            $summary[] = 'meals: '.implode('/', $changes['meal_times']);
        }
        if (isset($changes['image'])) {
            $summary[] = 'image: '.$changes['image'];
        }
        if ($keptOwnImage) {
            $summary[] = self::KEPT;
        }
        $this->rows[] = [$key, $outlet['name'] ?? '?', implode(', ', $summary)];

        if (! $this->dryRun) {
            $product->forceFill($changes)->save();
        }
    }

    /**
     * The catalog logo and cover on the vendor and on its outlet row (the
     * row customers read), each replaced only while it is demo-managed.
     *
     * @param  array<string, mixed>  $outlet
     */
    private function applyOutletImages(array $outlet, ?Vendor $vendor): void
    {
        if (! $vendor) {
            return;
        }

        $outletRow = Restaurant::where('vendor_id', $vendor->id)->first() ?? Store::where('vendor_id', $vendor->id)->first();
        $catalogImages = ['logo' => (string) ($outlet['logo'] ?? ''), 'cover_image' => (string) ($outlet['cover'] ?? '')];

        foreach ([$vendor, $outletRow] as $record) {
            if (! $record) {
                continue;
            }

            $changes = [];
            $kept = [];
            foreach ($catalogImages as $column => $path) {
                $image = $this->replacement($record, $column, $path);
                if ($image === self::KEPT) {
                    $kept[] = $column;
                } elseif ($image !== null) {
                    $changes[$column] = $image;
                }
            }

            $label = class_basename($record).' logo / cover';
            if ($kept !== []) {
                $this->stats['kept'] += count($kept);
                $this->rows[] = [$label, $outlet['name'] ?? '?', self::KEPT.' ('.implode(', ', $kept).')'];
            }

            if ($changes === []) {
                continue;
            }

            $this->stats['outlets'] += count($changes);
            $this->rows[] = [$label, $outlet['name'] ?? '?', implode(', ', $changes)];

            if (! $this->dryRun) {
                $record->forceFill($changes)->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyBanner(array $data): void
    {
        $service = match ($data['target'] ?? 'food') {
            'grocery' => 'grocery',
            'ride', 'rides' => 'rides',
            default => 'food',
        };

        $banner = Banner::where('title', (string) ($data['title'] ?? ''))->where('service', $service)->first();
        if (! $banner) {
            return;
        }

        $image = $this->replacement($banner, 'image', (string) ($data['image'] ?? ''));
        if ($image === null) {
            return;
        }

        if ($image === self::KEPT) {
            $this->stats['kept']++;
            $this->rows[] = ['Banner', $banner->title, self::KEPT];

            return;
        }

        $this->stats['banners']++;
        $this->rows[] = ['Banner', $banner->title, $image];

        if (! $this->dryRun) {
            $banner->forceFill(['image' => $image])->save();
        }
    }

    /**
     * The stored catalog image to write into $column, self::KEPT when the
     * record shows an image demo tooling does not manage, or null when
     * nothing changes (no catalog file, or already that image).
     */
    private function replacement(Model $record, string $column, string $catalogPath): ?string
    {
        $image = $this->storeImage($catalogPath);
        $current = $record->getRawOriginal($column);

        if ($image === null || $current === $image) {
            return null;
        }

        return DemoImage::isReplaceable($current) ? $image : self::KEPT;
    }

    /**
     * Copy a catalog image to the public disk exactly where demo:seed-zone
     * puts it (`demo/<zone>/<path>`) and return its stored path, or null
     * when the source file is not available (the record keeps its image).
     */
    private function storeImage(string $relativePath): ?string
    {
        $relativePath = ltrim(str_replace('\\', '/', trim($relativePath)), '/');

        if ($relativePath === '' || str_contains($relativePath, '..')
            || ! in_array(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)) {
            return null;
        }

        $source = $this->imagesDirectory.'/'.$relativePath;
        if (! is_file($source)) {
            return null;
        }

        $target = 'demo/'.$this->zoneDirectory.'/'.preg_replace('#^images/#', '', $relativePath);
        $disk = Storage::disk('public');
        $contents = (string) file_get_contents($source);

        if (! $this->dryRun && (! $disk->exists($target) || md5((string) $disk->get($target)) !== md5($contents))) {
            if (! $disk->put($target, $contents)) {
                $this->warn("Image {$relativePath} could not be written to the public disk.");

                return null;
            }
        }

        return '/storage/'.$target;
    }
}
