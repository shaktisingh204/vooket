<?php

namespace App\Services;

use App\Models\Restaurant;
use App\Models\Store;
use Carbon\CarbonInterface;
use Illuminate\Validation\Validator;

/**
 * Per-weekday operating hours for any outlet (restaurant or grocery / dark
 * store), stored on the outlet's `opening_hours` JSON column as
 * `[{day: 0-6, open: 'HH:MM', close: 'HH:MM', closed: bool}]` where day 0 is
 * Sunday (Carbon dayOfWeek). Closing earlier than opening is an overnight window.
 */
class WeeklyOperatingHours
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'hours' => 'required|array|min:1|max:7',
            'hours.*.day' => 'required|integer|between:0,6|distinct',
            'hours.*.closed' => 'sometimes|boolean',
            'hours.*.open' => 'required_unless:hours.*.closed,true,1|nullable|date_format:H:i',
            'hours.*.close' => 'required_unless:hours.*.closed,true,1|nullable|date_format:H:i',
        ];
    }

    public static function afterValidation(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ((array) ($validator->getData()['hours'] ?? []) as $index => $row) {
                if (! is_array($row) || filter_var($row['closed'] ?? false, FILTER_VALIDATE_BOOL)) {
                    continue;
                }

                if (($row['open'] ?? null) !== null && ($row['open'] ?? null) === ($row['close'] ?? null)) {
                    $validator->errors()->add("hours.{$index}.close", 'Opening and closing times must be different.');
                }
            }
        });
    }

    /**
     * Normalise to a full 7-day list sorted by day; days not sent are closed.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array{day: int, open: string|null, close: string|null, closed: bool}>
     */
    public static function normalizeList(array $rows): array
    {
        $byDay = [];
        foreach ($rows as $row) {
            $closed = filter_var($row['closed'] ?? false, FILTER_VALIDATE_BOOL);
            $byDay[(int) $row['day']] = [
                'day' => (int) $row['day'],
                'open' => $closed ? null : RestaurantOperatingHoursService::normalize($row['open'] ?? null),
                'close' => $closed ? null : RestaurantOperatingHoursService::normalize($row['close'] ?? null),
                'closed' => $closed,
            ];
        }

        $list = [];
        for ($day = 0; $day <= 6; $day++) {
            $list[] = $byDay[$day] ?? ['day' => $day, 'open' => null, 'close' => null, 'closed' => true];
        }

        return $list;
    }

    /**
     * The weekly schedule of an outlet, derived from the legacy single
     * opens_at / closes_at window when no weekly schedule was saved.
     *
     * @return list<array{day: int, open: string|null, close: string|null, closed: bool}>
     */
    public static function forOutlet(Restaurant|Store|null $outlet): array
    {
        $saved = self::extract($outlet?->opening_hours);

        if ($saved !== null) {
            return self::normalizeList($saved);
        }

        $open = RestaurantOperatingHoursService::normalize($outlet?->opens_at) ?? RestaurantOperatingHoursService::DEFAULT_OPENS_AT;
        $close = RestaurantOperatingHoursService::normalize($outlet?->closes_at) ?? RestaurantOperatingHoursService::DEFAULT_CLOSES_AT;

        return array_map(fn (int $day) => ['day' => $day, 'open' => $open, 'close' => $close, 'closed' => false], range(0, 6));
    }

    /**
     * Legacy single-window columns kept in step with the weekly schedule
     * (first open day) for readers that still use them.
     *
     * @param  list<array{day: int, open: string|null, close: string|null, closed: bool}>  $hours
     * @return array<string, string>
     */
    public static function legacyWindow(array $hours): array
    {
        foreach ($hours as $row) {
            if (! $row['closed'] && $row['open'] && $row['close']) {
                return ['opens_at' => $row['open'], 'closes_at' => $row['close']];
            }
        }

        return [];
    }

    /**
     * Outlet attributes for a legacy single-window edit (opens_at / closes_at
     * sent without a weekly schedule).
     *
     * Once a weekly schedule is saved it is what customers are held to, so
     * writing only the legacy columns would be a silent no-op. Instead, when
     * the window actually changes, every open day of the weekly schedule is
     * moved to the new window (all days when none is open) and the legacy
     * columns follow. Re-sending the unchanged window (forms always include
     * it) leaves a per-day schedule untouched.
     *
     * @param  array<string, mixed>  $window  may hold `opens_at` and/or `closes_at`
     * @return array<string, mixed>
     */
    public static function legacyWindowUpdate(Restaurant|Store|null $outlet, array $window): array
    {
        $window = array_intersect_key($window, array_flip(['opens_at', 'closes_at']));

        if ($window === []) {
            return [];
        }

        $saved = self::extract($outlet?->opening_hours);

        if ($saved === null) {
            return $window;
        }

        $currentOpen = RestaurantOperatingHoursService::normalize($outlet?->opens_at);
        $currentClose = RestaurantOperatingHoursService::normalize($outlet?->closes_at);
        $open = array_key_exists('opens_at', $window) && $window['opens_at'] !== null
            ? RestaurantOperatingHoursService::normalize((string) $window['opens_at'])
            : $currentOpen;
        $close = array_key_exists('closes_at', $window) && $window['closes_at'] !== null
            ? RestaurantOperatingHoursService::normalize((string) $window['closes_at'])
            : $currentClose;

        if ($open === null || $close === null || $open === $close
            || ($open === $currentOpen && $close === $currentClose)) {
            return [];
        }

        $hours = self::normalizeList($saved);
        $anyOpen = collect($hours)->contains(fn (array $row) => ! $row['closed']);

        $hours = array_map(fn (array $row) => ($row['closed'] && $anyOpen)
            ? $row
            : ['day' => $row['day'], 'open' => $open, 'close' => $close, 'closed' => false], $hours);

        return ['opening_hours' => $hours, 'opens_at' => $open, 'closes_at' => $close];
    }

    /**
     * The saved weekly schedule rows, accepting both the stored list shape
     * `[{day, open, close, closed}]` and a wrapped `{hours: [...]}` payload.
     * Null when the outlet has no weekly schedule (legacy single window).
     *
     * @return array<int, array<string, mixed>>|null
     */
    public static function extract(mixed $raw): ?array
    {
        if (is_array($raw) && isset($raw['hours']) && is_array($raw['hours'])) {
            $raw = $raw['hours'];
        }

        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $rows = array_values(array_filter(
            $raw,
            fn ($row) => is_array($row) && isset($row['day']) && is_numeric($row['day'])
                && (int) $row['day'] >= 0 && (int) $row['day'] <= 6
        ));

        return $rows === [] ? null : $rows;
    }

    /**
     * Whether the outlet's schedule is open at the given moment (today's
     * window, or yesterday's overnight window spilling past midnight).
     *
     * @param  array<int, array<string, mixed>>  $hours
     */
    public static function isOpenAt(array $hours, ?CarbonInterface $now = null): bool
    {
        $service = app(RestaurantOperatingHoursService::class);
        $local = ($now ?? now())->copy()->setTimezone($service->timezone());
        $minutes = ((int) $local->format('G')) * 60 + (int) $local->format('i');
        $list = self::normalizeList($hours);

        $today = $list[$local->dayOfWeek];
        $yesterday = $list[($local->dayOfWeek + 6) % 7];

        if (! $today['closed'] && $today['open'] && $today['close']) {
            $open = self::minutes($today['open']);
            $close = self::minutes($today['close']);
            if ($open < $close ? ($minutes >= $open && $minutes < $close) : $minutes >= $open) {
                return true;
            }
        }

        if (! $yesterday['closed'] && $yesterday['open'] && $yesterday['close']) {
            $open = self::minutes($yesterday['open']);
            $close = self::minutes($yesterday['close']);
            if ($open > $close && $minutes < $close) {
                return true;
            }
        }

        return false;
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }
}
