<?php

namespace App\Services\Food;

use App\Models\Restaurant;
use App\Models\RestaurantOpenSubscription;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\OrderRulesService;
use Illuminate\Support\Facades\DB;

/**
 * "Notify me when this restaurant opens": a customer subscribes while the
 * restaurant is closed; once it is open again (vendor toggle on and inside
 * its hours) every subscriber gets one inbox notification + push through the
 * NotificationDispatcher and the subscription is removed, so each alert is
 * sent exactly once.
 */
class RestaurantOpenAlertService
{
    public const TEMPLATE = 'restaurant.opened';

    public function __construct(
        private NotificationDispatcher $notifications,
        private OrderRulesService $orderRules,
    ) {}

    public function subscribe(User $user, Restaurant $restaurant): RestaurantOpenSubscription
    {
        return RestaurantOpenSubscription::firstOrCreate([
            'user_id' => $user->id,
            'restaurant_id' => $restaurant->id,
        ]);
    }

    public function unsubscribe(User $user, Restaurant $restaurant): void
    {
        RestaurantOpenSubscription::where('user_id', $user->id)
            ->where('restaurant_id', $restaurant->id)
            ->delete();
    }

    public function isSubscribed(?User $user, Restaurant $restaurant): bool
    {
        return $user !== null && RestaurantOpenSubscription::where('user_id', $user->id)
            ->where('restaurant_id', $restaurant->id)
            ->exists();
    }

    /**
     * Notify the subscribers of every restaurant that is open now and clear
     * their subscriptions. Returns the number of notifications sent.
     */
    public function notifyOpenedRestaurants(int $limit = 500): int
    {
        $restaurantIds = RestaurantOpenSubscription::query()
            ->select('restaurant_id')
            ->distinct()
            ->orderBy('restaurant_id')
            ->limit(max(1, $limit))
            ->pluck('restaurant_id');

        $sent = 0;

        foreach ($restaurantIds as $restaurantId) {
            try {
                $sent += $this->notifyIfOpen((int) $restaurantId);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    /**
     * Send the one-time alert for one restaurant when it is open now.
     */
    public function notifyIfOpen(int $restaurantId): int
    {
        $restaurant = Restaurant::with('vendor')->find($restaurantId);

        if (! $restaurant || ! $restaurant->is_open_now || ! $this->orderRules->isVendorApproved($restaurant->vendor)) {
            return 0;
        }

        return DB::transaction(function () use ($restaurant) {
            $subscriptions = RestaurantOpenSubscription::where('restaurant_id', $restaurant->id)
                ->lockForUpdate()
                ->get(['id', 'user_id']);

            if ($subscriptions->isEmpty()) {
                return 0;
            }

            // Only rows this run actually removed are notified, so two
            // overlapping runs can never alert the same subscriber twice.
            $deleted = RestaurantOpenSubscription::whereIn('id', $subscriptions->pluck('id'))->delete();

            if ($deleted === 0) {
                return 0;
            }

            $vars = ['restaurant_name' => $restaurant->name];
            $options = [
                'reference' => ['restaurant', $restaurant->id],
                'data' => [
                    'restaurant_id' => $restaurant->id,
                    'service' => 'food',
                    'audience' => 'customer',
                ],
            ];

            foreach ($subscriptions->pluck('user_id')->unique() as $userId) {
                $this->notifications->notify((int) $userId, self::TEMPLATE, $vars, $options);
            }

            return $subscriptions->pluck('user_id')->unique()->count();
        });
    }
}
