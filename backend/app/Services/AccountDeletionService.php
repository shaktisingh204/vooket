<?php

namespace App\Services;

use App\Exceptions\AccountDeletionBlockedException;
use App\Models\Address;
use App\Models\CustomerAccountEvent;
use App\Models\Order;
use App\Models\PushToken;
use App\Models\Ride;
use App\Models\SavedPlace;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Self-service account deletion: removes or anonymises personal data while
 * keeping orders, rides, payments, wallet and journal rows (which reference
 * the user id) for financial and tax records.
 *
 * Deletion is refused while the account still has live work or money, and
 * for operational accounts (vendors, drivers, delivery partners, staff,
 * admins), whose listings, KYC and payouts must be closed by support.
 */
class AccountDeletionService
{
    /** Order statuses after which nothing more happens to the order. */
    public const TERMINAL_ORDER_STATUSES = ['DELIVERED', 'CANCELLED', 'REJECTED', 'FAILED', 'REFUNDED'];

    /** Ride statuses after which nothing more happens to the ride. */
    public const TERMINAL_RIDE_STATUSES = [Ride::STATUS_COMPLETED, Ride::STATUS_CANCELLED, Ride::STATUS_NO_DRIVER_FOUND];

    /** Unpaid prepaid orders older than this are abandoned checkouts. */
    private const ABANDONED_PAYMENT_MINUTES = 60;

    public function delete(User $user, ?string $reason = null): void
    {
        $avatar = $user->getRawOriginal('avatar');

        DB::transaction(function () use ($user, $reason) {
            // Serialise against concurrent orders / wallet movements.
            User::whereKey($user->id)->lockForUpdate()->first();

            $this->assertDeletable($user);

            // Admin "History" tab: the account was deleted by its owner. No
            // personal data is copied into the (immutable) history row.
            app(CustomerAccountHistoryService::class)->recordByCustomer(
                $user,
                CustomerAccountEvent::EVENT_ACCOUNT_DELETED,
                $reason !== null && trim($reason) !== '' ? 'Account deleted by the customer: '.$reason : 'Account deleted by the customer',
                ['is_active' => (bool) $user->is_active],
                ['is_active' => false, 'anonymized' => true],
            );

            $user->tokens()->delete();

            UserDevice::where('user_id', $user->id)->delete();
            PushToken::where('user_id', $user->id)->delete();
            // Addresses soft-delete; the PII must actually leave the table.
            // Orders keep their own delivery snapshot (address_id is nullOnDelete).
            Address::withTrashed()->where('user_id', $user->id)->forceDelete();
            SavedPlace::where('user_id', $user->id)->delete();

            $user->forceFill([
                'name' => 'Deleted User',
                'email' => null,
                'phone' => null,
                'password' => Str::random(64),
                'google_sub' => null,
                'google_linked_at' => null,
                'avatar' => null,
                'fcm_token' => null,
                'device_id' => null,
                'last_login_ip' => null,
                'remember_token' => null,
                'pending_email' => null,
                'pending_email_code' => null,
                'pending_email_expires_at' => null,
                'notification_preferences' => null,
                'privacy_settings' => null,
                'is_active' => false,
                'banned_at' => now(),
                'ban_reason' => 'Account deleted by user',
                'deletion_reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
                'anonymized_at' => now(),
            ])->save();

            $user->delete();
        });

        $this->deleteAvatarFile($avatar);
    }

    /**
     * @throws AccountDeletionBlockedException
     */
    public function assertDeletable(User $user): void
    {
        if ($this->isOperationalAccount($user)) {
            throw new AccountDeletionBlockedException(
                'This account is linked to a business, driver, delivery partner or staff profile. Please contact support to close it.',
                'operational_account'
            );
        }

        if ($this->hasActiveOrders($user)) {
            throw new AccountDeletionBlockedException(
                'You have an order in progress. Please wait until it is delivered or cancel it before deleting your account.',
                'active_orders'
            );
        }

        if ($this->hasActiveRides($user)) {
            throw new AccountDeletionBlockedException(
                'You have a ride in progress. Please complete or cancel it before deleting your account.',
                'active_rides'
            );
        }

        if ($this->hasWalletBalance($user)) {
            throw new AccountDeletionBlockedException(
                'Your wallet still has a balance. Please use or withdraw it, or contact support, before deleting your account.',
                'wallet_balance'
            );
        }
    }

    private function isOperationalAccount(User $user): bool
    {
        if (($user->user_type ?? 'customer') !== 'customer') {
            return true;
        }

        if ($user->roles()->where('slug', '!=', 'customer')->exists()) {
            return true;
        }

        return $user->vendor()->exists()
            || $user->driver()->exists()
            || $user->deliveryPartner()->exists()
            || $user->staffVendors()->exists();
    }

    private function hasActiveOrders(User $user): bool
    {
        return Order::where('user_id', $user->id)
            ->get(['id', 'status', 'payment_method', 'payment_status', 'created_at'])
            ->contains(function (Order $order) {
                if (in_array(strtoupper((string) $order->status), self::TERMINAL_ORDER_STATUSES, true)) {
                    return false;
                }

                // A prepaid checkout that never paid and was abandoned never
                // reached a vendor; it must not block deletion forever.
                return ! ($order->isAwaitingOnlinePayment()
                    && $order->created_at
                    && $order->created_at->lt(now()->subMinutes(self::ABANDONED_PAYMENT_MINUTES)));
            });
    }

    private function hasActiveRides(User $user): bool
    {
        return Ride::where('user_id', $user->id)
            ->get(['id', 'status'])
            ->contains(fn (Ride $ride) => ! in_array(strtoupper((string) $ride->status), self::TERMINAL_RIDE_STATUSES, true));
    }

    private function hasWalletBalance(User $user): bool
    {
        return Wallet::where('user_id', $user->id)
            ->get(['id', 'balance', 'pending_balance'])
            ->contains(fn (Wallet $wallet) => bccomp((string) ($wallet->balance ?? '0'), '0', 2) !== 0
                || bccomp((string) ($wallet->pending_balance ?? '0'), '0', 2) !== 0);
    }

    private function deleteAvatarFile(?string $avatar): void
    {
        if (! $avatar || preg_match('#^https?://#i', $avatar)) {
            // Remote avatars (e.g. Google) are not ours to delete.
            return;
        }

        try {
            Storage::disk('public')->delete(ltrim($avatar, '/'));
        } catch (\Throwable $e) {
            Log::warning('Avatar file cleanup failed after account deletion', ['error' => $e->getMessage()]);
        }
    }
}
