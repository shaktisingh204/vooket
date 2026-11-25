<?php

namespace App\Http\Controllers\API;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Services\DeliveryPartnerRankService;
use App\Services\DriverRankService;
use App\Services\Maps\ZoneClosureService;
use App\Services\Maps\ZoneService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a delivery partner or driver needs to know about their own standing:
 * their rank (tier, stats, benefits, progress to the next tier, the rank
 * chart) and whether Vooket has paused their service in their zone, which
 * otherwise silently stops new jobs from reaching them.
 */
class PartnerStatusController extends BaseController
{
    public function __construct(
        private DeliveryPartnerRankService $ranks,
        private ZoneClosureService $closures,
        private DriverRankService $driverRanks,
    ) {}

    /**
     * GET /delivery-partner/rank
     */
    public function partnerRank(Request $request): JsonResponse
    {
        $partner = DeliveryPartner::where('user_id', $request->user()->id)->first();

        if (! $partner) {
            return $this->error('Delivery partner profile not found', null, 404);
        }

        $rank = $this->ranks->rankOf($partner);
        // The partner sees their own rank; whether an admin pinned it and
        // what it would otherwise be stay admin-only.
        unset($rank['is_override'], $rank['computed_slug'], $rank['computed_name']);

        return $this->success([
            'rank' => $rank,
            'on_time_minutes' => $this->ranks->onTimeMinutes(),
            'tiers' => $this->ranks->tiers()->map(fn ($tier) => [
                'slug' => $tier->slug,
                'name' => $tier->name,
                'color' => $tier->color,
                'min_deliveries' => (int) $tier->min_deliveries,
                'min_rating' => (float) $tier->min_rating,
                'min_on_time_percent' => (float) $tier->min_on_time_percent,
                'incentive_percent' => (float) $tier->incentive_percent,
                'benefits' => $tier->benefits ?? [],
                'is_current' => $tier->slug === $rank['slug'],
            ])->values(),
        ]);
    }

    /**
     * GET /driver/rank: the ride driver's own rank, stats, benefits,
     * progress to the next rank and the rank chart.
     */
    public function driverRank(Request $request): JsonResponse
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $rank = $this->driverRanks->rankOf($driver);
        // Whether an admin pinned it and what it would otherwise be stay
        // admin-only.
        unset($rank['is_override'], $rank['computed_slug'], $rank['computed_name']);

        return $this->success([
            'rank' => $rank,
            'tiers' => $this->driverRanks->tiers()->map(fn ($tier) => [
                'slug' => $tier->slug,
                'name' => $tier->name,
                'color' => $tier->color,
                'min_rides' => (int) $tier->min_rides,
                'min_rating' => (float) $tier->min_rating,
                'min_acceptance_percent' => (float) $tier->min_acceptance_percent,
                'max_cancellation_percent' => (float) $tier->max_cancellation_percent,
                'incentive_percent' => (float) $tier->incentive_percent,
                'benefits' => $tier->benefits ?? [],
                'is_current' => $tier->slug === $rank['slug'],
            ])->values(),
        ]);
    }

    /**
     * GET /delivery-partner/zone-closure: pauses on any vertical the partner
     * delivers for, in the zone they are working in.
     */
    public function partnerZoneClosure(Request $request): JsonResponse
    {
        $partner = DeliveryPartner::where('user_id', $request->user()->id)->first();

        if (! $partner) {
            return $this->error('Delivery partner profile not found', null, 404);
        }

        return $this->closureResponse($partner->current_zone_id, $partner->serviceTypes());
    }

    /**
     * GET /driver/zone-closure: a Ride pause in the driver's zone.
     */
    public function driverZoneClosure(Request $request): JsonResponse
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        return $this->closureResponse($driver->current_zone_id, [ZoneService::SERVICE_RIDE]);
    }

    /**
     * @param  list<string>  $services
     */
    private function closureResponse(?int $zoneId, array $services): JsonResponse
    {
        $closures = [];
        $seen = [];

        foreach ($services as $service) {
            $closure = $this->closures->activeClosure($zoneId, $service);
            if ($closure === null || isset($seen[$closure->id])) {
                continue;
            }
            $seen[$closure->id] = true;
            $closures[] = $this->closures->payload($closure);
        }

        return $this->success([
            // `closure` is the one to show in a single banner; `closures`
            // lists every paused vertical when the partner serves several.
            'closure' => $closures[0] ?? null,
            'closures' => $closures,
            'paused_services' => array_values(array_unique(array_map(
                fn (array $payload) => $payload['service'],
                $closures,
            ))),
        ]);
    }
}
