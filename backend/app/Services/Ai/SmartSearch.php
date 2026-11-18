<?php

namespace App\Services\Ai;

/**
 * Typo-tolerant, synonym-aware text matching used by catalog search and the
 * AI assistant. Pure PHP (no search engine needed): normalised tokens,
 * a small Indian-grocery/food synonym table, prefix/substring matching,
 * Levenshtein distance and phonetic (metaphone/soundex) equality.
 */
class SmartSearch
{
    /** Bidirectional synonym groups (Hinglish <-> English, common variants). */
    private const SYNONYM_GROUPS = [
        ['curd', 'dahi', 'yogurt', 'yoghurt'],
        ['potato', 'aloo', 'alu'],
        ['onion', 'pyaz', 'pyaaz', 'kanda'],
        ['tomato', 'tamatar'],
        ['milk', 'doodh', 'dudh'],
        ['rice', 'chawal'],
        ['flour', 'atta', 'aata', 'maida'],
        ['cottage', 'paneer'],
        ['egg', 'anda', 'eggs'],
        ['tea', 'chai'],
        ['bread', 'pav', 'bun'],
        ['noodle', 'maggi', 'ramen'],
        ['chips', 'crisps', 'wafers'],
        ['cola', 'coke', 'softdrink', 'soda'],
        ['biryani', 'biriyani', 'biriani'],
        ['chicken', 'murgh', 'murg'],
        ['lentil', 'dal', 'daal'],
        ['chickpea', 'chana', 'chole'],
        ['ginger', 'adrak'],
        ['garlic', 'lahsun', 'lehsun'],
        ['chilli', 'chili', 'mirch'],
        ['coriander', 'dhania', 'cilantro'],
        ['butter', 'makhan'],
        ['ghee', 'clarified'],
        ['oil', 'tel'],
        ['sugar', 'cheeni', 'shakkar'],
        ['salt', 'namak'],
        ['spinach', 'palak'],
        ['cauliflower', 'gobi', 'gobhi'],
        ['pizza', 'pizzas'],
        ['burger', 'burgers'],
        ['dessert', 'sweet', 'mithai'],
        ['icecream', 'ice', 'kulfi'],
        ['vegetable', 'veg', 'sabzi', 'sabji'],
        ['fruit', 'phal'],
        ['banana', 'kela'],
        ['apple', 'seb'],
        ['water', 'pani', 'paani'],
    ];

    /**
     * Query tokens beyond this are ignored: long pasted text would otherwise
     * fan out into hundreds of LIKE clauses and fuzzy comparisons per row.
     */
    public const MAX_QUERY_TOKENS = 8;

    /** Upper bound on SQL LIKE terms (tokens + synonyms) per query. */
    public const MAX_LIKE_TERMS = 24;

    /** @var list<list<string>>|null */
    private static ?array $stemmedGroups = null;

    /** @var array<string, list<string>> */
    private static array $candidateTokenCache = [];

    private const STOPWORDS = ['a', 'an', 'the', 'and', 'or', 'of', 'for', 'with', 'in', 'to', 'some', 'me', 'i', 'want', 'need', 'get', 'buy', 'order', 'please', 'show'];

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /**
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        $tokens = [];

        foreach (explode(' ', self::normalize($text)) as $token) {
            if ($token === '' || in_array($token, self::STOPWORDS, true)) {
                continue;
            }
            $tokens[] = self::stem($token);
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Tokens of a search query, capped at {@see MAX_QUERY_TOKENS}.
     *
     * @return list<string>
     */
    public static function queryTokens(string $query): array
    {
        return array_slice(self::tokens($query), 0, self::MAX_QUERY_TOKENS);
    }

    public static function stem(string $token): string
    {
        $len = mb_strlen($token);

        if ($len > 4 && str_ends_with($token, 'ies')) {
            return mb_substr($token, 0, -3).'y';
        }
        if ($len > 4 && (str_ends_with($token, 'oes') || str_ends_with($token, 'ches') || str_ends_with($token, 'shes'))) {
            return mb_substr($token, 0, -2);
        }
        if ($len > 3 && str_ends_with($token, 's') && ! str_ends_with($token, 'ss')) {
            return mb_substr($token, 0, -1);
        }

        return $token;
    }

