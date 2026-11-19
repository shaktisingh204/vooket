<?php

namespace App\Support;

use App\Models\AppSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The platform's settlement cycle: how earnings are grouped into settlement
 * periods.
 *
 * - `daily`: one period per calendar day.
 * - `weekly`: seven-day periods that start on the configured settlement day.
 *   With Monday, a period runs Monday to Sunday and is generated on the
 *   following Monday.
 *
 * Vendor settlements accrue into the open period as orders are delivered
 * (CommissionService). Driver and delivery-partner settlements are generated
 * when a period closes (`settlements:generate`, scheduled daily).
 *
 * The cycle is stored as two admin-editable AppSetting rows. An unknown value
 * (for example typed into the generic settings screen) falls back to the
 * default instead of breaking settlement generation.
 */
final class SettlementCycle
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const CYCLES = [self::DAILY, self::WEEKLY];

    public const GROUP = 'settlement';

    public const KEY_CYCLE = 'settlement_cycle';

    public const KEY_WEEK_DAY = 'settlement_week_day';

    public const DEFAULT_CYCLE = self::DAILY;

    public const DEFAULT_WEEK_DAY = 'monday';

    /** ISO day numbers (Monday = 1). */
    public const WEEK_DAYS = [
        'monday' => 1,
        'tuesday' => 2,
        'wednesday' => 3,
        'thursday' => 4,
        'friday' => 5,
        'saturday' => 6,
        'sunday' => 7,
    ];

    public static function cycle(): string
    {
        $value = strtolower(trim((string) AppSetting::where('key', self::KEY_CYCLE)->value('value')));

        return in_array($value, self::CYCLES, true) ? $value : self::DEFAULT_CYCLE;
    }

    public static function weekDay(): string
    {
        $value = strtolower(trim((string) AppSetting::where('key', self::KEY_WEEK_DAY)->value('value')));

        return array_key_exists($value, self::WEEK_DAYS) ? $value : self::DEFAULT_WEEK_DAY;
    }

    /**
     * The settlement period containing the given moment.
     *
     * @return array{type: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function periodFor(CarbonInterface $moment, ?string $cycle = null, ?string $weekDay = null): array
    {
        $cycle ??= self::cycle();
        $day = CarbonImmutable::instance($moment)->startOfDay();

        if ($cycle !== self::WEEKLY) {
            return ['type' => self::DAILY, 'start' => $day, 'end' => $day];
        }

        $startIso = self::WEEK_DAYS[$weekDay ?? self::weekDay()] ?? 1;
        $back = ($day->dayOfWeekIso - $startIso + 7) % 7;
        $start = $day->subDays($back);

        return ['type' => self::WEEKLY, 'start' => $start, 'end' => $start->addDays(6)];
    }

    /**
     * The period that ended the day before `$today`, or null when no period
     * closed then (a weekly cycle on any day other than its settlement day).
     *
     * @return array{type: string, start: CarbonImmutable, end: CarbonImmutable}|null
     */
    public static function periodClosedBefore(CarbonInterface $today): ?array
    {
        $yesterday = CarbonImmutable::instance($today)->startOfDay()->subDay();
        $period = self::periodFor($yesterday);

        return $period['end']->isSameDay($yesterday) ? $period : null;
    }

    /**
     * The effective cycle, the open period and when its settlement is next
     * generated.
     *
     * @return array{cycle: string, week_day: string, current_period: array{type: string, start: string, end: string}, next_generation_on: string}
     */
    public static function describe(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $current = self::periodFor($now);

        return [
            'cycle' => $current['type'],
            'week_day' => self::weekDay(),
            'current_period' => [
                'type' => $current['type'],
                'start' => $current['start']->toDateString(),
                'end' => $current['end']->toDateString(),
            ],
            'next_generation_on' => $current['end']->addDay()->toDateString(),
        ];
    }

    /**
     * Save a new cycle. The change applies to periods opened from now on:
     * settlements already open keep their period.
     */
    public static function update(string $cycle, ?string $weekDay = null): void
    {
        if (! in_array($cycle, self::CYCLES, true)) {
            throw new \InvalidArgumentException('Unknown settlement cycle: '.$cycle);
        }

        if ($weekDay !== null && ! array_key_exists($weekDay, self::WEEK_DAYS)) {
            throw new \InvalidArgumentException('Unknown settlement day: '.$weekDay);
        }

        self::put(self::KEY_CYCLE, $cycle, 'Settlement cycle', 'How often settlements are generated: daily or weekly.', 1, self::CYCLES);

        if ($weekDay !== null) {
            self::put(self::KEY_WEEK_DAY, $weekDay, 'Weekly settlement day', 'For a weekly cycle: the day each weekly period starts and the previous week is settled.', 2, array_keys(self::WEEK_DAYS));
        }
    }

    /**
     * @param  list<string>  $options
     */
    private static function put(string $key, string $value, string $label, string $help, int $sort, array $options): void
    {
        $setting = AppSetting::firstOrNew(['key' => $key]);

        if ($setting->exists && $setting->value === $value) {
            return;
        }

        $setting->fill([
            'group' => $setting->group ?? self::GROUP,
            'label' => $setting->label ?? $label,
            'help_text' => $setting->help_text ?? $help,
            'type' => $setting->type ?? 'string',
            'is_public' => $setting->is_public ?? false,
            'options' => $setting->options ?? $options,
            'sort_order' => $setting->sort_order ?? $sort,
            'value' => $value,
        ])->save();
    }
}
