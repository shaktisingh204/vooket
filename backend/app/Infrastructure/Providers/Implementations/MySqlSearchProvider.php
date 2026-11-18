<?php

namespace App\Infrastructure\Providers\Implementations;

use App\Infrastructure\Interfaces\SearchProviderInterface;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Services\Ai\SmartSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class MySqlSearchProvider implements SearchProviderInterface
{
    /**
     * Typo-tolerant, synonym-aware catalog search.
     *
     * SQL LIKE over normalised tokens + synonyms narrows the candidates, then
     * {@see SmartSearch} ranks them. When that finds too little (typos such as
     * "panner" or "biriyani"), a bounded fuzzy pass scores recent catalog rows.
     */
    public function search(string $query, array $options = []): array
    {
        $type = $options['type'] ?? 'all';
        $results = [];
        $terms = SmartSearch::likeTerms($query) ?: [SmartSearch::normalize($query)];

        if ($type === 'all' || $type === 'food') {
            $results['food'] = $this->rankedSearch(
                Restaurant::query(),
                $query,
                $terms,
                ['name', 'cuisine_type'],
                fn (Restaurant $r) => trim($r->name.' '.$r->cuisine_type),
            );
        }

        if ($type === 'all' || $type === 'grocery') {
            $results['grocery'] = $this->rankedSearch(
                Store::query(),
                $query,
                $terms,
                ['name'],
                fn (Store $s) => (string) $s->name,
            );
            $results['products'] = $this->rankedSearch(
                Product::query()->with('variationOptions.values'),
                $query,
                $terms,
                ['name'],
                fn (Product $p) => (string) $p->name,
            );
        }

        return $results;
    }

    /**
     * @param  list<string>  $terms
     * @param  list<string>  $columns
     */
    private function rankedSearch(Builder $base, string $query, array $terms, array $columns, callable $text, int $limit = 20): Collection
    {
        $raw = trim($query);

        $candidates = (clone $base)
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

        if (count($ranked) < 5) {
            $seen = collect($ranked)->pluck('id')->all();
            $fuzzy = (clone $base)
                ->whereNotIn('id', $seen ?: [0])
                ->latest('id')
                ->limit(1500)
                ->get();
            $ranked = array_merge($ranked, SmartSearch::rank($query, $fuzzy, $text, 0.6));
        }

        return collect(array_slice($ranked, 0, $limit))->values();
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
