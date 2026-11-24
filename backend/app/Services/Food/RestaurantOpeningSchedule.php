<?php

namespace App\Services\Food;

use App\Models\Restaurant;
use App\Services\RestaurantOperatingHoursService;
use App\Services\WeeklyOperatingHours;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Customer-facing availability of a restaurant derived from its weekly
 * opening hours (WeeklyOperatingHours) and the vendor's on/off toggle:
 * "Opens at 4:30 PM, tomorrow", "closes in 25 minutes", and the 30-minute
 * delivery slots a customer may schedule a food order into.
 *
 * Hours are local wall-clock values in the business timezone
 * (RestaurantOperatingHoursService::timezone()); every instant returned here
 * is a Carbon in that timezone.
 */
class RestaurantOpeningSchedule
{
    /** Closing within this many minutes is reported as `closes_in_minutes`. */
    public const CLOSES_IN_THRESHOLD_MINUTES = 60;

    /** Closing within this many minutes is reported as `closing_soon`. */
    public const CLOSING_SOON_MINUTES = 30;

    public function __construct(private RestaurantOperatingHoursService $hours) {}

    public function timezone(): string
    {
        return $this->hours->timezone();
    }

    /**
     * Opening status fields for the listing and detail payloads.
     *
     * @return array{is_open_now: bool, within_opening_hours: bool, opens_at: string|null, opens_at_label: string|null, closes_at: string|null, closes_in_minutes: int|null, closing_soon: bool}
     */
    public function status(Restaurant $restaurant, ?CarbonInterface $now = null): array
    {
        $now = $this->localNow($now);
        $windows = $this->windows($restaurant, $now);
        $current = $this->windowContaining($windows, $now);
        $toggledOn = $this->toggledOn($restaurant);
        $isOpen = $toggledOn && $current !== null;

        $closesIn = null;
        if ($isOpen) {
            $minutes = (int) ceil($now->diffInSeconds($current['end'], true) / 60);
            $closesIn = $minutes <= self::CLOSES_IN_THRESHOLD_MINUTES ? max(0, $minutes) : null;
        }

        $nextOpening = $isOpen ? null : $this->nextOpening($windows, $now);

        return [
            'is_open_now' => $isOpen,
            'within_opening_hours' => $current !== null,
            'opens_at' => $nextOpening?->toIso8601String(),
            'opens_at_label' => $isOpen ? null : $this->opensAtLabel($nextOpening, $now),
            'closes_at' => $isOpen ? $current['end']->toIso8601String() : null,
            'closes_in_minutes' => $closesIn,
            'closing_soon' => $closesIn !== null && $closesIn <= self::CLOSING_SOON_MINUTES,
        ];
    }

    /**
     * The next moment the restaurant's hours open after `$now`, or null when
     * it has no opening in the coming week.
     */
    public function nextOpeningAt(Restaurant $restaurant, ?CarbonInterface $now = null): ?Carbon
    {
        $now = $this->localNow($now);

        return $this->nextOpening($this->windows($restaurant, $now), $now);
    }

    /**
     * Bookable delivery slots over the next `booking_days` local days: every
     * `slot_minutes` boundary at least `min_lead_minutes` ahead whose release
     * moment (slot minus preparation minus buffer) and slot both fall inside
     * one opening window. A restaurant switched off by its vendor only offers
     * slots in a later window, never the one it is currently skipping.
     *
     * @return list<array{value: string, date: string, day_label: string, time_label: string, label: string}>
     */
    public function scheduleSlots(Restaurant $restaurant, ?CarbonInterface $now = null): array
    {
        if (! $this->supportsScheduling($restaurant)) {
            return [];
        }

        $now = $this->localNow($now);
        $windows = $this->windows($restaurant, $now);
        $toggledOn = $this->toggledOn($restaurant);
        $step = max(5, (int) config('orders.scheduled_food.slot_minutes', 30));
        $earliest = $now->copy()->addMinutes(max(0, (int) config('orders.scheduled_food.min_lead_minutes', 45)));
        $days = max(1, (int) config('orders.scheduled_food.booking_days', 2));
        $leadToRelease = $this->releaseLeadMinutes($restaurant);

        $slots = [];
        $dayStart = $now->copy()->startOfDay();
        $horizon = $dayStart->copy()->addDays($days);

        for ($slot = $dayStart->copy(); $slot->lt($horizon); $slot = $slot->copy()->addMinutes($step)) {
            if ($slot->lt($earliest)) {
                continue;
            }

            $release = $slot->copy()->subMinutes($leadToRelease);

            foreach ($windows as $window) {
                if ($window['start']->lte($release) && $slot->lte($window['end'])
                    && ($toggledOn || $window['start']->gt($now))) {
                    $slots[] = $this->presentSlot($slot, $now);
                    break;
                }
            }
        }

        return $slots;
    }

    /**
     * Whether `$at` is exactly one of the restaurant's bookable slots.
     */
    public function isBookableSlot(Restaurant $restaurant, CarbonInterface $at, ?CarbonInterface $now = null): bool
    {
        $target = $at->getTimestamp();

        foreach ($this->scheduleSlots($restaurant, $now) as $slot) {
            if (Carbon::parse($slot['value'])->getTimestamp() === $target) {
                return true;
            }
        }

        return false;
    }

