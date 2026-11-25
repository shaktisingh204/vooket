<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\DriverRankTier;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ride driver (rider) rank.
 *
 * A driver's rank is the highest admin-configured tier whose thresholds are
 * all met by:
 *  - completed rides (rides the driver completed),
 *  - rating (the driver's average customer rating),
 *  - acceptance %: ride requests accepted out of those the driver answered
 *    (accepted + declined; a request that timed out or went to another
 *    driver first is not counted against them), and
 *  - cancellation %: accepted rides the driver later released, out of all
 *    accepted rides; it must be at or below the tier maximum.
 * An admin may pin a tier (`drivers.rank_override`).
 *
 * Benefits: `incentive_percent` is added on top of each ride earning and
 * `dispatch_priority` puts the driver ahead of equally near drivers when a
 * ride request is offered. Mirrors DeliveryPartnerRankService.
 */
class DriverRankService
{
    public const MAX_TIERS = 10;

    /** @var Collection<int, DriverRankTier>|null */
    private ?Collection $tiers = null;

    public function __construct(private AuditService $audit) {}

    /**
     * Tiers from lowest to highest.
     *
     * @return Collection<int, DriverRankTier>
     */
    public function tiers(): Collection
    {
        return $this->tiers ??= DriverRankTier::query()
            ->orderBy('sort_order')
            ->orderBy('min_rides')
            ->get();
    }

    /**
     * Ride stats for many drivers with two grouped queries.
     *
     * @param  iterable<Driver>  $drivers
     * @return array<int, array{rides: int, rating: float, rating_count: int, answered_requests: int, accepted_requests: int, released_rides: int, acceptance_percent: float|null, cancellation_percent: float|null}>
     */
    public function statsForMany(iterable $drivers): array
    {
        $drivers = collect($drivers)->keyBy('id');
        if ($drivers->isEmpty()) {
            return [];
        }
        $ids = $drivers->keys()->all();

        $rides = Ride::query()
            ->whereIn('driver_id', $ids)
            ->where('status', Ride::STATUS_COMPLETED)
            ->groupBy('driver_id')
            ->selectRaw('driver_id, COUNT(*) as rides')
            ->pluck('rides', 'driver_id');

        $requests = RideRequest::query()
            ->join('rides', 'rides.id', '=', 'ride_requests.ride_id')
            ->whereIn('ride_requests.driver_id', $ids)
            ->whereIn('ride_requests.status', [RideRequest::STATUS_ACCEPTED, RideRequest::STATUS_REJECTED])
            ->groupBy('ride_requests.driver_id')
            ->selectRaw('ride_requests.driver_id as driver_id')
            ->selectRaw('SUM(CASE WHEN ride_requests.status = ? THEN 1 ELSE 0 END) as accepted', [RideRequest::STATUS_ACCEPTED])
            ->selectRaw('COUNT(*) as answered')
            ->selectRaw('SUM(CASE WHEN ride_requests.status = ? AND (rides.driver_id IS NULL OR rides.driver_id <> ride_requests.driver_id) THEN 1 ELSE 0 END) as released', [RideRequest::STATUS_ACCEPTED])
            ->get()
            ->keyBy('driver_id');

        $stats = [];
        foreach ($drivers as $id => $driver) {
            $row = $requests->get($id);
            $answered = (int) ($row->answered ?? 0);
            $accepted = (int) ($row->accepted ?? 0);
            $released = (int) ($row->released ?? 0);

            $stats[(int) $id] = [
                'rides' => (int) ($rides[$id] ?? 0),
                'rating' => round((float) $driver->rating, 2),
                'rating_count' => (int) $driver->rating_count,
                'answered_requests' => $answered,
                'accepted_requests' => $accepted,
                'released_rides' => $released,
                'acceptance_percent' => $answered > 0 ? round($accepted * 100 / $answered, 1) : null,
                'cancellation_percent' => $accepted > 0 ? round($released * 100 / $accepted, 1) : null,
            ];
        }

        return $stats;
    }

    /**
     * The driver's rank, the computed one, its benefits and progress to the
     * next tier.
     *
     * @param  array<string, mixed>|null  $stats
     * @return array<string, mixed>
     */
    public function rankOf(Driver $driver, ?array $stats = null): array
    {
        $stats ??= $this->statsForMany([$driver])[$driver->id];

        $computed = null;
        $next = null;
        foreach ($this->tiers() as $tier) {
            if ($this->meets($tier, $stats)) {
                $computed = $tier;
            } elseif ($next === null) {
                $next = $tier;
            }
        }

        $override = $driver->rank_override
            ? $this->tiers()->firstWhere('slug', $driver->rank_override)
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
                'min_rides' => (int) $next->min_rides,
                'min_rating' => (float) $next->min_rating,
                'min_acceptance_percent' => (float) $next->min_acceptance_percent,
                'max_cancellation_percent' => (float) $next->max_cancellation_percent,
                'remaining_rides' => max(0, (int) $next->min_rides - $stats['rides']),
            ],
        ];
    }

    /**
     * Ranks for a page of drivers (one set of stats queries).
     *
     * @param  iterable<Driver>  $drivers
     * @return array<int, array<string, mixed>>
     */
    public function rankMany(iterable $drivers): array
    {
        $drivers = collect($drivers);
        $stats = $this->statsForMany($drivers);

        return $drivers->mapWithKeys(fn (Driver $driver) => [
            $driver->id => $this->rankOf($driver, $stats[$driver->id]),
        ])->all();
    }

    /**
     * Dispatch priority per driver id (higher is offered first among
     * equally near drivers).
     *
     * @param  iterable<Driver>  $drivers
     * @return array<int, int>
     */
    public function dispatchPriorities(iterable $drivers): array
    {
        $drivers = collect($drivers);
        if ($drivers->isEmpty() || $this->tiers()->max('dispatch_priority') <= 0) {
            return [];
        }

        return array_map(fn (array $rank) => (int) $rank['dispatch_priority'], $this->rankMany($drivers));
    }

    /**
     * The rank incentive on a ride earning, or null when there is none.
     *
     * @return array{rank: string|null, rank_name: string|null, percent: float, base_amount: float, amount: float}|null
     */
    public function incentiveFor(Driver $driver, float $earning): ?array
    {
        if ($earning <= 0 || $this->tiers()->max('incentive_percent') <= 0) {
            return null;
        }

        $rank = $this->rankOf($driver);
        $percent = (float) $rank['incentive_percent'];
        if ($percent <= 0) {
            return null;
        }

        $bonus = round($earning * $percent / 100, 2);
        if ($bonus <= 0) {
            return null;
        }

        return [
            'rank' => $rank['slug'],
            'rank_name' => $rank['name'],
            'percent' => $percent,
            'base_amount' => round($earning, 2),
            'amount' => $bonus,
        ];
    }

    /**
     * Replace the whole tier table. Tiers are given lowest first; no minimum
     * may decrease and the maximum cancellation % may not increase from one
     * tier to the next.
     *
     * @param  list<array<string, mixed>>  $tiers
     * @return Collection<int, DriverRankTier>
     */
    public function replaceTiers(array $tiers, User $admin): Collection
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
                (int) $tier['min_rides'] < (int) $previous['min_rides']
                || (float) $tier['min_rating'] < (float) $previous['min_rating']
                || (float) $tier['min_acceptance_percent'] < (float) $previous['min_acceptance_percent']
                || (float) $tier['max_cancellation_percent'] > (float) $previous['max_cancellation_percent']
            )) {
                throw new InvalidArgumentException('Each rank must need at least as many rides, as high a rating and acceptance %, and no higher a cancellation % than the rank below it.');
            }
            $previous = $tier;
        }

        $before = $this->snapshot();

        DB::transaction(function () use ($tiers, $admin, $slugs) {
            DriverRankTier::query()->whereNotIn('slug', $slugs)->delete();

            // A pin on a removed rank would dangle: the computed rank applies.
            Driver::query()
                ->whereNotNull('rank_override')
                ->whereNotIn('rank_override', $slugs)
                ->update(['rank_override' => null]);

            foreach (array_values($tiers) as $index => $tier) {
                DriverRankTier::query()->updateOrCreate(
                    ['slug' => (string) $tier['slug']],
                    [
                        'name' => (string) $tier['name'],
                        'min_rides' => (int) $tier['min_rides'],
                        'min_rating' => round((float) $tier['min_rating'], 2),
                        'min_acceptance_percent' => round((float) $tier['min_acceptance_percent'], 2),
                        'max_cancellation_percent' => round((float) $tier['max_cancellation_percent'], 2),
                        'incentive_percent' => round((float) ($tier['incentive_percent'] ?? 0), 2),
                        'dispatch_priority' => (int) ($tier['dispatch_priority'] ?? 0),
                        'benefits' => CustomerLevelService::cleanBenefits($tier['benefits'] ?? null),
                        'color' => blank($tier['color'] ?? null) ? null : (string) $tier['color'],
                        'sort_order' => $index + 1,
                        'updated_by' => $admin->id,
                    ]
                );
            }
        });

        $this->tiers = null;

        $this->audit->log(
            'driver_ranks_updated',
            DriverRankTier::class,
            null,
            ['tiers' => $before],
            ['tiers' => $this->snapshot()],
            'Rider ranks updated',
            'info',
            [],
            $admin,
        );

        return $this->tiers();
    }

    /**
     * Pin a rank on a driver (or clear the pin with null).
     */
    public function override(Driver $driver, ?string $slug, User $admin, string $reason): Driver
    {
        if ($slug !== null && ! $this->tiers()->contains('slug', $slug)) {
            throw new InvalidArgumentException('Unknown rider rank.');
        }

        $old = $driver->rank_override;
        if ($old === $slug) {
            throw new InvalidArgumentException('The driver already has this rank setting.');
        }

        $driver->forceFill(['rank_override' => $slug])->save();

        $this->audit->log(
            'driver_rank_overridden',
            Driver::class,
            $driver->id,
            ['rank_override' => $old],
            ['rank_override' => $slug],
            $reason,
            'info',
            [],
            $admin,
        );

        return $driver;
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function meets(DriverRankTier $tier, array $stats): bool
    {
        $minAcceptance = (float) $tier->min_acceptance_percent;
        $acceptanceMet = $minAcceptance <= 0
            || ($stats['acceptance_percent'] !== null && $minAcceptance <= $stats['acceptance_percent'] + 0.05);

        $maxCancellation = (float) $tier->max_cancellation_percent;
        $cancellationMet = $maxCancellation >= 100
            || (float) ($stats['cancellation_percent'] ?? 0) <= $maxCancellation + 0.05;

        return $stats['rides'] >= (int) $tier->min_rides
            && (float) $tier->min_rating <= $stats['rating'] + 0.005
            && $acceptanceMet
            && $cancellationMet;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function snapshot(): array
    {
        return DriverRankTier::query()->orderBy('sort_order')->get()
            ->map(fn (DriverRankTier $tier) => [
                'slug' => $tier->slug,
                'name' => $tier->name,
                'min_rides' => (int) $tier->min_rides,
                'min_rating' => (float) $tier->min_rating,
                'min_acceptance_percent' => (float) $tier->min_acceptance_percent,
                'max_cancellation_percent' => (float) $tier->max_cancellation_percent,
                'incentive_percent' => (float) $tier->incentive_percent,
                'dispatch_priority' => (int) $tier->dispatch_priority,
            ])->values()->all();
    }
}
