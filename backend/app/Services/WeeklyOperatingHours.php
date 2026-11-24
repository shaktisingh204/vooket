<?php

namespace App\Services;

use App\Models\Restaurant;
use App\Models\Store;
use Carbon\CarbonInterface;
use Illuminate\Validation\Validator;

/**
 * Per-weekday operating hours for any outlet (restaurant or grocery / dark
 * store), stored on the outlet's `opening_hours` JSON column as
 * `[{day: 0-6, closed: bool, slots: [{open: 'HH:MM', close: 'HH:MM'}], open, close}]`
 * where day 0 is Sunday (Carbon dayOfWeek).
 *
 * A day has up to three time slots (split shifts, e.g. 11:00-15:00 and
 * 18:00-23:00) or is a holiday (`closed`: shut all day). Closing earlier than
 * opening is an overnight slot. `open` / `close` mirror the first slot so
 * readers that only know a single window keep working, and rows saved before
 * slots existed (only `open` / `close`) are read as a single slot.
 */
class WeeklyOperatingHours
{
    /** Most time slots a single day can have. */
    public const MAX_SLOTS_PER_DAY = 3;

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'hours' => 'required|array|min:1|max:7',
            'hours.*.day' => 'required|integer|between:0,6|distinct',
            'hours.*.closed' => 'sometimes|boolean',
            'hours.*.open' => 'nullable|date_format:H:i',
            'hours.*.close' => 'nullable|date_format:H:i',
            'hours.*.slots' => 'sometimes|nullable|array|max:'.self::MAX_SLOTS_PER_DAY,
            'hours.*.slots.*.open' => 'required|date_format:H:i',
            'hours.*.slots.*.close' => 'required|date_format:H:i',
        ];
    }

    /**
     * Cross-field checks for every open day: it needs at least one slot (or
     * the legacy open / close pair), each slot must open and close at
     * different times, and the slots of one day must not overlap.
     */
    public static function afterValidation(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ((array) ($validator->getData()['hours'] ?? []) as $index => $row) {
                if (! is_array($row) || filter_var($row['closed'] ?? false, FILTER_VALIDATE_BOOL)) {
                    continue;
                }

                $usesSlots = is_array($row['slots'] ?? null) && $row['slots'] !== [];

                if (! $usesSlots) {
                    if (($row['open'] ?? null) === null || ($row['close'] ?? null) === null) {
                        $missing = ($row['open'] ?? null) === null ? 'open' : 'close';
                        $validator->errors()->add("hours.{$index}.{$missing}", 'Add an opening and closing time, or mark the day as a holiday.');
                    } elseif ($row['open'] === $row['close']) {
                        $validator->errors()->add("hours.{$index}.close", 'Opening and closing times must be different.');
                    }

                    continue;
                }

                $slots = array_values($row['slots']);
                foreach ($slots as $slotIndex => $slot) {
                    if (($slot['open'] ?? null) === ($slot['close'] ?? null)) {
                        $validator->errors()->add("hours.{$index}.slots.{$slotIndex}.close", 'Opening and closing times must be different.');

                        continue 2;
                    }
                }

                if (self::slotsOverlap($slots)) {
                    $validator->errors()->add("hours.{$index}.slots", 'The time slots of a day must not overlap.');
                }
            }
        });
    }

    /**
     * Normalise to a full 7-day list sorted by day; days not sent are closed.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array{day: int, open: string|null, close: string|null, closed: bool, slots: list<array{open: string, close: string}>}>
     */
    public static function normalizeList(array $rows): array
    {
        $byDay = [];
        foreach ($rows as $row) {
            $byDay[(int) $row['day']] = self::row((int) $row['day'], self::slotsOf($row));
        }

        $list = [];
        for ($day = 0; $day <= 6; $day++) {
            $list[] = $byDay[$day] ?? self::row($day, []);
        }

        return $list;
    }

    /**
     * The usable time slots of one stored or submitted day row, sorted by
     * opening time: its `slots` list when present, otherwise the legacy
     * `open` / `close` pair. Empty for a holiday.
     *
     * @param  array<string, mixed>  $row
     * @return list<array{open: string, close: string}>
     */
    public static function slotsOf(array $row): array
    {
        if (filter_var($row['closed'] ?? false, FILTER_VALIDATE_BOOL)) {
            return [];
        }

        $raw = is_array($row['slots'] ?? null) && $row['slots'] !== []
            ? $row['slots']
            : [['open' => $row['open'] ?? null, 'close' => $row['close'] ?? null]];

        $slots = [];
        foreach ($raw as $slot) {
            if (! is_array($slot)) {
                continue;
            }

            $open = RestaurantOperatingHoursService::normalize(isset($slot['open']) ? (string) $slot['open'] : null);
            $close = RestaurantOperatingHoursService::normalize(isset($slot['close']) ? (string) $slot['close'] : null);

            if ($open !== null && $close !== null) {
                $slots[] = ['open' => $open, 'close' => $close];
            }
        }

        usort($slots, fn (array $a, array $b) => strcmp($a['open'], $b['open']));

        return array_slice($slots, 0, self::MAX_SLOTS_PER_DAY);
    }

    /**
     * The weekly schedule of an outlet, derived from the legacy single
     * opens_at / closes_at window when no weekly schedule was saved.
     *
     * @return list<array{day: int, open: string|null, close: string|null, closed: bool, slots: list<array{open: string, close: string}>}>
     */
    public static function forOutlet(Restaurant|Store|null $outlet): array
    {
        $saved = self::extract($outlet?->opening_hours);

        if ($saved !== null) {
            return self::normalizeList($saved);
        }

        return self::uniform(
            RestaurantOperatingHoursService::normalize($outlet?->opens_at) ?? RestaurantOperatingHoursService::DEFAULT_OPENS_AT,
            RestaurantOperatingHoursService::normalize($outlet?->closes_at) ?? RestaurantOperatingHoursService::DEFAULT_CLOSES_AT,
        );
    }

    /**
     * The same single window on all seven days.
     *
     * @return list<array{day: int, open: string|null, close: string|null, closed: bool, slots: list<array{open: string, close: string}>}>
     */
    public static function uniform(string $open, string $close): array
    {
        return array_map(fn (int $day) => self::row($day, [['open' => $open, 'close' => $close]]), range(0, 6));
    }

    /**
     * Legacy single-window columns kept in step with the weekly schedule
     * (first slot of the first open day) for readers that still use them.
     *
     * @param  array<int, array<string, mixed>>  $hours
     * @return array<string, string>
     */
    public static function legacyWindow(array $hours): array
    {
        foreach ($hours as $row) {
            $slots = self::slotsOf($row);
            if ($slots !== []) {
                return ['opens_at' => $slots[0]['open'], 'closes_at' => $slots[0]['close']];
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
            : self::row($row['day'], [['open' => $open, 'close' => $close]]), $hours);

        return ['opening_hours' => $hours, 'opens_at' => $open, 'closes_at' => $close];
    }

    /**
     * The saved weekly schedule rows, accepting both the stored list shape
     * `[{day, open, close, closed, slots}]` and a wrapped `{hours: [...]}` payload.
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
     * Whether the outlet's schedule is open at the given moment: inside one
     * of today's slots, or inside an overnight slot of yesterday that runs
     * past midnight. A holiday has no slots, so it is closed all day.
     *
     * @param  array<int, array<string, mixed>>  $hours
     */
    public static function isOpenAt(array $hours, ?CarbonInterface $now = null): bool
    {
        $service = app(RestaurantOperatingHoursService::class);
        $local = ($now ?? now())->copy()->setTimezone($service->timezone());
        $minutes = ((int) $local->format('G')) * 60 + (int) $local->format('i');
        $list = self::normalizeList($hours);

        foreach ($list[$local->dayOfWeek]['slots'] as $slot) {
            $open = self::minutes($slot['open']);
            $close = self::minutes($slot['close']);
            if ($open < $close ? ($minutes >= $open && $minutes < $close) : $minutes >= $open) {
                return true;
            }
        }

        foreach ($list[($local->dayOfWeek + 6) % 7]['slots'] as $slot) {
            $open = self::minutes($slot['open']);
            $close = self::minutes($slot['close']);
            if ($open > $close && $minutes < $close) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{open: string, close: string}>  $slots
     * @return array{day: int, open: string|null, close: string|null, closed: bool, slots: list<array{open: string, close: string}>}
     */
    private static function row(int $day, array $slots): array
    {
        return [
            'day' => $day,
            'open' => $slots[0]['open'] ?? null,
            'close' => $slots[0]['close'] ?? null,
            'closed' => $slots === [],
            'slots' => $slots,
        ];
    }

    /**
     * Whether any two slots of one day overlap (an overnight slot runs on to
     * the next morning).
     *
     * @param  array<int, array<string, mixed>>  $slots
     */
    private static function slotsOverlap(array $slots): bool
    {
        $ranges = [];
        foreach ($slots as $slot) {
            $open = self::minutes((string) ($slot['open'] ?? '00:00'));
            $close = self::minutes((string) ($slot['close'] ?? '00:00'));
            $ranges[] = [$open, $close <= $open ? $close + 1440 : $close];
        }

        usort($ranges, fn (array $a, array $b) => $a[0] <=> $b[0]);

        for ($i = 1; $i < count($ranges); $i++) {
            if ($ranges[$i][0] < $ranges[$i - 1][1]) {
                return true;
            }
        }

        return false;
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time) + [0, 0]);

        return $h * 60 + $m;
    }
}
