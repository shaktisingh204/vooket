<?php

namespace App\Support;

use App\Models\AppSetting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Meal periods of the day (breakfast, lunch, evening snacks, dinner): the
 * admin-configurable time windows that decide which one is "now", the
 * customer-facing labels, and the dish-name keywords used to tag a dish with
 * the meals it fits when its vendor has not tagged it.
 *
 * Windows are stored in the `meal_time_windows` app setting as
 * {"breakfast": {"start": "05:00", "end": "11:00"}, ...} in the platform
 * timezone (`services.ai.timezone`, Asia/Kolkata). A window whose end is
 * before its start wraps past midnight (dinner 19:00-05:00).
 */
final class MealTimes
{
    public const SETTING_KEY = 'meal_time_windows';

    public const PERIODS = ['breakfast', 'lunch', 'snacks', 'dinner'];

    public const DEFAULT_WINDOWS = [
        'breakfast' => ['start' => '05:00', 'end' => '11:00'],
        'lunch' => ['start' => '11:00', 'end' => '16:00'],
        'snacks' => ['start' => '16:00', 'end' => '19:00'],
        'dinner' => ['start' => '19:00', 'end' => '05:00'],
    ];

    /** Short name shown on chips and cards. */
    public const NAMES = [
        'breakfast' => 'Breakfast',
        'lunch' => 'Lunch',
        'snacks' => 'Evening snacks',
        'dinner' => 'Dinner',
    ];

    /** Rail subtitle while the picks match the current meal. */
    public const LABELS = [
        'breakfast' => 'Breakfast picks for right now',
        'lunch' => 'Lunch picks for right now',
        'snacks' => 'Evening snack picks',
        'dinner' => 'Dinner picks for right now',
    ];

    /** Title of the "Suggested for you" meal card. */
    public const CARD_TITLES = [
        'breakfast' => 'Breakfast time',
        'lunch' => 'Lunch time',
        'snacks' => 'Evening snack time',
        'dinner' => 'Dinner time',
    ];

    /** Label used when too few dishes fit the meal and popular dishes are shown. */
    public const FALLBACK_LABEL = 'Popular near you';

    /**
     * Dish-name keywords per meal, including Odia and other Indian dishes.
     * Matched as whole words (a trailing "s"/"es" plural is allowed), so
     * "tea" never matches "steak" and "roll" never matches "scroll".
     */
    public const KEYWORDS = [
        'breakfast' => [
            'breakfast', 'tiffin', 'idli', 'dosa', 'uttapam', 'upma', 'poha', 'pongal', 'pesarattu', 'poori', 'puri',
            'paratha', 'parantha', 'bara', 'vada', 'dahibara', 'ghuguni', 'chuda', 'pitha', 'chakuli', 'bread omelette',
            'omelette', 'omelet', 'toast', 'aloo paratha', 'chole bhature', 'kachori', 'tea', 'chai', 'coffee',
        ],
        'lunch' => [
            'lunch', 'thali', 'dalma', 'pakhala', 'rice', 'dal', 'daal', 'machha jhola', 'jhola', 'curry', 'biryani',
            'biriyani', 'meal', 'meals', 'combo', 'pulao', 'khichdi', 'rajma', 'chole', 'sambar', 'santula', 'besara',
            'kassa', 'kosha',
        ],
        'snacks' => [
            'snack', 'samosa', 'singada', 'aloo chop', 'chop', 'pakora', 'pakoda', 'piaji', 'bhaji', 'chaat', 'gupchup',
            'pani puri', 'golgappa', 'dahibara', 'momo', 'roll', 'tea', 'chai', 'coffee', 'shake', 'milkshake', 'lassi',
            'rasagola', 'rasgulla', 'chhena poda', 'chhena jhili', 'rasabali', 'fries', 'burger', 'sandwich', 'cutlet',
            'nuggets', 'puff', 'pastry', 'nimki', 'mixture', 'kachori', 'corn', 'manchurian', 'chilli potato',
        ],
        'dinner' => [
            'dinner', 'biryani', 'biriyani', 'roti', 'naan', 'kulcha', 'paneer', 'chicken', 'mutton', 'fish', 'prawn',
            'chingudi', 'kassa', 'kosha', 'tikka', 'kebab', 'kabab', 'tandoori', 'noodle', 'noodles', 'chowmein',
            'fried rice', 'pizza', 'pasta', 'korma', 'rezala', 'rogan josh', 'butter masala', 'dal makhani', 'kofta',
            'soup', 'chilli chicken',
        ],
    ];

