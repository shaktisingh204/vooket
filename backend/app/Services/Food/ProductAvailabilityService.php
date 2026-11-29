<?php

namespace App\Services\Food;

use App\Models\Product;
use App\Models\ProductAvailabilityWindow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Evaluates the scheduled availability windows attached to a product (R4-5).
 *
 * The product's own `is_available` flag still gates everything (manual
 * toggle + stock). Windows further restrict availability to time-of-day,
 * weekday or date ranges. A product with no window rows always falls
 * through to its `is_available` flag, so adding the feature is opt-in and
 * legacy products behave as before.
 */
class ProductAvailabilityService
{
    /**
     * `available` flips true when the product's own `is_available` is true
     * AND (no windows exist, or at least one active window covers `$at`).
     * `next_available_at` and `reason` are set when `available` is false so
     * the client can render "Available again at …" or "Only on Sundays".
     *
     * @return array{available: bool, next_available_at: ?string, reason: ?string, note: ?string}
     */
    public function evaluate(Product $product, ?Carbon $at = null): array
    {
        $moment = ($at ?? now())->copy()->timezone(config('app.timezone', 'Asia/Kolkata'));

        if (! (bool) $product->is_available) {
            return [
                'available' => false,
                'next_available_at' => null,
                'reason' => 'unavailable',
                'note' => null,
            ];
        }

        $windows = $product->relationLoaded('availabilityWindows')
            ? $product->availabilityWindows->where('is_active', true)
            : $product->availabilityWindows()->where('is_active', true)->get();

        if ($windows->isEmpty()) {
            return [
                'available' => true,
                'next_available_at' => null,
                'reason' => null,
                'note' => null,
            ];
        }

        foreach ($windows as $window) {
            if ($this->windowCovers($window, $moment)) {
                return [
                    'available' => true,
                    'next_available_at' => null,
                    'reason' => null,
                    'note' => $window->note,
                ];
            }
        }

        $next = $this->nextAvailableAt($windows, $moment);

        return [
            'available' => false,
            'next_available_at' => $next?->toIso8601String(),
            'reason' => 'outside_availability_window',
            'note' => $windows->first()?->note,
        ];
    }

    public function isAvailable(Product $product, ?Carbon $at = null): bool
    {
        return $this->evaluate($product, $at)['available'];
    }

    private function windowCovers(ProductAvailabilityWindow $window, Carbon $moment): bool
    {
        $startTime = $window->starts_at?->format('H:i:s');
        $endTime = $window->ends_at?->format('H:i:s');
        $wall = $moment->format('H:i:s');
        $date = $moment->toDateString();

        if ($startTime !== null && $endTime !== null) {
            $inTime = $startTime <= $endTime
                ? ($wall >= $startTime && $wall < $endTime)
                : ($wall >= $startTime || $wall < $endTime);

            if (! $inTime) {
                return false;
            }
        }

        switch ($window->type) {
            case ProductAvailabilityWindow::TYPE_WEEKLY:
                $days = (array) ($window->days_of_week ?? []);
                if ($days === []) {
                    return true;
                }

                return in_array((int) $moment->dayOfWeek, array_map('intval', $days), true);

            case ProductAvailabilityWindow::TYPE_DATE_RANGE:
                $startsOn = $window->starts_on?->toDateString();
                $endsOn = $window->ends_on?->toDateString();

                return ($startsOn === null || $date >= $startsOn)
                    && ($endsOn === null || $date <= $endsOn);

            case ProductAvailabilityWindow::TYPE_ONE_OFF:
                $startsOn = $window->starts_on?->toDateString();

                return $startsOn !== null && $date === $startsOn;
        }

        return false;
    }

    /**
     * Earliest future moment covered by any active window. Checks the next
     * 14 days — a window further out is still returned in a next pass once
     * we are closer to it; a window beyond 14 days yields `null`.
     *
     * @param  Collection<int, ProductAvailabilityWindow>  $windows
     */
    private function nextAvailableAt($windows, Carbon $from): ?Carbon
    {
        $cursor = $from->copy();

        for ($i = 0; $i < 14 * 24; $i++) {
            foreach ($windows as $window) {
                if ($this->windowCovers($window, $cursor)) {
                    return $cursor;
                }
            }

            $cursor->addHour();
        }

        return null;
    }
}
