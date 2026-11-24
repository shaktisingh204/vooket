<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Support\MealTimes;
use Illuminate\Console\Command;

/**
 * Store the meals (breakfast, lunch, snacks, dinner) each food dish fits,
 * inferred from its name and category, so the time-of-day rail filters on
 * the `meal_times` column instead of scanning dish names.
 *
 * Tags a vendor or admin chose are never touched. Safe to re-run: a dish
 * whose inferred tags are already stored is left as it is.
 */
class InferProductMealTimes extends Command
{
    protected $signature = 'products:infer-meal-times
                            {--only-empty : Only dishes that have no meal tags yet}
                            {--dry-run : Show what would change without saving}';

    protected $description = 'Infer and store breakfast / lunch / snacks / dinner tags for food dishes from their names.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $onlyEmpty = (bool) $this->option('only-empty');

        $scanned = 0;
        $changed = 0;
        $untagged = 0;
        $sample = [];

        Product::query()
            ->where('type', 'food')
            ->when($onlyEmpty, fn ($q) => $q->where(fn ($q) => $q->whereNull('meal_times')->orWhereJsonLength('meal_times', 0)))
            ->when(! $onlyEmpty, fn ($q) => $q->where(fn ($q) => $q->whereNull('meal_times')->orWhereJsonLength('meal_times', 0)->orWhere('meal_times_inferred', true)))
            ->with('category:id,name')
            ->select(['id', 'name', 'category_id', 'meal_times', 'meal_times_inferred'])
            ->chunkById(200, function ($products) use ($dryRun, &$scanned, &$changed, &$untagged, &$sample) {
                foreach ($products as $product) {
                    $scanned++;
                    $tags = MealTimes::infer((string) $product->name, $product->category?->name);
                    $stored = $tags === [] ? null : $tags;

                    if ($stored === null) {
                        $untagged++;
                    }

                    if ($product->meal_times === $stored && $product->meal_times_inferred) {
                        continue;
                    }

                    $changed++;
                    if (count($sample) < 25) {
                        $sample[] = [$product->id, mb_strimwidth((string) $product->name, 0, 40, '...'), $stored ? implode(', ', $stored) : '(none)'];
                    }

                    if (! $dryRun) {
                        Product::query()->whereKey($product->id)->toBase()->update([
                            'meal_times' => $stored === null ? null : json_encode($stored),
                            'meal_times_inferred' => true,
                        ]);
                    }
                }
            });

        if ($sample !== []) {
            $this->table(['Product', 'Name', 'Meals'], $sample);
        }

        $this->info(sprintf(
            'Scanned %d dish(es); %d %s; %d matched no meal keyword and stay out of the time-of-day rail until tagged.',
            $scanned,
            $changed,
            $dryRun ? 'would change' : 'updated',
            $untagged,
        ));

        return self::SUCCESS;
    }
}
