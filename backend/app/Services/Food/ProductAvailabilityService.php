<?php

namespace App\Services\Food;

use App\Models\Product;
use App\Models\ProductAvailabilityWindow;
use Illuminate\Contracts\Database\Eloquent\Builder;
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

    /**
     * SQL-side coverage filter used by {@see Product::scopeAvailableNow()}.
     *
     * Narrows the given `availability_windows` relation query to rows that
     * (a) are active, (b) cover the given moment's time-of-day (or carry no
     * time range) and (c) cover its date via the window's type-specific rule
     * (weekday for weekly, start/end date for date_range, exact date for
     * one_off). Kept in the service so the scope and
     * {@see windowCovers()} agree on what "covered" means.
     *
     * @param  Builder  $query
     */
    public function applyCoverageFilter($query, Carbon $moment): void
    {
        $moment = $moment->copy()->timezone(config('app.timezone', 'Asia/Kolkata'));
        $wall = $moment->format('H:i:s');
        $date = $moment->toDateString();
        $dow = (int) $moment->dayOfWeek;

        $query->where('is_active', true)
            ->where(function ($q) use ($wall) {
                // No time-of-day set → window is a whole-day rule.
                $q->where(function ($n) {
                    $n->whereNull('starts_at')->whereNull('ends_at');
                })->orWhere(function ($r) use ($wall) {
                    $r->whereNotNull('starts_at')->whereNotNull('ends_at')
                        ->where(function ($rr) use ($wall) {
                            // Normal range: starts_at <= wall < ends_at.
                            $rr->where(function ($normal) use ($wall) {
                                $normal->whereColumn('starts_at', '<=', 'ends_at')
                                    ->where('starts_at', '<=', $wall)
                                    ->where('ends_at', '>', $wall);
                            })->orWhere(function ($cross) use ($wall) {
                                // Overnight range (ends_at < starts_at).
                                $cross->whereColumn('starts_at', '>', 'ends_at')
                                    ->where(function ($x) use ($wall) {
                                        $x->where('starts_at', '<=', $wall)
                                            ->orWhere('ends_at', '>', $wall);
                                    });
                            });
                        });
                });
            })
            ->where(function ($q) use ($date, $dow) {
                $q->where(function ($w) use ($dow) {
                    $w->where('type', ProductAvailabilityWindow::TYPE_WEEKLY)
                        ->where(function ($dw) use ($dow) {
                            // No days listed → any day of the week.
                            $dw->whereNull('days_of_week')
                                ->orWhereJsonContains('days_of_week', $dow)
                                ->orWhereJsonContains('days_of_week', (string) $dow);
                        });
                })->orWhere(function ($w) use ($date) {
                    $w->where('type', ProductAvailabilityWindow::TYPE_DATE_RANGE)
                        ->where(function ($r) use ($date) {
                            $r->whereNull('starts_on')->orWhere('starts_on', '<=', $date);
                        })
                        ->where(function ($r) use ($date) {
                            $r->whereNull('ends_on')->orWhere('ends_on', '>=', $date);
                        });
                })->orWhere(function ($w) use ($date) {
                    $w->where('type', ProductAvailabilityWindow::TYPE_ONE_OFF)
                        ->whereDate('starts_on', $date);
                });
            });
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
