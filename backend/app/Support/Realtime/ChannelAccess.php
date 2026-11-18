<?php

namespace App\Support\Realtime;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Authorisation rules for the private realtime channels (contract C3).
 *
 * Every rule fails closed: an unknown entity, a missing profile or an
 * unexpected error denies the subscription.
 */
class ChannelAccess
{
    /** @var array<string, bool> */
    private static array $schemaCache = [];

    public static function isAdmin(User $user): bool
    {
        return $user->hasRole('super_admin');
    }

    public static function user(User $user, int|string $userId): bool
    {
        return (int) $user->id === (int) $userId;
    }

    public static function order(User $user, int|string $orderId): bool
    {
        $order = Order::query()->find((int) $orderId);

        if (! $order) {
            return false;
        }

        if ((int) $order->user_id === (int) $user->id || self::isAdmin($user)) {
            return true;
        }

        if ($order->vendor_id && in_array((int) $order->vendor_id, self::vendorIdsFor($user), true)) {
            return true;
        }

        $partnerId = DeliveryPartner::query()->where('user_id', $user->id)->value('id');

        if (! $partnerId) {
            return false;
        }

        // Only the currently assigned partner (same rule as
        // OrderTrackingService::canTrack). Partners holding an offer get the
        // offer on partner.{id}; this channel carries the customer's address
        // and the assigned courier's phone and live location.
        return (int) $order->delivery_partner_id === (int) $partnerId;
    }

    public static function ride(User $user, int|string $rideId): bool
    {
        $ride = Ride::query()->find((int) $rideId);

        if (! $ride) {
            return false;
        }

        if ((int) $ride->user_id === (int) $user->id || self::isAdmin($user)) {
            return true;
        }

        $driverId = Driver::query()->where('user_id', $user->id)->value('id');

        if (! $driverId) {
            return false;
        }

        // Only the assigned driver (same rule as RideTrackingService::canTrack);
        // drivers with a pending request get it on driver.{id}.
        return (int) $ride->driver_id === (int) $driverId;
    }

    public static function vendor(User $user, int|string $vendorId): bool
    {
        if (self::isAdmin($user)) {
            return true;
        }

        return in_array((int) $vendorId, self::vendorIdsFor($user), true);
    }

    public static function partner(User $user, int|string $partnerId): bool
    {
        return DeliveryPartner::query()
            ->whereKey((int) $partnerId)
            ->where('user_id', $user->id)
            ->exists();
    }

    public static function driver(User $user, int|string $driverId): bool
    {
        return Driver::query()
            ->whereKey((int) $driverId)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Vendor ids the user may act for: vendors they own plus the stores they
     * operate as staff (dark store staff, linked through `vendor_users` — the
     * same mapping ResolveVendorContext / User::currentVendor() use).
     *
     * @return list<int>
     */
    public static function vendorIdsFor(User $user): array
    {
        $ids = Vendor::query()->where('user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        try {
            if (self::hasTable('vendor_users')) {
                $ids = array_merge($ids, DB::table('vendor_users')
                    ->where('user_id', $user->id)
                    ->pluck('vendor_id')
                    ->map(fn ($id) => (int) $id)
                    ->all());
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return array_values(array_unique($ids));
    }

    private static function hasTable(string $table): bool
    {
        return self::$schemaCache['table:'.$table] ??= Schema::hasTable($table);
    }

    /** Reset memoised schema lookups (tests / long-running workers after migrations). */
    public static function flushSchemaCache(): void
    {
        self::$schemaCache = [];
    }
}