    /** Category names that on their own say which meal a dish is for. */
    private const CATEGORY_KEYWORDS = [
        'breakfast' => ['breakfast', 'tiffin', 'idli', 'dosa'],
        'lunch' => ['lunch', 'thali', 'meals'],
        'snacks' => ['snack', 'snacks', 'street food', 'chaat'],
        'dinner' => ['dinner'],
    ];

    public static function timezone(): string
    {
        return (string) config('services.ai.timezone', 'Asia/Kolkata');
    }

    /**
     * The configured windows, falling back to the defaults when the setting
     * is missing or invalid.
     *
     * @return array<string, array{start: string, end: string}>
     */
    public static function windows(): array
    {
        $raw = AppSetting::query()->where('key', self::SETTING_KEY)->value('value');

        if ($raw === null || $raw === '') {
            return self::DEFAULT_WINDOWS;
        }

        [$windows, $errors] = self::parseWindows($raw);

        return $errors === [] && $windows !== null ? $windows : self::DEFAULT_WINDOWS;
    }

    /**
     * Validate and normalise a windows value (JSON string or array).
     *
     * @return array{0: array<string, array{start: string, end: string}>|null, 1: list<string>}
     */
    public static function parseWindows(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            return [null, ['Meal windows must be an object with breakfast, lunch, snacks and dinner.']];
        }

        $errors = [];
        $windows = [];

        foreach (self::PERIODS as $period) {
            $window = $value[$period] ?? null;
            $name = self::NAMES[$period];

            if (! is_array($window)) {
                $errors[] = "{$name}: start and end times are required.";

                continue;
            }

            $start = self::normaliseTime($window['start'] ?? null);
            $end = self::normaliseTime($window['end'] ?? null);

            if ($start === null || $end === null) {
                $errors[] = "{$name}: use 24-hour HH:MM times, e.g. 05:00.";

                continue;
            }

            if ($start === $end) {
                $errors[] = "{$name}: start and end must differ.";

                continue;
            }

            $windows[$period] = ['start' => $start, 'end' => $end];
        }

        if ($errors !== []) {
            return [null, $errors];
        }

        // No minute of the day may belong to two meals.
        $owner = [];
        foreach ($windows as $period => $window) {
            foreach (self::minutesOf($window) as $minute) {
                if (isset($owner[$minute])) {
                    $errors[] = self::NAMES[$owner[$minute]].' and '.self::NAMES[$period].' overlap at '.self::formatMinute($minute).'.';

                    return [null, $errors];
                }
                $owner[$minute] = $period;
            }
        }

