<?php

namespace App\Services;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorReferral;
use App\Models\VendorReferralRule;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Restaurant / store referral programme.
 *
 * Approved vendors, delivery partners and riders share their user referral
 * code. A new vendor that registers with it (or that an admin onboards with
 * it) gets a `pending` referral; when the vendor is approved the referral is
 * `approved` and the qualifying window starts; once the vendor has delivered
 * the required number of orders inside the window the referral is
 * `completed` and the referrer's wallet is credited the incentive
 * (WalletService, INCENTIVE: Dr platform_expense / Cr {type}_wallet). The
 * wallet credit is keyed on the referral id, so it can never be paid twice.
 *
 * Abuse guards: a referrer must be an approved, active profile of an enabled
 * type; the referred vendor may not share the referrer's account, phone,
 * email, PAN or GST number; a vendor can be referred only once; qualifying
 * orders exclude refunded orders and orders placed by the referrer or the
 * vendor's own owner account.
 */
class VendorReferralService
{
    public function __construct(
        private WalletService $walletService,
        private AuditService $auditService,
        private NotificationDispatcher $notifications,
    ) {}

    /**
     * The referrer type a user refers as, or null when the user has no
     * approved, active vendor / delivery partner / driver profile.
     */
    public function referrerTypeFor(User $user): ?string
    {
        if (! $user->isActive()) {
            return null;
        }

        // Platform-operated dark stores are not referrers.
        if (Vendor::where('user_id', $user->id)->where('status', 'approved')->where(fn (Builder $q) => $q->whereNull('is_dark_store')->orWhere('is_dark_store', false))->exists()) {
            return VendorReferralRule::TYPE_VENDOR;
        }

        if (DeliveryPartner::where('user_id', $user->id)->where('status', 'approved')->exists()) {
            return VendorReferralRule::TYPE_DELIVERY_PARTNER;
        }

        if (Driver::where('user_id', $user->id)->where('status', 'approved')->exists()) {
            return VendorReferralRule::TYPE_DRIVER;
        }

        return null;
    }

    /**
     * The user's referral code, generating one for accounts created without
     * it (for example vendors onboarded by an admin).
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
     * Resolve the referrer behind a code for a prospective vendor, rejecting
     * unknown codes, ineligible referrers, disabled types and self-referrals.
     *
     * @param  array{user_id?: int|null, phone?: string|null, email?: string|null, pan_number?: string|null, gst_number?: string|null, extra_phones?: list<string>, extra_emails?: list<string>}  $candidate
     * @return array{0: User, 1: string, 2: VendorReferralRule}
     *
     * @throws ValidationException
     */
    public function resolveReferrer(string $code, array $candidate): array
    {
        $code = strtoupper(trim($code));

        $referrer = $code === '' ? null : User::where('referral_code', $code)->first();

        if (! $referrer) {
            throw $this->invalid('This referral code is not valid.');
        }

        $type = $this->referrerTypeFor($referrer);

        if ($type === null) {
            throw $this->invalid('This referral code cannot be used to refer a restaurant or store.');
        }

        $rule = VendorReferralRule::forType($type);

        if (! $rule->is_enabled) {
            throw $this->invalid('Referrals from this partner type are not open right now.');
        }

        if ($this->isSelfReferral($referrer, $type, $candidate)) {
            throw $this->invalid('You cannot use your own referral code.');
        }

        return [$referrer, $type, $rule];
    }

