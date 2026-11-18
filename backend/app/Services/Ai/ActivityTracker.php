<?php

namespace App\Services\Ai;

use App\Models\Order;
use App\Models\UserActivityEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Records customer activity (views, searches, add-to-cart, orders) that the
 * recommendation engine learns from. Recording never breaks the caller.
 */
class ActivityTracker
{
    public function record(int $userId, string $type, ?string $entityType = null, ?int $entityId = null, ?string $vertical = null, ?array $meta = null): ?UserActivityEvent
    {
        try {
            return UserActivityEvent::create([
                'user_id' => $userId,
                'type' => $type,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'vertical' => $vertical,
                'meta' => $meta ?: null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[AI] activity record failed', ['type' => $type, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Server-side record of a placed order (one event per order).
     */
    public function recordOrder(Order $order): void
    {
        $order->loadMissing('items:id,order_id,product_id,quantity');

        $this->record(
            (int) $order->user_id,
            'order',
            'order',
            (int) $order->id,
            $order->order_type,
            [
                'product_ids' => $order->items->pluck('product_id')->values()->all(),
                'vendor_id' => $order->vendor_id,
                'total' => (float) $order->total_amount,
                'hour' => (int) now(config('services.ai.timezone', 'Asia/Kolkata'))->format('G'),
            ],
        );
    }

    /**
     * Most recently viewed entity ids of a type, newest first, de-duplicated.
     *
     * @return Collection<int, int>
     */
    public function recentlyViewedIds(int $userId, string $entityType = 'product', int $limit = 10): Collection
    {
        return UserActivityEvent::query()
            ->where('user_id', $userId)
            ->where('type', 'view')
            ->where('entity_type', $entityType)
            ->whereNotNull('entity_id')
            ->where('created_at', '>=', now()->subDays(30))
            ->orderByDesc('id')
            ->limit($limit * 5)
            ->pluck('entity_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->take($limit)
            ->values();
    }
}
