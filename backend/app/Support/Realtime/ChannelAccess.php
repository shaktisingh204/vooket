<?php

namespace App\Support\Realtime;

use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Models\RideRequest;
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

        if ((int) $order->delivery_partner_id === (int) $partnerId) {
            return true;
        }

        // A partner holding a live offer for the order may watch it while deciding.
        return DispatchLog::query()
            ->where('order_id', $order->id)
            ->where('candidate_type', DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER)
            ->where('candidate_id', $partnerId)
            ->where('status', DispatchLog::STATUS_PENDING)
            ->exists();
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

        if ((int) $ride->driver_id === (int) $driverId) {
            return true;
        }

        return RideRequest::query()
            ->where('ride_id', $ride->id)
            ->where('driver_id', $driverId)
            ->where('status', RideRequest::STATUS_PENDING)
            ->exists();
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
     * Vendor ids the user may act for: vendors they own plus, for
     * dark_store_staff, the dark store they are assigned to.
     *
     * @return list<int>
     */
    public static function vendorIdsFor(User $user): array
    {
        $ids = Vendor::query()->where('user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($user->hasRole('dark_store_staff') || $user->user_type === 'dark_store_staff') {
            $ids = array_merge($ids, self::darkStoreVendorIds($user));
        }

        return array_values(array_unique($ids));
    }

    /**
     * Resolve the dark store assignment of a staff user. The staff linkage is
     * owned by the dark-store module; support the shapes it may persist
     * (a column on users, or a staff pivot table) without hard-coupling.
     *
     * @return list<int>
     */
    private static function darkStoreVendorIds(User $user): array
    {
        $ids = [];

        try {
            foreach (['dark_store_vendor_id', 'dark_store_id', 'vendor_id'] as $column) {
                if (self::hasColumn('users', $column) && $user->getAttribute($column)) {
                    $ids[] = (int) $user->getAttribute($column);
                }
            }

            foreach (['dark_store_staff', 'vendor_staff'] as $table) {
                if (self::hasColumn($table, 'user_id') && self::hasColumn($table, 'vendor_id')) {
                    $ids = array_merge($ids, DB::table($table)->where('user_id', $user->id)->pluck('vendor_id')->map(fn ($id) => (int) $id)->all());
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $ids;
    }

    private static function hasColumn(string $table, string $column): bool
    {
        $key = $table.'.'.$column;

        return self::$schemaCache[$key] ??= Schema::hasColumn($table, $column);
    }

    /** Reset memoised schema lookups (tests / long-running workers after migrations). */
    public static function flushSchemaCache(): void
    {
        self::$schemaCache = [];
    }
}