    /**
     * Synonyms for a single (stemmed) token, including itself.
     *
     * @return list<string>
     */
    public static function synonyms(string $token): array
    {
        $out = [$token];

        self::$stemmedGroups ??= array_map(
            fn (array $group) => array_map([self::class, 'stem'], $group),
            self::SYNONYM_GROUPS,
        );

        foreach (self::$stemmedGroups as $stemmed) {
            if (in_array($token, $stemmed, true)) {
                $out = array_merge($out, $stemmed);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * SQL LIKE terms for a query: tokens plus their synonyms.
     *
     * @return list<string>
     */
    public static function likeTerms(string $query): array
    {
        $terms = [];

        foreach (self::queryTokens($query) as $token) {
            foreach (self::synonyms($token) as $syn) {
                if (mb_strlen($syn) >= 2) {
                    $terms[] = $syn;
                }
            }
        }

        return array_slice(array_values(array_unique($terms)), 0, self::MAX_LIKE_TERMS);
    }

    /**
     * Relevance of a candidate text for a query, 0..1.
     */
    public static function score(string $query, string $candidate): float
    {
        return self::scorePrepared(self::prepare($query), $candidate);
    }

    /**
     * Query-side work (tokens, synonyms, normalised phrase) done once so a
     * ranking pass does not redo it for every candidate.
     *
     * @return array{tokens: list<array{0: string, 1: list<string>}>, phrase: string}
     */
    public static function prepare(string $query): array
    {
        return [
            'tokens' => array_map(fn (string $t) => [$t, self::synonyms($t)], self::queryTokens($query)),
            'phrase' => self::normalize($query),
        ];
    }

    /**
     * @param  array{tokens: list<array{0: string, 1: list<string>}>, phrase: string}  $prepared
     */
    public static function scorePrepared(array $prepared, string $candidate): float
    {
        $queryTokens = $prepared['tokens'];
        $candidateTokens = self::candidateTokens($candidate);

        if (! $queryTokens || ! $candidateTokens) {
            return 0.0;
        }

        $total = 0.0;

        foreach ($queryTokens as [$qt, $variants]) {
            $best = 0.0;
            foreach ($variants as $variant) {
                foreach ($candidateTokens as $ct) {
                    $best = max($best, self::tokenScore($variant, $ct) * ($variant === $qt ? 1.0 : 0.95));
                    if ($best >= 1.0) {
                        break 2;
                    }
                }
            }
            $total += $best;
        }

        $score = $total / count($queryTokens);

        // Whole-phrase containment is a strong signal.
        if ($prepared['phrase'] !== '' && str_contains(self::normalize($candidate), $prepared['phrase'])) {
            $score = max($score, 0.98);
        }

        return round($score, 4);
    }

    /**
     * Candidate tokens, memoised per text (catalog names repeat across the
     * passes of one request, e.g. one recipe ranks every ingredient against
     * the same product pool).
     *
     * @return list<string>
     */
    private static function candidateTokens(string $candidate): array
    {
        if (isset(self::$candidateTokenCache[$candidate])) {
            return self::$candidateTokenCache[$candidate];
        }

        if (count(self::$candidateTokenCache) >= 5000) {
            self::$candidateTokenCache = [];
        }

        return self::$candidateTokenCache[$candidate] = self::tokens($candidate);
    }

    public static function tokenScore(string $q, string $c): float
    {
        if ($q === $c) {
            return 1.0;
        }

        $ql = mb_strlen($q);
        $cl = mb_strlen($c);

        if ($ql >= 3 && str_starts_with($c, $q)) {
            return 0.9;
        }
        if ($ql >= 4 && str_contains($c, $q)) {
            return 0.8;
        }

        if ($ql >= 4 && $cl >= 3) {
            $distance = levenshtein($q, $c);
            $allowed = $ql >= 7 ? 2 : 1;
            if ($distance <= $allowed) {
                return 0.75;
            }
            // Prefix typo: "chiken" vs "chickenwings".
            if ($cl > $ql && levenshtein($q, mb_substr($c, 0, $ql)) <= 1) {
                return 0.65;
            }
        }

        if ($ql >= 4 && $cl >= 4 && metaphone($q) !== '' && metaphone($q) === metaphone($c)) {
            return 0.7;
        }
        if ($ql >= 4 && $cl >= 4 && soundex($q) === soundex($c) && abs($ql - $cl) <= 2) {
            return 0.6;
        }

        return 0.0;
    }

    /**
     * Rank items by relevance, dropping those below the threshold.
     *
     * @template T
     *
     * @param  iterable<T>  $items
     * @param  callable(T): string  $text
     * @return list<T>
     */
    public static function rank(string $query, iterable $items, callable $text, float $threshold = 0.6): array
    {
        $scored = [];
        $prepared = self::prepare($query);

        foreach ($items as $item) {
            $score = self::scorePrepared($prepared, $text($item));
            if ($score >= $threshold) {
                $scored[] = [$score, $item];
            }
        }

        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);

        return array_map(fn ($pair) => $pair[1], $scored);
    }
}