    /**
     * When a scheduled order for `$slot` is released to the vendor.
     */
    public function releaseAt(Restaurant $restaurant, CarbonInterface $slot): Carbon
    {
        return Carbon::instance($slot)->setTimezone('UTC')->subMinutes($this->releaseLeadMinutes($restaurant));
    }

    /**
     * Human label for one slot instant, e.g. "Today, 7:30 PM".
     */
    public function slotLabel(CarbonInterface $slot, ?CarbonInterface $now = null): string
    {
        return $this->presentSlot(Carbon::instance($slot)->setTimezone($this->timezone()), $this->localNow($now))['label'];
    }

    public function supportsScheduling(Restaurant $restaurant): bool
    {
        $value = $restaurant->getAttributes()['supports_scheduling'] ?? true;

        return $value === null ? true : (bool) $value;
    }

    /**
     * Minutes between a slot and the release of its order to the vendor.
     */
    private function releaseLeadMinutes(Restaurant $restaurant): int
    {
        $prep = $restaurant->avg_prep_time_min;
        $prepMinutes = ($prep === null || $prep === '')
            ? RestaurantOperatingHoursService::DEFAULT_PREPARATION_TIME_MIN
            : max(1, (int) round((float) $prep));

        return $prepMinutes + max(0, (int) config('orders.scheduled_food.release_buffer_minutes', 30));
    }

    /**
     * @return array{value: string, date: string, day_label: string, time_label: string, label: string}
     */
    private function presentSlot(Carbon $slot, Carbon $now): array
    {
        $dayLabel = $this->dayLabel($slot, $now);
        $time = $slot->format('g:i A');

        return [
            'value' => $slot->toIso8601String(),
            'date' => $slot->format('Y-m-d'),
            'day_label' => $dayLabel,
            'time_label' => $time,
            'label' => "{$dayLabel}, {$time}",
        ];
    }

    private function dayLabel(Carbon $at, Carbon $now): string
    {
        $days = (int) $now->copy()->startOfDay()->diffInDays($at->copy()->startOfDay(), false);

        return match ($days) {
            0 => 'Today',
            1 => 'Tomorrow',
            default => $at->format('l'),
        };
    }

    private function opensAtLabel(?Carbon $opening, Carbon $now): string
    {
        if ($opening === null) {
            return 'Currently closed';
        }

        $time = $opening->format('g:i A');
        $days = (int) $now->copy()->startOfDay()->diffInDays($opening->copy()->startOfDay(), false);

        return match ($days) {
            0 => "Opens at {$time}",
            1 => "Opens at {$time}, tomorrow",
            default => 'Opens on '.$opening->format('l')." at {$time}",
        };
    }

    /**
     * @param  list<array{start: Carbon, end: Carbon}>  $windows
     */
    private function nextOpening(array $windows, Carbon $now): ?Carbon
    {
        foreach ($windows as $window) {
            if ($window['start']->gt($now)) {
                return $window['start']->copy();
            }
        }

        return null;
    }

    /**
     * @param  list<array{start: Carbon, end: Carbon}>  $windows
     * @return array{start: Carbon, end: Carbon}|null
     */
    private function windowContaining(array $windows, Carbon $now): ?array
    {
        foreach ($windows as $window) {
            if ($window['start']->lte($now) && $now->lt($window['end'])) {
                return $window;
            }
        }

        return null;
    }

    /**
     * Opening windows from yesterday to a week ahead as local instants,
     * sorted, with back-to-back windows (e.g. 00:00-23:59 every day) merged
     * so a 24-hour restaurant is never reported as "closing soon" at midnight.
     *
     * @return list<array{start: Carbon, end: Carbon}>
     */
    private function windows(Restaurant $restaurant, Carbon $now): array
    {
        $schedule = WeeklyOperatingHours::forOutlet($restaurant);
        $today = $now->copy()->startOfDay();
        $windows = [];

        for ($offset = -1; $offset <= 8; $offset++) {
            $date = $today->copy()->addDays($offset);
            $row = $schedule[$date->dayOfWeek] ?? null;

            // A holiday has no slots; a split-shift day has up to three.
            foreach ($row['slots'] ?? [] as $slot) {
                [$open, $close] = $slot['open'] === $slot['close']
                    ? [RestaurantOperatingHoursService::DEFAULT_OPENS_AT, RestaurantOperatingHoursService::DEFAULT_CLOSES_AT]
                    : [$slot['open'], $slot['close']];

                $start = $this->at($date, $open);
                $end = $this->at($date, $close);

                if ($end->lte($start)) {
                    $end->addDay();
                }

                $windows[] = ['start' => $start, 'end' => $end];
            }
        }

        usort($windows, fn (array $a, array $b) => $a['start'] <=> $b['start']);

        $merged = [];
        foreach ($windows as $window) {
            $last = count($merged) - 1;

            if ($last >= 0 && $window['start']->lte($merged[$last]['end']->copy()->addMinute())) {
                if ($window['end']->gt($merged[$last]['end'])) {
                    $merged[$last]['end'] = $window['end'];
                }

                continue;
            }

            $merged[] = $window;
        }

        return $merged;
    }

    private function at(Carbon $date, string $time): Carbon
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $date->copy()->setTime($hours, $minutes);
    }

    private function toggledOn(Restaurant $restaurant): bool
    {
        $value = $restaurant->getAttributes()['is_open'] ?? null;

        return $value === null || (bool) $value;
    }

    private function localNow(?CarbonInterface $now): Carbon
    {
        return Carbon::instance($now ?? now())->setTimezone($this->timezone());
    }
}
