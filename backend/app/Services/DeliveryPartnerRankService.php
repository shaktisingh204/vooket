<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\DeliveryPartner;
use App\Models\DeliveryPartnerRankTier;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Delivery partner rank.
 *
 * A partner's rank is the highest admin-configured tier whose thresholds are
 * all met by:
 *  - completed deliveries (delivered orders carried by the partner),
 *  - rating (the partner's average customer rating), and
 *  - on-time %: the share of timed deliveries (pickup and drop both
 *    recorded) that reached the customer within the admin-set minutes after
 *    pickup.
 * An admin may pin a tier (`delivery_partners.rank_override`).
 *
 * Benefits: `incentive_percent` is added on top of each delivery earning and
 * `dispatch_priority` puts the partner ahead of equally near partners when an
 * order is offered.
 */
class DeliveryPartnerRankService
{
    public const MAX_TIERS = 10;

    public const ON_TIME_SETTING_KEY = 'partner_rank_on_time_minutes';

    public const DEFAULT_ON_TIME_MINUTES = 30;

    /** @var Collection<int, DeliveryPartnerRankTier>|null */
    private ?Collection $tiers = null;

    public function __construct(private AuditService $audit) {}

    /**
     * Tiers from lowest to highest.
     *
     * @return Collection<int, DeliveryPartnerRankTier>
     */
    public function tiers(): Collection
    {
        return $this->tiers ??= DeliveryPartnerRankTier::query()
            ->orderBy('sort_order')
            ->orderBy('min_deliveries')
            ->get();
    }

    public function onTimeMinutes(): int
    {
        $value = AppSetting::query()->where('key', self::ON_TIME_SETTING_KEY)->value('value');

        return is_numeric($value) && (int) $value > 0 ? (int) $value : self::DEFAULT_ON_TIME_MINUTES;
    }

    /**
     * Delivery stats for many partners with one grouped query.
     *
     * @param  iterable<DeliveryPartner>  $partners
     * @return array<int, array{deliveries: int, rating: float, rating_count: int, timed_deliveries: int, on_time_deliveries: int, on_time_percent: float|null}>
     */
    public function statsForMany(iterable $partners): array
    {
        $partners = collect($partners)->keyBy('id');
        if ($partners->isEmpty()) {
            return [];
        }

        $timed = 'picked_up_at IS NOT NULL AND delivered_at IS NOT NULL';
        $rows = Order::query()
            ->whereIn('delivery_partner_id', $partners->keys()->all())
            ->whereIn('status', CustomerLevelService::COMPLETED_ORDER_STATUSES)
            ->groupBy('delivery_partner_id')
            ->selectRaw('delivery_partner_id, COUNT(*) as deliveries')
            ->selectRaw("SUM(CASE WHEN {$timed} THEN 1 ELSE 0 END) as timed_deliveries")
            ->selectRaw("SUM(CASE WHEN {$timed} AND {$this->withinMinutesSql()} THEN 1 ELSE 0 END) as on_time_deliveries", [$this->onTimeMinutes() * 60])
            ->get()
            ->keyBy('delivery_partner_id');

        $stats = [];
        foreach ($partners as $id => $partner) {
            $row = $rows->get($id);
            $timedCount = (int) ($row->timed_deliveries ?? 0);
            $onTime = (int) ($row->on_time_deliveries ?? 0);

            $stats[(int) $id] = [
                'deliveries' => (int) ($row->deliveries ?? 0),
                'rating' => round((float) $partner->rating, 2),
                'rating_count' => (int) $partner->rating_count,
                'timed_deliveries' => $timedCount,
                'on_time_deliveries' => $onTime,
                'on_time_percent' => $timedCount > 0 ? round($onTime * 100 / $timedCount, 1) : null,
            ];
        }

        return $stats;
    }

    /**
     * The partner's rank, the computed one, its benefits and progress to the
     * next tier.
     *
     * @param  array{deliveries: int, rating: float, rating_count: int, timed_deliveries: int, on_time_deliveries: int, on_time_percent: float|null}|null  $stats
     * @return array<string, mixed>
     */
    public function rankOf(DeliveryPartner $partner, ?array $stats = null): array
    {
        $stats ??= $this->statsForMany([$partner])[$partner->id];

        $computed = null;
        $next = null;
        foreach ($this->tiers() as $tier) {
            if ($this->meets($tier, $stats)) {
                $computed = $tier;
            } elseif ($next === null) {
                $next = $tier;
            }
        }

        $override = $partner->rank_override
            ? $this->tiers()->firstWhere('slug', $partner->rank_override)
            : null;
        $effective = $override ?? $computed;

        return [
            'slug' => $effective?->slug,
            'name' => $effective?->name,
            'color' => $effective?->color,
            'is_override' => $override !== null,
            'computed_slug' => $computed?->slug,
            'computed_name' => $computed?->name,
            'incentive_percent' => (float) ($effective?->incentive_percent ?? 0),
            'dispatch_priority' => (int) ($effective?->dispatch_priority ?? 0),
            'benefits' => $effective?->benefits ?? [],
            'stats' => $stats,
            'next' => $next === null ? null : [
                'slug' => $next->slug,
                'name' => $next->name,
                'min_deliveries' => (int) $next->min_deliveries,
                'min_rating' => (float) $next->min_rating,
                'min_on_time_percent' => (float) $next->min_on_time_percent,
                'remaining_deliveries' => max(0, (int) $next->min_deliveries - $stats['deliveries']),
            ],
        ];
    }

    /**
     * Ranks for a page of partners (one stats query).
     *
     * @param  iterable<DeliveryPartner>  $partners
     * @return array<int, array<string, mixed>>
     */
    public function rankMany(iterable $partners): array
    {
        $partners = collect($partners);
        $stats = $this->statsForMany($partners);

        return $partners->mapWithKeys(fn (DeliveryPartner $partner) => [
            $partner->id => $this->rankOf($partner, $stats[$partner->id]),
        ])->all();
    }

    /**
     * Dispatch priority per partner id (higher is offered first among
     * equally near partners).
     *
     * @param  iterable<DeliveryPartner>  $partners
     * @return array<int, int>
     */
    public function dispatchPriorities(iterable $partners): array
    {
        $partners = collect($partners);
        if ($partners->isEmpty() || $this->tiers()->max('dispatch_priority') <= 0) {
            return [];
        }

        return array_map(fn (array $rank) => (int) $rank['dispatch_priority'], $this->rankMany($partners));
    }

    /**
     * Adds the rank incentive on top of a delivery earning.
     *
     * @param  array{amount: float, breakdown: array<string, mixed>}  $earning
     * @return array{amount: float, breakdown: array<string, mixed>}
     */
    public function applyIncentive(DeliveryPartner $partner, array $earning): array
    {
        if ((float) $earning['amount'] <= 0 || $this->tiers()->max('incentive_percent') <= 0) {
            return $earning;
        }

        $rank = $this->rankOf($partner);
        $percent = (float) $rank['incentive_percent'];
        if ($percent <= 0) {
            return $earning;
        }

        $bonus = round((float) $earning['amount'] * $percent / 100, 2);
        if ($bonus <= 0) {
            return $earning;
        }

        $earning['breakdown']['rank_incentive'] = [
            'rank' => $rank['slug'],
            'rank_name' => $rank['name'],
            'percent' => $percent,
            'base_amount' => round((float) $earning['amount'], 2),
            'amount' => $bonus,
        ];
        $earning['amount'] = round((float) $earning['amount'] + $bonus, 2);

        return $earning;
    }

    /**
     * Replace the whole tier table. Tiers are given lowest first; no
     * threshold may decrease from one tier to the next.
     *
     * @param  list<array<string, mixed>>  $tiers
     * @return Collection<int, DeliveryPartnerRankTier>
     */
    public function replaceTiers(array $tiers, ?int $onTimeMinutes, User $admin): Collection
    {
        if ($tiers === [] || count($tiers) > self::MAX_TIERS) {
            throw new InvalidArgumentException('Provide between 1 and '.self::MAX_TIERS.' ranks.');
        }

        $slugs = array_map(fn ($tier) => (string) $tier['slug'], $tiers);
        if (count(array_unique($slugs)) !== count($slugs)) {
            throw new InvalidArgumentException('Each rank needs a unique key.');
        }

        $previous = null;
        foreach ($tiers as $tier) {
            if ($previous !== null && (
                (int) $tier['min_deliveries'] < (int) $previous['min_deliveries']
                || (float) $tier['min_rating'] < (float) $previous['min_rating']
                || (float) $tier['min_on_time_percent'] < (float) $previous['min_on_time_percent']
            )) {
                throw new InvalidArgumentException('Each rank must need at least as many deliveries, as high a rating and as high an on-time % as the rank below it.');
            }
            $previous = $tier;
        }

        $before = ['tiers' => $this->snapshot(), 'on_time_minutes' => $this->onTimeMinutes()];

        DB::transaction(function () use ($tiers, $admin, $slugs, $onTimeMinutes) {
            DeliveryPartnerRankTier::query()->whereNotIn('slug', $slugs)->delete();

            // A pin on a removed rank would dangle: the computed rank applies.
            DeliveryPartner::query()
                ->whereNotNull('rank_override')
                ->whereNotIn('rank_override', $slugs)
                ->update(['rank_override' => null]);

            foreach (array_values($tiers) as $index => $tier) {
                DeliveryPartnerRankTier::query()->updateOrCreate(
                    ['slug' => (string) $tier['slug']],
                    [
                        'name' => (string) $tier['name'],
                        'min_deliveries' => (int) $tier['min_deliveries'],
                        'min_rating' => round((float) $tier['min_rating'], 2),
                        'min_on_time_percent' => round((float) $tier['min_on_time_percent'], 2),
                        'incentive_percent' => round((float) ($tier['incentive_percent'] ?? 0), 2),
                        'dispatch_priority' => (int) ($tier['dispatch_priority'] ?? 0),
                        'benefits' => CustomerLevelService::cleanBenefits($tier['benefits'] ?? null),
                        'color' => blank($tier['color'] ?? null) ? null : (string) $tier['color'],
                        'sort_order' => $index + 1,
                        'updated_by' => $admin->id,
                    ]
                );
            }

            if ($onTimeMinutes !== null) {
                AppSetting::query()->updateOrCreate(
                    ['key' => self::ON_TIME_SETTING_KEY],
                    [
                        'group' => 'ranks',
                        'label' => 'On-time delivery window (minutes after pickup)',
                        'value' => (string) $onTimeMinutes,
                        'type' => 'number',
                        'is_public' => false,
                    ]
                );
            }
        });

        $this->tiers = null;

        $this->audit->log(
            'delivery_partner_ranks_updated',
            DeliveryPartnerRankTier::class,
            null,
            $before,
            ['tiers' => $this->snapshot(), 'on_time_minutes' => $this->onTimeMinutes()],
            'Delivery partner ranks updated',
            'info',
            [],
            $admin,
        );

        return $this->tiers();
    }

    /**
     * Pin a rank on a partner (or clear the pin with null).
     */
    public function override(DeliveryPartner $partner, ?string $slug, User $admin, string $reason): DeliveryPartner
    {
        if ($slug !== null && ! $this->tiers()->contains('slug', $slug)) {
            throw new InvalidArgumentException('Unknown delivery partner rank.');
        }

        $old = $partner->rank_override;
        if ($old === $slug) {
            throw new InvalidArgumentException('The partner already has this rank setting.');
        }

        $partner->forceFill(['rank_override' => $slug])->save();

        $this->audit->log(
            'delivery_partner_rank_overridden',
            DeliveryPartner::class,
            $partner->id,
            ['rank_override' => $old],
            ['rank_override' => $slug],
            $reason,
            'info',
            [],
            $admin,
        );

        return $partner;
    }

    /**
     * @param  array{deliveries: int, rating: float, on_time_percent: float|null}  $stats
     */
    private function meets(DeliveryPartnerRankTier $tier, array $stats): bool
    {
        $minOnTime = (float) $tier->min_on_time_percent;
        $onTimeMet = $minOnTime <= 0 || ($stats['on_time_percent'] !== null && $minOnTime <= $stats['on_time_percent'] + 0.05);

        return $stats['deliveries'] >= (int) $tier->min_deliveries
            && (float) $tier->min_rating <= $stats['rating'] + 0.005
            && $onTimeMet;
    }

    /**
     * SQL that is true when delivered_at is within `?` seconds of pickup.
     */
    private function withinMinutesSql(): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => '((julianday(delivered_at) - julianday(picked_up_at)) * 86400) <= ?',
            'pgsql' => 'EXTRACT(EPOCH FROM (delivered_at - picked_up_at)) <= ?',
            default => 'TIMESTAMPDIFF(SECOND, picked_up_at, delivered_at) <= ?',
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshot(): array
    {
        return DeliveryPartnerRankTier::query()->orderBy('sort_order')->get()
            ->map(fn (DeliveryPartnerRankTier $tier) => [
                'slug' => $tier->slug,
                'name' => $tier->name,
                'min_deliveries' => (int) $tier->min_deliveries,
                'min_rating' => (float) $tier->min_rating,
                'min_on_time_percent' => (float) $tier->min_on_time_percent,
                'incentive_percent' => (float) $tier->incentive_percent,
                'dispatch_priority' => (int) $tier->dispatch_priority,
            ])->values()->all();
    }
}
