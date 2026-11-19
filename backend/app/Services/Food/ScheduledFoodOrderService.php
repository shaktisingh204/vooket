<?php

namespace App\Services\Food;

use App\Exceptions\OrderRuleException;
use App\Jobs\BroadcastOrderTracking;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Restaurant;
use App\Services\Integration\WebhookNotifier;
use App\Services\OrderStateMachine;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Food orders booked for a later delivery slot.
 *
 * Placement validates the requested slot against the restaurant's bookable
 * schedule slots (inside opening hours, at least the minimum lead time ahead)
 * and holds the order as SCHEDULED: it is invisible to the vendor and never
 * dispatched. At `scheduled_release_at` (slot minus average preparation time
 * minus a buffer) `food:release-scheduled-orders` moves it to PENDING, after
 * which it follows the normal flow (vendor accepts, prepares, dispatch). The
 * customer may cancel for free while it is still SCHEDULED.
 */
class ScheduledFoodOrderService
{
    public function __construct(
        private RestaurantOpeningSchedule $schedule,
        private WebhookNotifier $webhookNotifier,
    ) {}

    /**
     * Parse and validate a requested slot for a restaurant.
     *
     * @throws OrderRuleException when the slot is not bookable
     */
    public function assertBookable(Restaurant $restaurant, mixed $scheduledFor, ?CarbonInterface $now = null): Carbon
    {
        if (! $this->schedule->supportsScheduling($restaurant)) {
            throw new OrderRuleException(
                ($restaurant->name ?: 'This restaurant').' does not take scheduled orders.',
                'scheduling_not_supported'
            );
        }

        $slot = $this->parse($scheduledFor);

        if ($slot === null || ! $this->schedule->isBookableSlot($restaurant, $slot, $now)) {
            throw new OrderRuleException(
                'The selected delivery time is no longer available. Please pick another slot.',
                'invalid_schedule_slot',
                ['schedule_slots' => $this->schedule->scheduleSlots($restaurant, $now)]
            );
        }

        return $slot->copy()->setTimezone('UTC');
    }

    /**
     * Order attributes for a SCHEDULED food order booked into `$slot`.
     *
     * @return array{status: string, scheduled_at: Carbon, scheduled_release_at: Carbon, timing_type: string, food_schedule: array<string, mixed>}
     */
    public function orderAttributes(Restaurant $restaurant, Carbon $slot): array
    {
        $release = $this->schedule->releaseAt($restaurant, $slot);

        return [
            'status' => 'SCHEDULED',
            'scheduled_at' => $slot->copy()->setTimezone('UTC'),
            'scheduled_release_at' => $release,
            'timing_type' => 'scheduled',
            'food_schedule' => [
                'delivery_mode' => 'scheduled',
                'scheduled_for' => $slot->copy()->setTimezone($this->schedule->timezone())->toIso8601String(),
                'label' => $this->schedule->slotLabel($slot),
                'release_at' => $release->toIso8601String(),
            ],
        ];
    }

    /**
     * Release every due SCHEDULED food order into the vendor's queue.
     */
    public function releaseDueOrders(int $limit = 200, ?CarbonInterface $now = null): int
    {
        $now = Carbon::instance($now ?? now())->setTimezone('UTC');

        $ids = Order::query()
            ->where('order_type', 'food')
            ->where('status', 'SCHEDULED')
            ->whereNotNull('scheduled_release_at')
            ->where('scheduled_release_at', '<=', $now)
            ->orderBy('scheduled_release_at')
            ->limit(max(1, $limit))
            ->pluck('id');

        $released = 0;

        foreach ($ids as $id) {
            try {
                if ($this->release((int) $id, $now)) {
                    $released++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $released;
    }

    /**
     * Move one due SCHEDULED food order to PENDING. Idempotent: an order
     * already released, cancelled or not yet due is left untouched.
     */
    public function release(int $orderId, ?CarbonInterface $now = null): bool
    {
        $now = Carbon::instance($now ?? now())->setTimezone('UTC');

        $released = DB::transaction(function () use ($orderId, $now) {
            $order = Order::whereKey($orderId)->lockForUpdate()->first();

            if (! $order || ! $order->isHeldForSchedule()
                || $order->scheduled_release_at === null || $order->scheduled_release_at->gt($now)) {
                return false;
            }

            OrderStateMachine::assertCanTransition($order, 'PENDING');

            $meta = is_array($order->meta) ? $order->meta : [];
            $schedule = is_array($meta['food_schedule'] ?? null) ? $meta['food_schedule'] : [];
            $schedule['released_at'] = $now->toIso8601String();
            $meta['food_schedule'] = $schedule;

            $order->update(['status' => 'PENDING', 'meta' => $meta]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => 'PENDING',
                'old_status' => 'SCHEDULED',
                'new_status' => 'PENDING',
                'changed_at' => $now,
                'notes' => 'Scheduled order released to the restaurant',
                'changed_by_type' => 'system',
            ]);

            return true;
        });

        if ($released) {
            $fresh = Order::find($orderId);

            if ($fresh) {
                $this->webhookNotifier->orderUpdated($fresh);

                DB::afterCommit(function () use ($fresh) {
                    BroadcastOrderTracking::dispatch($fresh->id, [
                        ['type' => 'order_updated'],
                        ['type' => 'vendor_order_updated'],
                    ]);
                });
            }
        }

        return $released;
    }

    private function parse(mixed $value): ?Carbon
    {
        if ($value instanceof CarbonInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
