<?php

namespace App\Services;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\FleetReferral;
use App\Models\FleetReferralRule;
use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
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
 * Partner / rider referral programme: approved delivery partners and riders
 * refer new delivery partners and riders.
 *
 * A new partner or rider who registers with a code (or whom an admin links
 * to one) gets a `pending` referral; when their profile is approved the
 * referral is `approved` and the qualifying window starts; once they have
 * completed the required deliveries (partner) or rides (rider) inside the
 * window the referral is `completed` and the referrer's partner / driver
 * wallet is credited the incentive (WalletService INCENTIVE, keyed on the
 * referral id, so it can never be paid twice).
 *
 * Abuse guards: the referrer must be an approved, active delivery partner or
 * rider; the referred person may not share the referrer's account, phone,
 * email, Aadhaar, licence or vehicle number; a profile can be referred only
 * once; only delivered orders (not refunded) and completed rides count.
 */
class FleetReferralService
{
    public function __construct(
        private WalletService $walletService,
        private AuditService $auditService,
        private NotificationDispatcher $notifications,
    ) {}

    /**
     * The type a user refers as (their approved fleet role), or null.
     */
    public function referrerTypeFor(User $user): ?string
    {
        if (! $user->isActive()) {
            return null;
        }

        if (DeliveryPartner::where('user_id', $user->id)->where('status', 'approved')->exists()) {
            return FleetReferralRule::TYPE_DELIVERY_PARTNER;
        }

        if (Driver::where('user_id', $user->id)->where('status', 'approved')->exists()) {
            return FleetReferralRule::TYPE_DRIVER;
        }

        return null;
    }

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
     * Resolve the referrer behind a code for a prospective partner / rider.
     *
     * @param  array{user_id?: int|null, phone?: string|null, email?: string|null, aadhar_number?: string|null, license_number?: string|null, vehicle_number?: string|null}  $candidate
     * @return array{0: User, 1: string, 2: FleetReferralRule}
     *
     * @throws ValidationException
     */
    public function resolveReferrer(string $code, string $referredType, array $candidate): array
    {
        if (! in_array($referredType, FleetReferralRule::TYPES, true)) {
            throw $this->invalid('Only delivery partners and riders can be referred with this code.');
        }

        $code = strtoupper(trim($code));
        $referrer = $code === '' ? null : User::where('referral_code', $code)->first();

        if (! $referrer) {
            throw $this->invalid('This referral code is not valid.');
        }

        $referrerType = $this->referrerTypeFor($referrer);

        if ($referrerType === null) {
            throw $this->invalid('This referral code cannot be used to refer a delivery partner or rider.');
        }

        $rule = FleetReferralRule::forType($referredType);

        if (! $rule->is_enabled) {
            throw $this->invalid('Referrals for this role are not open right now.');
        }

        if ($this->isSelfReferral($referrer, $candidate)) {
            throw $this->invalid('You cannot use your own referral code.');
        }

        return [$referrer, $referrerType, $rule];
    }

