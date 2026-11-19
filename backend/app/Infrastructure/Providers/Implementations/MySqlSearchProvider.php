<?php

namespace App\Infrastructure\Providers\Implementations;

use App\Infrastructure\Interfaces\SearchProviderInterface;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Services\Ai\SmartSearch;
use App\Services\OrderRulesService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class MySqlSearchProvider implements SearchProviderInterface
{
    /** Rows the typo-tolerant fallback scores per entity type. */
    private const FUZZY_POOL = 300;

    /** Queries longer than this skip the fuzzy fallback: typo rescue rarely helps them. */
    private const FUZZY_MAX_TOKENS = 4;

    private const FUZZY_MAX_CHARS = 40;

    /**
     * Typo-tolerant, synonym-aware catalog search over customer-visible rows.
     *
     * SQL LIKE over normalised tokens + synonyms narrows the candidates, then
     * {@see SmartSearch} ranks them. When that finds too little (typos such as
     * "panner" or "biriyani"), a bounded fuzzy pass scores recent catalog rows.
     * Only id + the ranked text columns are read while ranking; the final page
     * is hydrated (with its eager loads) afterwards.
     */
    public function search(string $query, array $options = []): array
    {
        $type = $options['type'] ?? 'all';
        $results = [];
        $terms = SmartSearch::likeTerms($query) ?: [SmartSearch::normalize($query)];
        $approvedVendor = OrderRulesService::approvedVendor();

        // Optional Food serviceability rule (zone + search radius) applied to
        // the restaurant query *before* ranking, so the ranked page is drawn
        // from outlets that can deliver to the customer instead of being
        // filled by out-of-zone matches and then emptied by a post-filter.
        $restaurantScope = $options['restaurant_scope'] ?? null;
        $scopeRestaurants = function (Builder $restaurants) use ($restaurantScope, $approvedVendor): Builder {
            $restaurants->where('restaurants.is_open', true)->whereHas('vendor', $approvedVendor);
            if (is_callable($restaurantScope)) {
                $restaurantScope($restaurants);
            }

            return $restaurants;
        };

        if ($type === 'all' || $type === 'food') {
            $results['food'] = $this->rankedSearch(
                $scopeRestaurants(Restaurant::query()),
                $query,
                $terms,
                ['name', 'cuisine_type'],
                fn ($r) => trim($r->name.' '.$r->cuisine_type),
            );

            // Dishes: active, available food items sold by an open restaurant
            // of an approved vendor that owns that restaurant (same rule as the
            // menu and the food product detail endpoint).
            $results['dishes'] = $this->rankedSearch(
                Product::query()
                    ->where('products.type', 'food')
                    ->where('products.is_active', true)
                    ->where('products.is_available', true)
                    ->whereNotNull('products.restaurant_id')
                    ->whereHas('vendor', $approvedVendor)
                    ->whereHas('restaurant', fn (Builder $r) => $scopeRestaurants(
                        $r->whereColumn('restaurants.vendor_id', 'products.vendor_id')
                    )),
                $query,
                $terms,
                ['name'],
                fn ($p) => (string) $p->name,
                30,
                fn (Builder $q) => $q->withOptionGroups()->with([
                    'restaurant.vendor:id,logo,cover_image,zone_id',
                ]),
            );
        }

        if ($type === 'all' || $type === 'grocery') {
            $results['grocery'] = $this->rankedSearch(
                Store::query()->where('stores.is_open', true)->whereHas('vendor', $approvedVendor),
                $query,
                $terms,
                ['name'],
                fn ($s) => (string) $s->name,
            );
            $results['products'] = $this->rankedSearch(
                Product::query()
                    ->where('products.is_active', true)
                    ->where('products.is_available', true)
                    ->whereHas('vendor', $approvedVendor)
                    ->where(fn ($q) => $q->whereNull('restaurant_id')->orWhereHas('restaurant', fn ($r) => $r->where('is_open', true)))
                    ->where(fn ($q) => $q->whereNull('store_id')->orWhereHas('store', fn ($st) => $st->where('is_open', true))),
                $query,
                $terms,
                ['name'],
                fn ($p) => (string) $p->name,
                20,
                fn (Builder $q) => $q->with('variationOptions.values'),
            );
        }

        return $results;
    }

    /**
     * @param  list<string>  $terms
     * @param  list<string>  $columns
     * @param  (callable(Builder): mixed)|null  $hydrate  eager loads for the final page only
     */
    private function rankedSearch(Builder $base, string $query, array $terms, array $columns, callable $text, int $limit = 20, ?callable $hydrate = null): Collection
    {
        $raw = mb_substr(trim($query), 0, 100);
        $table = $base->getModel()->getTable();
        $select = array_merge(["{$table}.id"], array_map(fn ($c) => "{$table}.{$c}", $columns));

        $candidates = (clone $base)
            ->select($select)
            ->where(function (Builder $q) use ($terms, $columns, $raw) {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'like', '%'.$raw.'%');
                    foreach ($terms as $term) {
                        $q->orWhere($column, 'like', '%'.$term.'%');
                    }
                }
            })
            ->limit(200)
            ->get();

        $ranked = SmartSearch::rank($query, $candidates, $text, 0.5);

        $normalized = SmartSearch::normalize($query);
        $fuzzyWorthIt = count(SmartSearch::tokens($query)) <= self::FUZZY_MAX_TOKENS
            && mb_strlen($normalized) <= self::FUZZY_MAX_CHARS;

        if (count($ranked) < 5 && $fuzzyWorthIt) {
            $seen = collect($ranked)->pluck('id')->all();
            $fuzzy = (clone $base)
                ->select($select)
                ->whereNotIn("{$table}.id", $seen ?: [0])
                ->latest("{$table}.id")
                ->limit(self::FUZZY_POOL)
                ->get();
            $ranked = array_merge($ranked, SmartSearch::rank($query, $fuzzy, $text, 0.6));
        }

        $ids = collect(array_slice($ranked, 0, $limit))->pluck('id')->all();

        if (! $ids) {
            return collect();
        }

        $final = (clone $base)->whereIn("{$table}.id", $ids);
        if ($hydrate) {
            $hydrate($final);
        }
        $rows = $final->get()->keyBy('id');

        return collect($ids)->map(fn ($id) => $rows->get($id))->filter()->values();
    }

    public function index(string $model, array $data): bool
    {
        Log::info('[SEARCH] index', ['model' => $model]);

        return true;
    }

    public function updateIndex(string $model, string $id, array $data): bool
    {
        Log::info('[SEARCH] update', ['model' => $model, 'id' => $id]);

        return true;
    }

    public function deleteIndex(string $model, string $id): bool
    {
        Log::info('[SEARCH] delete', ['model' => $model, 'id' => $id]);

        return true;
    }

    public function reindex(string $model): bool
    {
        Log::info('[SEARCH] reindex', ['model' => $model]);

        return true;
    }
}
