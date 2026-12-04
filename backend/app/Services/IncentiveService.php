<?php

namespace App\Services;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\IncentiveAwardEvent;
use App\Models\IncentiveRule;
use App\Models\Order;
use App\Models\PartnerShiftBooking;
use App\Models\Ride;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * R4-9c: evaluate admin-configured {@see IncentiveRule} rows against a
 * completion event and credit the partner's wallet when a threshold has
 * just been crossed. Idempotent per (rule, subject, window bucket) so
 * re-dispatching the same completion event never double-awards.
 */
class IncentiveService
{
    public function __construct(private readonly WalletService $wallet) {}

    /**
     * React to one completed order/ride for a partner/driver. Walks every
     * active {@see IncentiveRule} that matches the service (+ optional
     * zone) and awards the bonus when the subject's count for the rule's
     * daily window has just reached the threshold.
     */
    public function evaluateForCompletion(User $subject, string $partyType, string $service, ?int $zoneId, ?Carbon $completedAt = null): array
    {
        $completedAt = $completedAt ?? now();
        $today = $completedAt->copy()->startOfDay();
        $windowBucket = $today->toDateString();

        $subjectId = $this->resolveSubjectId($subject, $partyType);

        if ($subjectId === null) {
            return [];
        }

        $rules = IncentiveRule::query()
            ->where('is_active', true)
            ->where('service', $service)
            ->where('trigger', IncentiveRule::TRIGGER_ORDERS_COMPLETED)
            ->where('effective_from', '<=', $today->toDateString())
            ->where(function ($q) use ($today) {
                $q->whereNull('effective_until')->orWhere('effective_until', '>=', $today->toDateString());
            })
            ->where(function ($q) use ($zoneId) {
                $q->whereNull('zone_id');

                if ($zoneId !== null) {
                    $q->orWhere('zone_id', $zoneId);
                }
            })
            ->get();

        $awarded = [];

        foreach ($rules as $rule) {
            $award = $this->applyRule($rule, $subject, $subjectId, $partyType, $service, $windowBucket, $completedAt);

            if ($award !== null) {
                $awarded[] = $award;
            }
        }

        return $awarded;
    }

    private function applyRule(
        IncentiveRule $rule,
        User $subject,
        int $subjectId,
        string $partyType,
        string $service,
        string $windowBucket,
        Carbon $completedAt,
    ): ?IncentiveAwardEvent {
        $completions = $this->countCompletions($partyType, $subjectId, $service, $completedAt);

        if ($completions < (int) $rule->threshold) {
            return null;
        }

        // Idempotency: one award per (rule, subject, day) — awarded_at is
        // pinned to the start of the window bucket so repeat completions
        // within the same day cannot double-award (the awards table has a
        // unique (rule_id, party_type, subject_id, awarded_at) index).
        $awardedAt = Carbon::parse($windowBucket)->startOfDay();

        $existing = IncentiveAwardEvent::query()
            ->where('rule_id', $rule->id)
            ->where('party_type', $partyType)
            ->where('subject_id', $subjectId)
            ->where('awarded_at', $awardedAt)
            ->first();

        if ($existing !== null) {
            return null;
        }

        $amount = (float) $rule->bonus_amount
            * (float) $rule->weather_multiplier
            * (float) $rule->festival_multiplier;

        if ($amount <= 0) {
            return null;
        }

        return DB::transaction(function () use ($rule, $subject, $subjectId, $partyType, $awardedAt, $amount, $completions) {
            try {
                $event = IncentiveAwardEvent::create([
                    'rule_id' => $rule->id,
                    'party_type' => $partyType,
                    'subject_id' => $subjectId,
                    'awarded_at' => $awardedAt,
                    'amount' => round($amount, 2),
                    'calc_meta' => [
                        'completions' => $completions,
                        'threshold' => (float) $rule->threshold,
                        'bonus_amount' => (float) $rule->bonus_amount,
                        'weather_multiplier' => (float) $rule->weather_multiplier,
                        'festival_multiplier' => (float) $rule->festival_multiplier,
                    ],
                ]);
            } catch (QueryException $e) {
                // Unique collision on a concurrent evaluate — bonus already
                // paid for this (rule, subject, window).
                return null;
            }

            $walletType = $partyType === PartnerShiftBooking::PARTY_DRIVER ? 'driver' : 'delivery_partner';

            $this->wallet->credit(
                user: $subject,
                walletType: $walletType,
                amount: round($amount, 2),
                type: 'INCENTIVE',
                referenceType: IncentiveAwardEvent::class,
                referenceId: $event->id,
                description: "Incentive bonus: {$rule->name}",
                idempotencyKey: "incentive:{$rule->id}:{$partyType}:{$subjectId}:{$awardedAt->toDateString()}",
                meta: [
                    'service' => $rule->service,
                    'rule_id' => $rule->id,
                    'threshold' => (float) $rule->threshold,
                ],
            );

            return $event;
        });
    }

    private function countCompletions(string $partyType, int $subjectId, string $service, Carbon $completedAt): int
    {
        $start = $completedAt->copy()->startOfDay();
        $end = $completedAt->copy()->endOfDay();

        if ($partyType === PartnerShiftBooking::PARTY_DRIVER) {
            return Ride::query()
                ->where('driver_id', $subjectId)
                ->whereIn('status', [Ride::STATUS_COMPLETED, 'completed'])
                ->whereBetween('trip_completed_at', [$start, $end])
                ->count();
        }

        return Order::query()
            ->where('delivery_partner_id', $subjectId)
            ->whereIn('status', ['DELIVERED', 'delivered'])
            ->whereBetween('updated_at', [$start, $end])
            ->count();
    }

    private function resolveSubjectId(User $subject, string $partyType): ?int
    {
        if ($partyType === PartnerShiftBooking::PARTY_DRIVER) {
            return Driver::where('user_id', $subject->id)->value('id');
        }

        return DeliveryPartner::where('user_id', $subject->id)->value('id');
    }
}
