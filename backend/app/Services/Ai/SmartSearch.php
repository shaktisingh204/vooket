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

        foreach (self::SYNONYM_GROUPS as $group) {
            $stemmed = array_map([self::class, 'stem'], $group);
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

        foreach (self::tokens($query) as $token) {
            foreach (self::synonyms($token) as $syn) {
                if (mb_strlen($syn) >= 2) {
                    $terms[] = $syn;
                }
            }
        }

        return array_values(array_unique($terms));
    }

    /**
     * Relevance of a candidate text for a query, 0..1.
     */
    public static function score(string $query, string $candidate): float
    {
        $queryTokens = self::tokens($query);
        $candidateTokens = self::tokens($candidate);

        if (! $queryTokens || ! $candidateTokens) {
            return 0.0;
        }

        $total = 0.0;

        foreach ($queryTokens as $qt) {
            $best = 0.0;
            foreach (self::synonyms($qt) as $variant) {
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
        if (str_contains(self::normalize($candidate), self::normalize($query))) {
            $score = max($score, 0.98);
        }

        return round($score, 4);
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

        foreach ($items as $item) {
            $score = self::score($query, $text($item));
            if ($score >= $threshold) {
                $scored[] = [$score, $item];
            }
        }

        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);

        return array_map(fn ($pair) => $pair[1], $scored);
    }
}
