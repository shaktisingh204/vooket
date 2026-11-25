<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Referral;
use App\Models\ReferralRule;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Customer Refer & Earn.
 *
 * Every customer has a referral code. A new customer who signs up with a
 * code (or applies one soon after joining, before ordering) gets a `pending`
 * referral carrying a snapshot of the rule in force. When their qualifying
 * delivered order lands inside the window, both customer wallets are
 * credited (WalletService REFERRAL credits keyed on the referral id, so a
 * reward can never be paid twice) and the referral becomes `rewarded`;
 * otherwise it `expires`.
 *
 * Fraud guards: a customer can be referred once (unique referee_id); a code
 * cannot be used by its owner, by an account sharing the referrer's phone
 * number or email, from the device the referrer joined from or one of their
 * registered devices, or from a device another referral already used. Those
 * referrals are recorded as `rejected` (an admin can restore them). Caps
 * limit how many rewards and how much one referrer can earn; past the cap the
 * referee is still rewarded and the referrer's share is skipped.
 */
class CustomerReferralService
{
    public const SHARE_BASE_URL = 'https://new.vooket.com/';

    public const APP_DEEP_LINK = 'vooket://auth/register';

    /**
     * wallet_transactions.type of a refer & earn reward credit.
     */
    public const WALLET_TYPE = 'REFERRAL';

    public function __construct(
        private WalletService $walletService,
        private AuditService $auditService,
        private NotificationDispatcher $notifications,
    ) {}

    /**
     * The user's referral code, generating one when the account has none.
     */
    public function ensureCode(User $user): string
    {
        if ($user->referral_code) {
            return $user->referral_code;
        }

        do {
            $code = strtoupper(Str::random(6));
        } while (User::withTrashed()->where('referral_code', $code)->exists());

        $user->forceFill(['referral_code' => $code])->save();

        return $code;
    }

    /**
     * @return array{web: string, app: string}
     */
    public function shareLinks(string $code): array
    {
        return [
            'web' => self::SHARE_BASE_URL.'?ref='.rawurlencode($code),
            'app' => self::APP_DEEP_LINK.'?ref='.rawurlencode($code),
        ];
    }

    /**
     * The active referrer behind a code, or null when the code is unknown.
     */
    public function referrerForCode(?string $code): ?User
    {
        $code = strtoupper(trim((string) $code));

        if ($code === '') {
            return null;
        }

        $referrer = User::where('referral_code', $code)->first();

        return $referrer && $referrer->isActive() ? $referrer : null;
    }

    /**
     * Reject a sign-up code that does not belong to an active account. A
     * paused programme ignores codes instead, so sign-up is never blocked.
     *
     * @throws ValidationException
     */
    public function assertCodeUsableAtSignup(?string $code): void
    {
        if (trim((string) $code) === '' || ! ReferralRule::customer()->is_active) {
            return;
        }

        if (! $this->referrerForCode($code)) {
            throw $this->invalid('This referral code is not valid.');
        }
    }

