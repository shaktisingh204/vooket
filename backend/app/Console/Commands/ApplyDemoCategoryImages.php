<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Zone;
use App\Support\DemoCategoryImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Apply the catalog's Food category images (the transparent cut-outs of the
 * customer Food category strip) to the platform Food categories that already
 * exist, WITHOUT re-seeding anything else.
 *
 * Images are copied to the public disk exactly where `demo:seed-zone` puts
 * them (`demo/<zone>/<path>`). A category's image is only replaced when it is
 * empty, a stock placeholder or an earlier demo image
 * ({@see DemoCategoryImage::isReplaceable()}): an admin upload is never
 * touched. Categories are never created here. Safe to re-run: identical files
 * are not rewritten and up-to-date categories are not saved.
 */
class ApplyDemoCategoryImages extends Command
{
    protected $signature = 'demo:apply-category-images
        {zone_code : Code of the zone the demo images belong to, e.g. BLS-ARJUNPUR}
        {--catalog= : Path to the catalog JSON file}
        {--images= : Directory the catalog image paths are relative to (defaults to the catalog directory)}
        {--dry-run : Show what would change without writing anything}
        {--force : Allow running in production}';

    protected $description = 'Apply the catalog Food category cut-out images to existing Food categories (never replacing admin uploads)';

    private const IMAGE_EXTENSIONS = ['webp', 'png'];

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
        $zoneDirectory = preg_replace('/[^A-Za-z0-9_-]+/', '-', $zone->code);
        $dryRun = (bool) $this->option('dry-run');

        $rows = [];
        $stats = ['updated' => 0, 'unchanged' => 0, 'kept' => 0, 'missing' => 0];

        foreach ($catalog['food_categories'] ?? [] as $entry) {
            $name = trim((string) ($entry['name'] ?? ''));
            $slug = trim((string) ($entry['slug'] ?? '')) ?: Str::slug($name);
            if ($name === '') {
                continue;
            }

            $category = Category::where('type', 'food')
                ->where(fn ($query) => $query->where('slug', $slug)->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)]))
                ->orderByRaw('parent_id IS NULL DESC')
                ->orderByRaw('slug = ? DESC', [$slug])
                ->first();

            if (! $category) {
                $stats['missing']++;
                $rows[] = [$name, 'no such Food category: skipped'];

                continue;
            }

            $image = $this->storeImage((string) ($entry['image'] ?? ''), $imagesDirectory, $zoneDirectory, $dryRun);
            if ($image === null) {
                $stats['missing']++;
                $rows[] = [$name, 'image file not found: skipped'];

                continue;
            }

            $current = $category->getRawOriginal('image');

            if ($current === $image) {
                $stats['unchanged']++;

                continue;
            }

            if (! DemoCategoryImage::isReplaceable($current)) {
                $stats['kept']++;
                $rows[] = [$name, 'admin image kept'];

                continue;
            }

            $stats['updated']++;
            $rows[] = [$name, $image];

            if (! $dryRun) {
                $category->forceFill(['image' => $image])->save();
            }
        }

        if ($rows !== []) {
            $this->table(['Category', $dryRun ? 'Would change' : 'Result'], $rows);
        }

        $this->info(sprintf(
            '%d categor%s %s, %d already up to date, %d admin image(s) kept, %d skipped.',
            $stats['updated'],
            $stats['updated'] === 1 ? 'y' : 'ies',
            $dryRun ? 'would change' : 'updated',
            $stats['unchanged'],
            $stats['kept'],
            $stats['missing'],
        ));

        return self::SUCCESS;
    }

    /**
     * Copy a catalog image to `demo/<zone>/<path>` on the public disk (only
     * when its contents changed) and return its stored path, or null when
     * the source file is not available.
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