    /**
     * Record a referral for a newly registered (or admin-linked) partner.
     *
     * @throws ValidationException
     */
    public function record(DeliveryPartner|Driver $profile, string $code, string $source, ?User $actor = null): FleetReferral
    {
        $referredType = $profile instanceof Driver ? FleetReferralRule::TYPE_DRIVER : FleetReferralRule::TYPE_DELIVERY_PARTNER;

        if (FleetReferral::where('referred_type', $referredType)->where('referred_profile_id', $profile->id)->exists()) {
            throw $this->invalid('This partner has already been referred.');
        }

        [$referrer, $referrerType, $rule] = $this->resolveReferrer($code, $referredType, $this->candidateOf($profile));

        try {
            $referral = FleetReferral::create([
                'referrer_user_id' => $referrer->id,
                'referrer_type' => $referrerType,
                'referral_code' => $referrer->referral_code,
                'referred_type' => $referredType,
                'referred_profile_id' => $profile->id,
                'referred_user_id' => $profile->user_id,
                'status' => FleetReferral::STATUS_PENDING,
                'source' => $source,
                'incentive_amount' => Money::fromMajor($rule->incentive_amount)->major(),
                'required_jobs' => max(1, (int) $rule->min_completed_jobs),
                'window_days' => max(1, (int) $rule->window_days),
                'created_by' => $actor?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->invalid('This partner has already been referred.');
        }

        $this->auditService->log(
            action: 'fleet_referral.recorded',
            entityType: FleetReferral::class,
            entityId: $referral->id,
            newValues: $referral->only(['referrer_user_id', 'referrer_type', 'referred_type', 'referred_profile_id', 'incentive_amount', 'source']),
            description: "Referral recorded for {$referredType} #{$profile->id}",
            actor: $actor,
        );

        if ($profile->status === 'approved') {
            $this->markApproved($referral, $profile->reviewed_at ?? now());
        }

        return $referral->fresh();
    }

    /**
     * The referred partner / rider was approved: start the qualifying window.
     */
    public function profileApproved(DeliveryPartner|Driver $profile): void
    {
        $referral = FleetReferral::where('referred_type', $profile instanceof Driver ? FleetReferralRule::TYPE_DRIVER : FleetReferralRule::TYPE_DELIVERY_PARTNER)
            ->where('referred_profile_id', $profile->id)
            ->where('status', FleetReferral::STATUS_PENDING)
            ->first();

        if ($referral) {
            $this->markApproved($referral, $profile->reviewed_at ?? now());
        }
    }

    /**
     * Re-evaluate the approved referral of a referred profile, if any.
     */
    public function evaluateForProfile(string $referredType, int $profileId): void
    {
        $referral = FleetReferral::where('referred_type', $referredType)
            ->where('referred_profile_id', $profileId)
            ->where('status', FleetReferral::STATUS_APPROVED)
            ->first();

        if ($referral) {
            $this->evaluate($referral);
        }
    }

    public function evaluate(FleetReferral $referral): FleetReferral
    {
        if ($referral->status !== FleetReferral::STATUS_APPROVED) {
            return $referral;
        }

        $count = $this->qualifyingJobsCount($referral);

        if ($count !== $referral->qualifying_jobs) {
            $referral->forceFill(['qualifying_jobs' => $count])->save();
        }

        // A banned or deactivated referrer is not paid automatically.
        if ($count >= $referral->required_jobs && $referral->referrer?->isActive()) {
            return $this->complete($referral);
        }

        return $referral;
    }

    /**
     * Completed deliveries (partner) or rides (rider) inside the window,
     * not refunded, not ordered by the referrer or the referred partner.
     */
    public function qualifyingJobsCount(FleetReferral $referral): int
    {
        if (! $referral->approved_at) {
            return 0;
        }

        if ($referral->referred_type === FleetReferralRule::TYPE_DRIVER) {
            return Ride::query()
                ->where('driver_id', $referral->referred_profile_id)
                ->where('status', Ride::STATUS_COMPLETED)
                ->whereRaw('COALESCE(trip_completed_at, updated_at) >= ?', [$referral->approved_at])
                ->when($referral->expires_at, fn (Builder $q) => $q->whereRaw('COALESCE(trip_completed_at, updated_at) <= ?', [$referral->expires_at]))
                ->whereNotIn('user_id', $this->excludedCustomers($referral))
                ->count();
        }

        return Order::query()
            ->where('delivery_partner_id', $referral->referred_profile_id)
            ->whereIn('status', ['DELIVERED', 'delivered'])
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '>=', $referral->approved_at)
            ->when($referral->expires_at, fn (Builder $q) => $q->where('delivered_at', '<=', $referral->expires_at))
            ->whereNotIn('user_id', $this->excludedCustomers($referral))
            ->where(fn (Builder $q) => $q->whereNull('payment_status')->orWhereNotIn('payment_status', ['refunded', 'REFUNDED']))
            ->count();
    }

    /**
     * Jobs for these customer accounts never count: the referrer's own and
     * the referred partner's own orders / rides.
     *
     * @return list<int>
     */
    private function excludedCustomers(FleetReferral $referral): array
    {
        return array_values(array_filter([(int) $referral->referrer_user_id, (int) $referral->referred_user_id]));
    }

    /**
     * Complete the referral and credit the incentive, exactly once.
     *
     * @throws RuntimeException when the referral cannot be completed
     */
    public function complete(FleetReferral $referral, ?User $admin = null): FleetReferral
    {
        $completed = DB::transaction(function () use ($referral, $admin) {
            $locked = FleetReferral::whereKey($referral->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Referral not found.');
            }

            if ($locked->status === FleetReferral::STATUS_COMPLETED) {
                return null;
            }

            $allowed = $admin
                ? [FleetReferral::STATUS_APPROVED, FleetReferral::STATUS_EXPIRED]
                : [FleetReferral::STATUS_APPROVED];

            if (! in_array($locked->status, $allowed, true)) {
                throw new RuntimeException("A {$locked->status} referral cannot be completed.");
            }

            $referrer = User::find($locked->referrer_user_id);

            if (! $referrer) {
                throw new RuntimeException('The referrer account no longer exists.');
            }

            $amount = Money::fromMajor($locked->incentive_amount);
            $name = $locked->referredUser?->name ?? 'a new partner';
            $transaction = null;

            if ($amount->isPositive()) {
                $transaction = $this->walletService->credit(
                    user: $referrer,
                    walletType: $locked->referrer_type === FleetReferralRule::TYPE_DRIVER ? 'driver' : 'delivery_partner',
                    amount: $amount->major(),
                    type: 'INCENTIVE',
                    referenceType: FleetReferral::class,
                    referenceId: $locked->id,
                    description: "Referral incentive for {$name}",
                    idempotencyKey: 'fleet-referral:'.$locked->id,
                    meta: [
                        'service' => 'referral',
                        'referrer_type' => $locked->referrer_type,
                        'referred_type' => $locked->referred_type,
                        'referred_profile_id' => $locked->referred_profile_id,
                    ],
                );
            }

            $before = $locked->only(['status', 'qualifying_jobs']);

            $locked->forceFill([
                'status' => FleetReferral::STATUS_COMPLETED,
                'completed_at' => now(),
                'wallet_transaction_id' => $transaction?->id,
                'reviewed_by' => $admin?->id ?? $locked->reviewed_by,
            ])->save();

            $this->auditService->log(
                action: 'fleet_referral.completed',
                entityType: FleetReferral::class,
                entityId: $locked->id,
                oldValues: $before,
                newValues: ['status' => FleetReferral::STATUS_COMPLETED, 'incentive_amount' => $amount->major(), 'wallet_transaction_id' => $transaction?->id],
                description: $admin ? 'Referral completed by admin' : 'Referral completed automatically',
                actor: $admin,
            );

            $this->notifications->notify($referrer->id, 'referral.fleet_completed', [
                'partner_name' => $name,
                'amount' => $amount->major(),
            ], ['reference' => ['fleet_referral', $locked->id]]);

            return $locked;
        });

        return ($completed ?? $referral)->fresh();
    }

    /**
     * Manual approval by an admin (pending or previously rejected referral).
     */
    public function approve(FleetReferral $referral, User $admin): FleetReferral
    {
        if (! in_array($referral->status, [FleetReferral::STATUS_PENDING, FleetReferral::STATUS_REJECTED], true)) {
            throw new RuntimeException("A {$referral->status} referral cannot be approved.");
        }

        $referral->forceFill(['rejected_at' => null, 'rejection_reason' => null, 'reviewed_by' => $admin->id])->save();

        return $this->markApproved($referral, now(), $admin);
    }

    public function reject(FleetReferral $referral, User $admin, string $reason): FleetReferral
    {
        return DB::transaction(function () use ($referral, $admin, $reason) {
            $locked = FleetReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [FleetReferral::STATUS_COMPLETED, FleetReferral::STATUS_REJECTED], true)) {
                throw new RuntimeException("A {$locked->status} referral cannot be rejected.");
            }

            $before = $locked->only(['status']);

            $locked->forceFill([
                'status' => FleetReferral::STATUS_REJECTED,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
                'reviewed_by' => $admin->id,
            ])->save();

            $this->auditService->log(
                action: 'fleet_referral.rejected',
                entityType: FleetReferral::class,
                entityId: $locked->id,
                oldValues: $before,
                newValues: ['status' => FleetReferral::STATUS_REJECTED, 'rejection_reason' => $reason],
                description: 'Referral rejected by admin',
                level: 'warning',
                actor: $admin,
            );

            $this->notifications->notify($locked->referrer_user_id, 'referral.fleet_rejected', [
                'partner_name' => $locked->referredUser?->name ?? 'The partner',
                'reason' => $reason,
            ], ['reference' => ['fleet_referral', $locked->id]]);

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

        FleetReferral::where('status', FleetReferral::STATUS_APPROVED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->lazyById(100)
            ->each(function (FleetReferral $referral) use (&$expired) {
                try {
                    $referral = $this->evaluate($referral);
                } catch (\Throwable $e) {
                    Log::warning('fleet_referral.evaluate_failed', ['referral_id' => $referral->id, 'error' => $e->getMessage()]);

                    return;
                }

                if ($referral->status !== FleetReferral::STATUS_APPROVED || $referral->qualifying_jobs >= $referral->required_jobs) {
                    return;
                }

                $updated = FleetReferral::whereKey($referral->id)
                    ->where('status', FleetReferral::STATUS_APPROVED)
                    ->update(['status' => FleetReferral::STATUS_EXPIRED, 'updated_at' => now()]);

                if ($updated) {
                    $expired++;
                    $this->auditService->log(
                        action: 'fleet_referral.expired',
                        entityType: FleetReferral::class,
                        entityId: $referral->id,
                        oldValues: ['status' => FleetReferral::STATUS_APPROVED],
                        newValues: ['status' => FleetReferral::STATUS_EXPIRED, 'qualifying_jobs' => $referral->qualifying_jobs],
                        description: 'Referral window ended before the qualifying jobs were reached',
                    );
                }
            });

        return $expired;
    }

    /**
     * Totals for a referral query.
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
            'pending' => $count(FleetReferral::STATUS_PENDING),
            'approved' => $count(FleetReferral::STATUS_APPROVED),
            'completed' => $count(FleetReferral::STATUS_COMPLETED),
            'rejected' => $count(FleetReferral::STATUS_REJECTED),
            'expired' => $count(FleetReferral::STATUS_EXPIRED),
            'total_earned' => $amount(FleetReferral::STATUS_COMPLETED)->major(),
            'pending_incentive' => $amount(FleetReferral::STATUS_PENDING)->add($amount(FleetReferral::STATUS_APPROVED))->major(),
        ];
    }

    private function markApproved(FleetReferral $referral, \DateTimeInterface $approvedAt, ?User $admin = null): FleetReferral
    {
        $approvedAt = Carbon::instance($approvedAt);
        $previousStatus = $referral->status;

        $updated = FleetReferral::whereKey($referral->id)
            ->whereIn('status', [FleetReferral::STATUS_PENDING, FleetReferral::STATUS_REJECTED])
            ->update([
                'status' => FleetReferral::STATUS_APPROVED,
                'approved_at' => $approvedAt,
                'expires_at' => $approvedAt->copy()->addDays(max(1, (int) $referral->window_days)),
                'updated_at' => now(),
            ]);

        $referral = $referral->fresh();

        if (! $updated) {
            return $referral;
        }

        $this->auditService->log(
            action: 'fleet_referral.approved',
            entityType: FleetReferral::class,
            entityId: $referral->id,
            oldValues: ['status' => $previousStatus],
            newValues: ['status' => FleetReferral::STATUS_APPROVED, 'expires_at' => $referral->expires_at?->toIso8601String()],
            description: $admin ? 'Referral approved by admin' : 'Referral approved: referred partner approved',
            actor: $admin,
        );

        $this->notifications->notify($referral->referrer_user_id, 'referral.fleet_approved', [
            'partner_name' => $referral->referredUser?->name ?? 'Your referred partner',
            'amount' => Money::fromMajor($referral->incentive_amount)->major(),
            'required_jobs' => $referral->required_jobs,
            'jobs_label' => $referral->referred_type === FleetReferralRule::TYPE_DRIVER ? 'rides' : 'deliveries',
            'window_days' => $referral->window_days,
        ], ['reference' => ['fleet_referral', $referral->id]]);

        return $this->evaluate($referral);
    }

    /**
     * @return array{user_id: int|null, phone: string|null, email: string|null, aadhar_number: string|null, license_number: string|null, vehicle_number: string|null}
     */
    private function candidateOf(DeliveryPartner|Driver $profile): array
    {
        $user = User::find($profile->user_id);

        return [
            'user_id' => $profile->user_id,
            'phone' => $user?->phone,
            'email' => $user?->email,
            'aadhar_number' => $profile->aadhar_number,
            'license_number' => $profile->license_number,
            'vehicle_number' => $profile->vehicle_number,
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function isSelfReferral(User $referrer, array $candidate): bool
    {
        if (! empty($candidate['user_id']) && (int) $candidate['user_id'] === $referrer->id) {
            return true;
        }

        $digits = fn (mixed $value): string => (function (string $d): string {
            return strlen($d) > 10 ? substr($d, -10) : $d;
        })(preg_replace('/\D+/', '', (string) $value) ?? '');
        $plain = fn (mixed $value): string => strtoupper(preg_replace('/[\s-]+/', '', trim((string) $value)) ?? '');

        if ($digits($candidate['phone'] ?? '') !== '' && $digits($candidate['phone'] ?? '') === $digits($referrer->phone)) {
            return true;
        }

        $email = strtolower(trim((string) ($candidate['email'] ?? '')));
        if ($email !== '' && $email === strtolower(trim((string) $referrer->email))) {
            return true;
        }

        $profiles = array_filter([
            DeliveryPartner::where('user_id', $referrer->id)->first(),
            Driver::where('user_id', $referrer->id)->first(),
        ]);

        foreach ($profiles as $profile) {
            foreach (['aadhar_number', 'license_number', 'vehicle_number'] as $field) {
                $mine = $plain($profile->{$field} ?? '');
                $theirs = $plain($candidate[$field] ?? '');

                if ($mine !== '' && $mine === $theirs) {
                    return true;
                }
            }
        }

        return false;
    }

    private function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['referral_code' => [$message]]);
    }
}