    /**
     * Record the referral for a customer who just signed up with a code.
     * Never throws: a referral problem must not fail the sign-up.
     */
    public function recordAtSignup(User $referee, ?string $code, ?string $deviceId = null, ?string $ip = null): ?Referral
    {
        if (trim((string) $code) === '') {
            return null;
        }

        try {
            return $this->record($referee, (string) $code, Referral::SOURCE_SIGNUP, $deviceId, $ip);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * A signed-in customer applies a code after joining (OTP / Google sign-up,
     * or the code was forgotten at sign-up).
     *
     * @throws ValidationException
     */
    public function apply(User $referee, string $code, ?string $deviceId = null, ?string $ip = null): Referral
    {
        $rule = ReferralRule::customer();

        if (Referral::where('referee_id', $referee->id)->exists() || $referee->referred_by) {
            throw $this->invalid('A referral code has already been applied to your account.');
        }

        $applyWithin = max(0, (int) $rule->apply_within_days);
        if ($referee->created_at && $referee->created_at->copy()->addDays($applyWithin)->isPast()) {
            throw $this->invalid("Referral codes can only be applied within {$applyWithin} days of joining.");
        }

        if ($this->deliveredOrders($referee->id)->exists()) {
            throw $this->invalid('Referral codes can only be applied before your first order.');
        }

        return $this->record($referee, $code, Referral::SOURCE_APPLIED, $deviceId, $ip);
    }

    /**
     * Whether a signed-in customer can still apply a code: the programme is
     * on, they were not referred, joined recently and have not ordered yet.
     */
    public function canApply(User $user): bool
    {
        $rule = ReferralRule::customer();

        return $rule->is_active
            && ! $user->referred_by
            && ! Referral::where('referee_id', $user->id)->exists()
            && (! $user->created_at || $user->created_at->copy()->addDays(max(0, (int) $rule->apply_within_days))->isFuture())
            && ! $this->deliveredOrders($user->id)->exists();
    }

    /**
     * @throws ValidationException
     */
    public function record(User $referee, string $code, string $source, ?string $deviceId = null, ?string $ip = null): Referral
    {
        $rule = ReferralRule::customer();

        if (! $rule->is_active) {
            throw $this->invalid('Refer & Earn is paused right now.');
        }

        $referrer = $this->referrerForCode($code);

        if (! $referrer) {
            throw $this->invalid('This referral code is not valid.');
        }

        if ($referrer->id === $referee->id) {
            throw $this->invalid('You cannot use your own referral code.');
        }

        $deviceId = $this->cleanDeviceId($deviceId);

        if ($deviceId !== null && ! $referee->signup_device_id) {
            $referee->forceFill(['signup_device_id' => $deviceId])->save();
        }

        $deviceId ??= $this->cleanDeviceId($referee->signup_device_id);
        $fraudReason = $this->fraudReason($referrer, $referee, $deviceId);

        try {
            $referral = DB::transaction(function () use ($referrer, $referee, $rule, $source, $deviceId, $ip, $fraudReason) {
                $referral = Referral::create([
                    'referrer_id' => $referrer->id,
                    'referee_id' => $referee->id,
                    'referral_code' => $referrer->referral_code,
                    'status' => $fraudReason ? Referral::STATUS_REJECTED : Referral::STATUS_PENDING,
                    'award_type' => 'wallet',
                    'award_amount' => Money::fromMajor($rule->referrer_reward)->major(),
                    'referrer_reward' => Money::fromMajor($rule->referrer_reward)->major(),
                    'referee_reward' => Money::fromMajor($rule->referee_reward)->major(),
                    'required_orders' => max(1, (int) $rule->min_orders_for_reward),
                    'min_order_amount' => Money::fromMajor($rule->min_order_amount_threshold ?? 0)->major(),
                    'source' => $source,
                    'device_id' => $deviceId,
                    'signup_ip' => $ip ? substr($ip, 0, 45) : null,
                    'expires_at' => now()->addDays(max(1, (int) $rule->window_days)),
                    'rejection_reason' => $fraudReason,
                ]);

                if (! $fraudReason) {
                    $referee->forceFill(['referred_by' => $referrer->id])->save();
                }

                return $referral;
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->invalid('A referral code has already been applied to your account.');
        }

        $this->auditService->log(
            action: $fraudReason ? 'customer_referral.blocked' : 'customer_referral.recorded',
            entityType: Referral::class,
            entityId: $referral->id,
            newValues: $referral->only(['referrer_id', 'referee_id', 'status', 'referrer_reward', 'referee_reward', 'source', 'rejection_reason']),
            description: $fraudReason
                ? "Customer referral blocked: {$fraudReason}"
                : "Customer #{$referee->id} referred by #{$referrer->id}",
            level: $fraudReason ? 'warning' : 'info',
        );

        if (! $fraudReason) {
            $this->notifications->notify($referrer->id, 'referral.customer_joined', [
                'friend_name' => $this->firstName($referee),
                'amount' => Money::fromMajor($referral->referrer_reward)->major(),
            ], ['reference' => ['referral', $referral->id]]);
        }

        return $referral->fresh();
    }

    /**
     * Re-check the pending referral of a customer who just had an order
     * delivered; credit both sides once it qualifies.
     */
    public function evaluateForReferee(int $refereeId): void
    {
        $referral = Referral::where('referee_id', $refereeId)->where('status', Referral::STATUS_PENDING)->first();

        if ($referral) {
            $this->evaluate($referral);
        }
    }

    public function evaluate(Referral $referral): Referral
    {
        if ($referral->status !== Referral::STATUS_PENDING) {
            return $referral;
        }

        $orders = $this->qualifyingOrders($referral)->orderBy('delivered_at')->orderBy('id')->limit(max(1, $referral->required_orders))->get(['id']);

        if ($orders->count() < max(1, $referral->required_orders)) {
            return $referral;
        }

        // Shared push devices only show up once both accounts have used the
        // app; check again before paying.
        $referrer = User::find($referral->referrer_id);
        $referee = User::find($referral->referee_id);

        if ($referrer && $referee && $this->sharesRegisteredDevice($referrer, $referee)) {
            $this->block($referral, 'The referred customer uses the same device as the referrer.');

            return $referral->fresh();
        }

        return $this->reward($referral, (int) $orders->last()->id);
    }

    /**
     * Credit both wallets, exactly once.
     *
     * @throws RuntimeException when the referral cannot be rewarded
     */
    public function reward(Referral $referral, ?int $orderId = null, ?User $admin = null): Referral
    {
        $rewarded = DB::transaction(function () use ($referral, $orderId, $admin) {
            $locked = Referral::whereKey($referral->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Referral not found.');
            }

            if ($locked->status === Referral::STATUS_REWARDED) {
                return null;
            }

            $allowed = $admin
                ? [Referral::STATUS_PENDING, Referral::STATUS_EXPIRED]
                : [Referral::STATUS_PENDING];

            if (! in_array($locked->status, $allowed, true)) {
                throw new RuntimeException("A {$locked->status} referral cannot be rewarded.");
            }

            // Locking the referrer serialises their rewards, so concurrent
            // deliveries cannot both slip under the cap.
            $referrer = User::whereKey($locked->referrer_id)->lockForUpdate()->first();
            $referee = User::find($locked->referee_id);

            if (! $referee) {
                throw new RuntimeException('The referred customer no longer exists.');
            }

            $refereeAmount = Money::fromMajor($locked->referee_reward);
            $referrerAmount = Money::fromMajor($locked->referrer_reward);
            $capped = false;

            // A banned or deleted referrer, or one past their cap, is not paid.
            if (! $referrer || ! $referrer->isActive()) {
                $referrerAmount = Money::zero();
            } elseif ($referrerAmount->isPositive()) {
                $allowedAmount = $this->referrerAllowance($referrer, $locked->id);

                if ($allowedAmount !== null && $allowedAmount->paise() < $referrerAmount->paise()) {
                    $referrerAmount = $allowedAmount;
                    $capped = true;
                }
            }

            $refereeTx = null;
            $referrerTx = null;

            if ($refereeAmount->isPositive()) {
                $refereeTx = $this->walletService->credit(
                    user: $referee,
                    walletType: 'customer',
                    amount: $refereeAmount->major(),
                    type: self::WALLET_TYPE,
                    referenceType: Referral::class,
                    referenceId: $locked->id,
                    description: 'Referral reward for joining with '.$this->firstName($referrer).'\'s code',
                    idempotencyKey: 'customer-referral:'.$locked->id.':referee',
                    meta: ['service' => 'referral', 'side' => 'referee'],
                );
            }

            if ($referrer && $referrerAmount->isPositive()) {
                $referrerTx = $this->walletService->credit(
                    user: $referrer,
                    walletType: 'customer',
                    amount: $referrerAmount->major(),
                    type: self::WALLET_TYPE,
                    referenceType: Referral::class,
                    referenceId: $locked->id,
                    description: 'Referral reward for inviting '.$this->firstName($referee),
                    idempotencyKey: 'customer-referral:'.$locked->id.':referrer',
                    meta: ['service' => 'referral', 'side' => 'referrer'],
                );
            }

            $before = $locked->only(['status']);

            $locked->forceFill([
                'status' => Referral::STATUS_REWARDED,
                'rewarded_at' => now(),
                'award_amount' => $referrerAmount->major(),
                'referrer_reward' => $referrerAmount->major(),
                'referrer_capped' => $capped,
                'qualifying_order_id' => $orderId ?? $locked->qualifying_order_id,
                'referee_transaction_id' => $refereeTx?->id,
                'referrer_transaction_id' => $referrerTx?->id,
                'reviewed_by' => $admin?->id ?? $locked->reviewed_by,
            ])->save();

            $this->auditService->log(
                action: 'customer_referral.rewarded',
                entityType: Referral::class,
                entityId: $locked->id,
                oldValues: $before,
                newValues: [
                    'status' => Referral::STATUS_REWARDED,
                    'referrer_reward' => $referrerAmount->major(),
                    'referee_reward' => $refereeAmount->major(),
                    'qualifying_order_id' => $locked->qualifying_order_id,
                ],
                description: $admin ? 'Customer referral rewarded by admin' : 'Customer referral rewarded after the first order',
                actor: $admin,
            );

            if ($refereeTx) {
                $this->notifications->notify($referee->id, 'referral.customer_reward_referee', [
                    'amount' => $refereeAmount->major(),
                ], ['reference' => ['referral', $locked->id]]);
            }

            if ($referrerTx) {
                $this->notifications->notify($referrer->id, 'referral.customer_reward_referrer', [
                    'amount' => $referrerAmount->major(),
                    'friend_name' => $this->firstName($referee),
                ], ['reference' => ['referral', $locked->id]]);
            }

            return $locked;
        });

        return ($rewarded ?? $referral)->fresh();
    }

    /**
     * Admin: reject a pending / expired referral (no reward is paid).
     */
    public function reject(Referral $referral, User $admin, string $reason): Referral
    {
        if (! in_array($referral->status, [Referral::STATUS_PENDING, Referral::STATUS_EXPIRED], true)) {
            throw new RuntimeException("A {$referral->status} referral cannot be rejected.");
        }

        return $this->block($referral, $reason, $admin);
    }

    /**
     * Admin: restore a rejected referral to pending (a fresh window starts
     * when the old one has passed) and re-evaluate it.
     */
    public function restore(Referral $referral, User $admin): Referral
    {
        if ($referral->status !== Referral::STATUS_REJECTED) {
            throw new RuntimeException("A {$referral->status} referral cannot be restored.");
        }

        $rule = ReferralRule::customer();
        $expiresAt = $referral->expires_at && $referral->expires_at->isFuture()
            ? $referral->expires_at
            : now()->addDays(max(1, (int) $rule->window_days));

        $referral->forceFill([
            'status' => Referral::STATUS_PENDING,
            'rejection_reason' => null,
            'expires_at' => $expiresAt,
            'reviewed_by' => $admin->id,
        ])->save();

        User::whereKey($referral->referee_id)->whereNull('referred_by')->update(['referred_by' => $referral->referrer_id]);

        $this->auditService->log(
            action: 'customer_referral.restored',
            entityType: Referral::class,
            entityId: $referral->id,
            oldValues: ['status' => Referral::STATUS_REJECTED],
            newValues: ['status' => Referral::STATUS_PENDING],
            description: 'Customer referral restored by admin',
            actor: $admin,
        );

        return $this->evaluate($referral->fresh());
    }

    /**
     * Close pending referrals whose window has passed: reward the ones that
     * qualified in time, expire the rest. Returns how many expired.
     */
    public function expireOverdue(): int
    {
        $expired = 0;

        Referral::where('status', Referral::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->lazyById(100)
            ->each(function (Referral $referral) use (&$expired) {
                try {
                    $referral = $this->evaluate($referral);
                } catch (\Throwable $e) {
                    Log::warning('customer_referral.evaluate_failed', ['referral_id' => $referral->id, 'error' => $e->getMessage()]);

                    return;
                }

                if ($referral->status !== Referral::STATUS_PENDING) {
                    return;
                }

                $updated = Referral::whereKey($referral->id)
                    ->where('status', Referral::STATUS_PENDING)
                    ->update(['status' => Referral::STATUS_EXPIRED, 'updated_at' => now()]);

                if ($updated) {
                    $expired++;
                    $this->auditService->log(
                        action: 'customer_referral.expired',
                        entityType: Referral::class,
                        entityId: $referral->id,
                        oldValues: ['status' => Referral::STATUS_PENDING],
                        newValues: ['status' => Referral::STATUS_EXPIRED],
                        description: 'Referral window ended before the referred customer completed a qualifying order',
                    );
                }
            });

        return $expired;
    }

    /**
     * Delivered, not refunded orders of the referee inside the window and
     * worth at least the minimum order value.
     *
     * @return Builder<Order>
     */
    public function qualifyingOrders(Referral $referral): Builder
    {
        return $this->deliveredOrders((int) $referral->referee_id)
            ->where('total_amount', '>=', Money::fromMajor($referral->min_order_amount ?? 0)->major())
            ->when($referral->created_at, fn (Builder $q) => $q->where('delivered_at', '>=', $referral->created_at))
            ->when($referral->expires_at, fn (Builder $q) => $q->where('delivered_at', '<=', $referral->expires_at));
    }

    /**
     * Totals for a referral query (admin register).
     *
     * @return array{total: int, pending: int, rewarded: int, expired: int, rejected: int, referrer_paid: string, referee_paid: string}
     */
    public function totals(Builder $query): array
    {
        $rows = (clone $query)
            ->selectRaw('status, COUNT(*) as aggregate_count, COALESCE(SUM(referrer_reward), 0) as referrer_amount, COALESCE(SUM(referee_reward), 0) as referee_amount')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $count = fn (string $status) => (int) ($rows[$status]->aggregate_count ?? 0);
        $rewarded = $rows[Referral::STATUS_REWARDED] ?? null;

        return [
            'total' => (int) $rows->sum('aggregate_count'),
            'pending' => $count(Referral::STATUS_PENDING),
            'rewarded' => $count(Referral::STATUS_REWARDED),
            'expired' => $count(Referral::STATUS_EXPIRED),
            'rejected' => $count(Referral::STATUS_REJECTED),
            'referrer_paid' => Money::fromMajor($rewarded->referrer_amount ?? 0)->major(),
            'referee_paid' => Money::fromMajor($rewarded->referee_amount ?? 0)->major(),
        ];
    }

    /**
     * How much more the referrer may earn under the caps, or null (no cap).
     */
    public function referrerAllowance(User $referrer, ?int $exceptReferralId = null): ?Money
    {
        $rule = ReferralRule::customer();
        $rewarded = Referral::where('referrer_id', $referrer->id)
            ->where('status', Referral::STATUS_REWARDED)
            ->when($exceptReferralId, fn (Builder $q, $id) => $q->whereKeyNot($id));

        $allowance = null;

        if ($rule->max_rewards_per_referrer !== null) {
            $paidCount = (clone $rewarded)->where('referrer_reward', '>', 0)->count();

            if ($paidCount >= (int) $rule->max_rewards_per_referrer) {
                return Money::zero();
            }
        }

        if ($rule->max_earnings_per_referrer !== null) {
            $earned = Money::fromMajor((string) ((clone $rewarded)->sum('referrer_reward') ?: 0));
            $left = Money::fromMajor($rule->max_earnings_per_referrer)->sub($earned);
            $allowance = $left->isPositive() ? $left : Money::zero();
        }

        return $allowance;
    }

    /**
     * @return Builder<Order>
     */
    private function deliveredOrders(int $userId): Builder
    {
        return Order::query()
            ->where('user_id', $userId)
            ->whereIn('status', ['DELIVERED', 'delivered'])
            ->whereNotNull('delivered_at')
            ->where(fn (Builder $q) => $q->whereNull('payment_status')->orWhereNotIn('payment_status', ['refunded', 'REFUNDED']));
    }

    /**
     * Why this referral must not pay, or null when it looks genuine.
     */
    private function fraudReason(User $referrer, User $referee, ?string $deviceId): ?string
    {
        $digits = function (?string $value): string {
            $d = preg_replace('/\D+/', '', (string) $value) ?? '';

            return strlen($d) > 10 ? substr($d, -10) : $d;
        };

        // Two customers swapping codes: the referrer was themselves referred
        // by this referee, so paying again would reward one acquisition twice.
        if ((int) $referrer->referred_by === (int) $referee->id
            || Referral::where('referrer_id', $referee->id)->where('referee_id', $referrer->id)->exists()) {
            return 'The referrer was themselves referred by this customer.';
        }

        if ($digits($referee->phone) !== '' && $digits($referee->phone) === $digits($referrer->phone)) {
            return 'The referred customer has the same phone number as the referrer.';
        }

        $email = strtolower(trim((string) $referee->email));
        if ($email !== '' && $email === strtolower(trim((string) $referrer->email))) {
            return 'The referred customer has the same email as the referrer.';
        }

        if ($deviceId !== null) {
            if ($deviceId === $this->cleanDeviceId($referrer->signup_device_id)
                || Referral::where('referee_id', $referrer->id)->where('device_id', $deviceId)->exists()
                || UserDevice::where('user_id', $referrer->id)->where('device_token', $deviceId)->exists()) {
                return 'The referred customer signed up on the referrer\'s device.';
            }

            if (Referral::where('device_id', $deviceId)->where('referee_id', '<>', $referee->id)->exists()) {
                return 'This device was already used for another referral.';
            }
        }

        if ($this->sharesRegisteredDevice($referrer, $referee)) {
            return 'The referred customer uses the same device as the referrer.';
        }

        return null;
    }

    private function sharesRegisteredDevice(User $referrer, User $referee): bool
    {
        $tokens = UserDevice::where('user_id', $referee->id)->pluck('device_token')->filter()->all();

        return $tokens !== [] && UserDevice::where('user_id', $referrer->id)->whereIn('device_token', $tokens)->exists();
    }

    private function block(Referral $referral, string $reason, ?User $admin = null): Referral
    {
        $before = $referral->only(['status']);

        $updated = Referral::whereKey($referral->id)
            ->whereIn('status', [Referral::STATUS_PENDING, Referral::STATUS_EXPIRED])
            ->update([
                'status' => Referral::STATUS_REJECTED,
                'rejection_reason' => substr($reason, 0, 500),
                'reviewed_by' => $admin?->id ?? $referral->reviewed_by,
                'updated_at' => now(),
            ]);

        if ($updated) {
            $this->auditService->log(
                action: 'customer_referral.rejected',
                entityType: Referral::class,
                entityId: $referral->id,
                oldValues: $before,
                newValues: ['status' => Referral::STATUS_REJECTED, 'rejection_reason' => $reason],
                description: $admin ? 'Customer referral rejected by admin' : 'Customer referral blocked by fraud checks',
                level: 'warning',
                actor: $admin,
            );
        }

        return $referral->fresh();
    }

    private function cleanDeviceId(?string $deviceId): ?string
    {
        $deviceId = trim((string) $deviceId);

        return $deviceId === '' ? null : substr($deviceId, 0, 100);
    }

    /**
     * The first name only: referral screens never show another customer's
     * full name or contact details.
     */
    public function firstName(?User $user): string
    {
        $name = trim((string) $user?->name);

        return $name === '' ? 'your friend' : (string) Str::of($name)->explode(' ')->first();
    }

    private function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['referral_code' => [$message]]);
    }
}