    /**
     * Record a referral for a newly registered or onboarded vendor.
     *
     * @throws ValidationException
     */
    public function record(Vendor $vendor, string $code, string $source, ?User $actor = null): VendorReferral
    {
        if ($vendor->is_dark_store) {
            throw $this->invalid('Platform-operated dark stores cannot be referred.');
        }

        if (VendorReferral::where('referred_vendor_id', $vendor->id)->exists()) {
            throw $this->invalid('This restaurant has already been referred.');
        }

        [$referrer, $type, $rule] = $this->resolveReferrer($code, $this->candidateOf($vendor));

        try {
            $referral = VendorReferral::create([
                'referrer_user_id' => $referrer->id,
                'referrer_type' => $type,
                'referral_code' => $referrer->referral_code,
                'referred_vendor_id' => $vendor->id,
                'referred_user_id' => $vendor->user_id,
                'status' => VendorReferral::STATUS_PENDING,
                'source' => $source,
                'incentive_amount' => Money::fromMajor($rule->incentive_amount)->major(),
                'required_orders' => max(1, (int) $rule->min_delivered_orders),
                'window_days' => max(1, (int) $rule->window_days),
                'created_by' => $actor?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->invalid('This restaurant has already been referred.');
        }

        $this->auditService->log(
            action: 'vendor_referral.recorded',
            entityType: VendorReferral::class,
            entityId: $referral->id,
            newValues: $referral->only(['referrer_user_id', 'referrer_type', 'referred_vendor_id', 'incentive_amount', 'source']),
            description: "Referral recorded for vendor #{$vendor->id}",
            actor: $actor,
        );

        if ($vendor->status === 'approved') {
            $this->markApproved($referral, $vendor->approved_at ?? now());
        }

        return $referral->fresh();
    }

    /**
     * The referred vendor was approved: start the qualifying window.
     */
    public function vendorApproved(Vendor $vendor): void
    {
        $referral = VendorReferral::where('referred_vendor_id', $vendor->id)
            ->where('status', VendorReferral::STATUS_PENDING)
            ->first();

        if ($referral) {
            $this->markApproved($referral, $vendor->approved_at ?? now());
        }
    }

    /**
     * Re-count the qualifying orders of the vendor's approved referral and
     * complete it when the condition is met. Safe to call on every delivery.
     */
    public function evaluateForVendor(int $vendorId): void
    {
        $referral = VendorReferral::where('referred_vendor_id', $vendorId)
            ->where('status', VendorReferral::STATUS_APPROVED)
            ->first();

        if ($referral) {
            $this->evaluate($referral);
        }
    }

    public function evaluate(VendorReferral $referral): VendorReferral
    {
        if ($referral->status !== VendorReferral::STATUS_APPROVED) {
            return $referral;
        }

        $count = $this->qualifyingOrdersCount($referral);

        if ($count !== $referral->qualifying_orders) {
            $referral->forceFill(['qualifying_orders' => $count])->save();
        }

        // A banned or deactivated referrer is not paid automatically; an
        // admin can still complete (or reject) the referral by hand.
        if ($count >= $referral->required_orders && $referral->referrer?->isActive()) {
            return $this->complete($referral);
        }

        return $referral;
    }

    /**
     * Delivered orders that count towards the referral: inside the window,
     * not refunded, not placed by the referrer or the vendor's own account.
     */
    public function qualifyingOrdersCount(VendorReferral $referral): int
    {
        if (! $referral->approved_at) {
            return 0;
        }

        $excludedCustomers = array_values(array_filter([$referral->referrer_user_id, $referral->referred_user_id]));

        return Order::query()
            ->where('vendor_id', $referral->referred_vendor_id)
            ->whereIn('status', ['DELIVERED', 'delivered'])
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '>=', $referral->approved_at)
            ->when($referral->expires_at, fn (Builder $q) => $q->where('delivered_at', '<=', $referral->expires_at))
            ->when($excludedCustomers !== [], fn (Builder $q) => $q->whereNotIn('user_id', $excludedCustomers))
            ->where(fn (Builder $q) => $q->whereNull('payment_status')->orWhereNotIn('payment_status', ['refunded', 'REFUNDED']))
            ->count();
    }

    /**
     * Complete the referral and credit the incentive, exactly once.
     *
     * @throws RuntimeException when the referral cannot be completed
     */
    public function complete(VendorReferral $referral, ?User $admin = null): VendorReferral
    {
        $completed = DB::transaction(function () use ($referral, $admin) {
            $locked = VendorReferral::whereKey($referral->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Referral not found.');
            }

            if ($locked->status === VendorReferral::STATUS_COMPLETED) {
                return null;
            }

            $allowed = $admin
                ? [VendorReferral::STATUS_APPROVED, VendorReferral::STATUS_EXPIRED]
                : [VendorReferral::STATUS_APPROVED];

            if (! in_array($locked->status, $allowed, true)) {
                throw new RuntimeException("A {$locked->status} referral cannot be completed.");
            }

            $referrer = User::find($locked->referrer_user_id);

            if (! $referrer) {
                throw new RuntimeException('The referrer account no longer exists.');
            }

            $amount = Money::fromMajor($locked->incentive_amount);
            $vendorName = $locked->referredVendor?->business_name ?? "vendor #{$locked->referred_vendor_id}";
            $transaction = null;

            if ($amount->isPositive()) {
                $transaction = $this->walletService->credit(
                    user: $referrer,
                    walletType: VendorReferral::walletTypeFor($locked->referrer_type),
                    amount: $amount->major(),
                    type: 'INCENTIVE',
                    referenceType: VendorReferral::class,
                    referenceId: $locked->id,
                    description: "Referral incentive for {$vendorName}",
                    idempotencyKey: 'vendor-referral:'.$locked->id,
                    meta: [
                        'service' => 'referral',
                        'referrer_type' => $locked->referrer_type,
                        'referred_vendor_id' => $locked->referred_vendor_id,
                    ],
                );
            }

            $before = $locked->only(['status', 'qualifying_orders']);

            $locked->forceFill([
                'status' => VendorReferral::STATUS_COMPLETED,
                'completed_at' => now(),
                'wallet_transaction_id' => $transaction?->id,
                'reviewed_by' => $admin?->id ?? $locked->reviewed_by,
            ])->save();

            $this->auditService->log(
                action: 'vendor_referral.completed',
                entityType: VendorReferral::class,
                entityId: $locked->id,
                oldValues: $before,
                newValues: ['status' => VendorReferral::STATUS_COMPLETED, 'incentive_amount' => $amount->major(), 'wallet_transaction_id' => $transaction?->id],
                description: $admin ? 'Referral completed by admin' : 'Referral completed automatically',
                actor: $admin,
            );

            $this->notifications->notify($referrer->id, 'referral.vendor_completed', [
                'restaurant_name' => $vendorName,
                'amount' => $amount->major(),
            ], ['reference' => ['vendor_referral', $locked->id]]);

            return $locked;
        });

        return ($completed ?? $referral)->fresh();
    }

    /**
     * Manual approval by an admin (pending or previously rejected referral).
     */
    public function approve(VendorReferral $referral, User $admin): VendorReferral
    {
        if (! in_array($referral->status, [VendorReferral::STATUS_PENDING, VendorReferral::STATUS_REJECTED], true)) {
            throw new RuntimeException("A {$referral->status} referral cannot be approved.");
        }

        $referral->forceFill(['rejected_at' => null, 'rejection_reason' => null, 'reviewed_by' => $admin->id])->save();

        return $this->markApproved($referral, now(), $admin);
    }

    public function reject(VendorReferral $referral, User $admin, string $reason): VendorReferral
    {
        return DB::transaction(function () use ($referral, $admin, $reason) {
            $locked = VendorReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [VendorReferral::STATUS_COMPLETED, VendorReferral::STATUS_REJECTED], true)) {
                throw new RuntimeException("A {$locked->status} referral cannot be rejected.");
            }

            $before = $locked->only(['status']);

            $locked->forceFill([
                'status' => VendorReferral::STATUS_REJECTED,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
                'reviewed_by' => $admin->id,
            ])->save();

            $this->auditService->log(
                action: 'vendor_referral.rejected',
                entityType: VendorReferral::class,
                entityId: $locked->id,
                oldValues: $before,
                newValues: ['status' => VendorReferral::STATUS_REJECTED, 'rejection_reason' => $reason],
                description: 'Referral rejected by admin',
                level: 'warning',
                actor: $admin,
            );

            $this->notifications->notify($locked->referrer_user_id, 'referral.vendor_rejected', [
                'restaurant_name' => $locked->referredVendor?->business_name ?? 'The restaurant',
                'reason' => $reason,
            ], ['reference' => ['vendor_referral', $locked->id]]);

            return $locked->fresh();
        });
    }

    /**
     * Close approved referrals whose window has passed: complete the ones
     * that qualified in time, expire the rest. Returns how many expired.
     */
    public function expireOverdue(): int
    {
        $expired = 0;

        VendorReferral::where('status', VendorReferral::STATUS_APPROVED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            // By id, not by offset: rows leave this result set as they are processed.
            ->lazyById(100)
            ->each(function (VendorReferral $referral) use (&$expired) {
                try {
                    $referral = $this->evaluate($referral);
                } catch (\Throwable $e) {
                    Log::warning('vendor_referral.evaluate_failed', ['referral_id' => $referral->id, 'error' => $e->getMessage()]);

                    return;
                }

                if ($referral->status !== VendorReferral::STATUS_APPROVED) {
                    return;
                }

                // Qualified, but the referrer is not active: leave it for an admin.
                if ($referral->qualifying_orders >= $referral->required_orders) {
                    return;
                }

                $updated = VendorReferral::whereKey($referral->id)
                    ->where('status', VendorReferral::STATUS_APPROVED)
                    ->update(['status' => VendorReferral::STATUS_EXPIRED, 'updated_at' => now()]);

                if ($updated) {
                    $expired++;
                    $this->auditService->log(
                        action: 'vendor_referral.expired',
                        entityType: VendorReferral::class,
                        entityId: $referral->id,
                        oldValues: ['status' => VendorReferral::STATUS_APPROVED],
                        newValues: ['status' => VendorReferral::STATUS_EXPIRED, 'qualifying_orders' => $referral->qualifying_orders],
                        description: 'Referral window ended before the qualifying orders were reached',
                    );
                }
            });

        return $expired;
    }

    /**
     * Per-referrer totals for a referral query.
     *
     * @return array{total: int, pending: int, approved: int, completed: int, rejected: int, expired: int, total_earned: string, pending_incentive: string}
     */
    public function totals(Builder $query): array
    {
        $rows = (clone $query)
            ->selectRaw('status, COUNT(*) as aggregate_count, COALESCE(SUM(incentive_amount), 0) as aggregate_amount')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $count = fn (string $status) => (int) ($rows[$status]->aggregate_count ?? 0);
        $amount = fn (string $status) => Money::fromMajor($rows[$status]->aggregate_amount ?? 0);

        return [
            'total' => (int) $rows->sum('aggregate_count'),
            'pending' => $count(VendorReferral::STATUS_PENDING),
            'approved' => $count(VendorReferral::STATUS_APPROVED),
            'completed' => $count(VendorReferral::STATUS_COMPLETED),
            'rejected' => $count(VendorReferral::STATUS_REJECTED),
            'expired' => $count(VendorReferral::STATUS_EXPIRED),
            'total_earned' => $amount(VendorReferral::STATUS_COMPLETED)->major(),
            'pending_incentive' => $amount(VendorReferral::STATUS_PENDING)->add($amount(VendorReferral::STATUS_APPROVED))->major(),
        ];
    }

    private function markApproved(VendorReferral $referral, \DateTimeInterface $approvedAt, ?User $admin = null): VendorReferral
    {
        $approvedAt = Carbon::instance($approvedAt);
        $previousStatus = $referral->status;

        $updated = VendorReferral::whereKey($referral->id)
            ->whereIn('status', [VendorReferral::STATUS_PENDING, VendorReferral::STATUS_REJECTED])
            ->update([
                'status' => VendorReferral::STATUS_APPROVED,
                'approved_at' => $approvedAt,
                'expires_at' => $approvedAt->copy()->addDays(max(1, (int) $referral->window_days)),
                'updated_at' => now(),
            ]);

        $referral = $referral->fresh();

        if (! $updated) {
            return $referral;
        }

        $this->auditService->log(
            action: 'vendor_referral.approved',
            entityType: VendorReferral::class,
            entityId: $referral->id,
            oldValues: ['status' => $previousStatus],
            newValues: ['status' => VendorReferral::STATUS_APPROVED, 'expires_at' => $referral->expires_at?->toIso8601String()],
            description: $admin ? 'Referral approved by admin' : 'Referral approved: referred vendor approved',
            actor: $admin,
        );

        $this->notifications->notify($referral->referrer_user_id, 'referral.vendor_approved', [
            'restaurant_name' => $referral->referredVendor?->business_name ?? 'Your referred restaurant',
            'amount' => Money::fromMajor($referral->incentive_amount)->major(),
            'required_orders' => $referral->required_orders,
            'window_days' => $referral->window_days,
        ], ['reference' => ['vendor_referral', $referral->id]]);

        return $this->evaluate($referral);
    }

    /**
     * @return array{user_id: int|null, phone: string|null, email: string|null, pan_number: string|null, gst_number: string|null, extra_phones: list<string>, extra_emails: list<string>}
     */
    private function candidateOf(Vendor $vendor): array
    {
        $user = $vendor->user;

        return [
            'user_id' => $vendor->user_id,
            'phone' => $vendor->phone ?? $user?->phone,
            'email' => $vendor->email ?? $user?->email,
            'pan_number' => $vendor->pan_number,
            'gst_number' => $vendor->gst_number,
            'extra_phones' => array_filter([$user?->phone]),
            'extra_emails' => array_filter([$user?->email]),
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function isSelfReferral(User $referrer, string $type, array $candidate): bool
    {
        if (! empty($candidate['user_id']) && (int) $candidate['user_id'] === $referrer->id) {
            return true;
        }

        $referrerVendor = $type === VendorReferralRule::TYPE_VENDOR ? Vendor::where('user_id', $referrer->id)->first() : null;

        $referrerPhones = $this->normalisedSet([$referrer->phone, $referrerVendor?->phone], fn ($v) => $this->digits($v));
        $referrerEmails = $this->normalisedSet([$referrer->email, $referrerVendor?->email], fn ($v) => strtolower(trim((string) $v)));

        $candidatePhones = $this->normalisedSet(array_merge([$candidate['phone'] ?? null], (array) ($candidate['extra_phones'] ?? [])), fn ($v) => $this->digits($v));
        $candidateEmails = $this->normalisedSet(array_merge([$candidate['email'] ?? null], (array) ($candidate['extra_emails'] ?? [])), fn ($v) => strtolower(trim((string) $v)));

        if (array_intersect($referrerPhones, $candidatePhones) !== [] || array_intersect($referrerEmails, $candidateEmails) !== []) {
            return true;
        }

        if ($referrerVendor) {
            foreach (['pan_number', 'gst_number'] as $field) {
                $mine = strtoupper(trim((string) $referrerVendor->{$field}));
                $theirs = strtoupper(trim((string) ($candidate[$field] ?? '')));

                if ($mine !== '' && $mine === $theirs) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    private function normalisedSet(array $values, callable $normalise): array
    {
        return array_values(array_unique(array_filter(array_map($normalise, $values), fn ($v) => $v !== '')));
    }

    /**
     * Last ten digits of a phone number, so +91 / 0 prefixes compare equal.
     */
    private function digits(mixed $value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    private function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['referral_code' => [$message]]);
    }
}