        return [$windows, []];
    }

    /**
     * The meal period at the given moment (default: now) in the platform
     * timezone. A minute outside every window (a gap the admin left) belongs
     * to the meal whose window started most recently.
     *
     * @param  array<string, array{start: string, end: string}>|null  $windows
     */
    public static function periodAt(?CarbonInterface $at = null, ?array $windows = null): string
    {
        $windows ??= self::windows();
        $minute = self::minuteOfDay($at);

        foreach ($windows as $period => $window) {
            if (self::contains($window, $minute)) {
                return $period;
            }
        }

        $best = 'dinner';
        $bestAgo = PHP_INT_MAX;
        foreach ($windows as $period => $window) {
            $ago = ($minute - self::toMinutes($window['start']) + 1440) % 1440;
            if ($ago < $bestAgo) {
                $bestAgo = $ago;
                $best = $period;
            }
        }

        return $best;
    }

    /**
     * When the meal period in force at $at changes next.
     *
     * @param  array<string, array{start: string, end: string}>|null  $windows
     */
    public static function periodEndsAt(?CarbonInterface $at = null, ?array $windows = null): Carbon
    {
        $windows ??= self::windows();
        $at = Carbon::instance($at ?? now())->setTimezone(self::timezone())->startOfMinute();
        $current = self::periodAt($at, $windows);
        $minute = self::minuteOfDay($at);

        $deltas = [];
        foreach ($windows as $window) {
            foreach ([$window['start'], $window['end']] as $boundary) {
                $delta = (self::toMinutes($boundary) - $minute + 1440) % 1440;
                $deltas[] = $delta === 0 ? 1440 : $delta;
            }
        }
        sort($deltas);

        foreach (array_unique($deltas) as $delta) {
            $candidate = $at->copy()->addMinutes($delta);
            if (self::periodAt($candidate, $windows) !== $current) {
                return $candidate;
            }
        }

        return $at->copy()->addDay();
    }

    /**
     * Meals a dish fits, inferred from its name (and, for explicit meal
     * categories such as "Breakfast" or "Street Food", its category).
     *
     * @return list<string>
     */
    public static function infer(string $name, ?string $category = null): array
    {
        $text = self::normaliseText($name);
        $categoryText = $category !== null ? self::normaliseText($category) : '';
        $found = [];

        foreach (self::PERIODS as $period) {
            foreach (self::KEYWORDS[$period] as $word) {
                if (self::hasWord($text, $word)) {
                    $found[] = $period;

                    continue 2;
                }
            }

            if ($categoryText !== '') {
                foreach (self::CATEGORY_KEYWORDS[$period] as $word) {
                    if (self::hasWord($categoryText, $word)) {
                        $found[] = $period;

                        continue 2;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Clean a submitted tag list: known periods only, unique, in day order.
     *
     * @return list<string>
     */
    public static function normaliseTags(mixed $tags): array
    {
        if (! is_array($tags)) {
            return [];
        }

        $tags = array_map(fn ($tag) => is_string($tag) ? strtolower(trim($tag)) : null, $tags);

        return array_values(array_filter(self::PERIODS, fn (string $period) => in_array($period, $tags, true)));
    }

    /** "Popular for lunch" style reason for a same-meal top-up pick. */
    public static function popularReason(string $period): string
    {
        return 'Popular for '.strtolower(self::NAMES[$period] ?? $period);
    }

    private static function normaliseText(string $text): string
    {
        $text = mb_strtolower($text);
        $text = (string) preg_replace('/[^a-z0-9]+/u', ' ', $text);

        return ' '.trim((string) preg_replace('/\s+/', ' ', $text)).' ';
    }

    private static function hasWord(string $text, string $word): bool
    {
        return preg_match('/(?<![a-z])'.preg_quote($word, '/').'(?:s|es)?(?![a-z])/', $text) === 1;
    }

    private static function normaliseTime(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($value), $m) !== 1) {
            return null;
        }

        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    private static function toMinutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }

    private static function formatMinute(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }

    private static function minuteOfDay(?CarbonInterface $at): int
    {
        $local = Carbon::instance($at ?? now())->setTimezone(self::timezone());

        return (int) $local->format('G') * 60 + (int) $local->format('i');
    }

    /**
     * @param  array{start: string, end: string}  $window
     */
    private static function contains(array $window, int $minute): bool
    {
        $start = self::toMinutes($window['start']);
        $end = self::toMinutes($window['end']);

        return $start < $end
            ? $minute >= $start && $minute < $end
            : $minute >= $start || $minute < $end;
    }

    /**
     * @param  array{start: string, end: string}  $window
     * @return iterable<int>
     */
    private static function minutesOf(array $window): iterable
    {
        $start = self::toMinutes($window['start']);
        $end = self::toMinutes($window['end']);
        $length = ($end - $start + 1440) % 1440;

        for ($i = 0; $i < $length; $i++) {
            yield ($start + $i) % 1440;
        }
    }
}
