<?php

namespace App\Services\Geography;

use App\Exceptions\AreaVoteRejectedException;
use App\Models\ServiceAreaVote;
use App\Models\User;
use App\Models\Zone;
use App\Services\GeocodingService;
use App\Services\Maps\ZoneService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * "Bring Vooket to my area" votes from customers outside every service zone.
 *
 * An area is the reverse-geocoded pincode (or locality) when the maps
 * integration resolves one, else a rounded lat/lng grid cell, so votes from
 * neighbours land in the same bucket. Each voter — a signed-in customer or a
 * guest device — votes once per area; guests are additionally capped per
 * network so rotating device ids cannot inflate a count.
 */
class ServiceAreaVoteService
{
    /** Grid cell size (degrees, ~5.5 km) used when no pincode/locality resolves. */
    public const GRID_DEGREES = 0.05;

    /** Guest votes accepted per network (IP) per area within GUEST_IP_WINDOW_HOURS. */
    public const GUEST_VOTES_PER_IP_PER_AREA = 3;

    public const GUEST_IP_WINDOW_HOURS = 24;

    public const REASON_ALREADY_SERVED = 'AREA_ALREADY_SERVED';

    public const REASON_NETWORK_LIMIT = 'AREA_VOTE_NETWORK_LIMIT';

    public function __construct(
        protected GeocodingService $geocoding,
        protected ZoneService $zones,
    ) {}

    /**
     * The area a coordinate belongs to. Reverse geocoding is cached per
     * ~1 km cell so repeated count lookups never hit the maps provider.
     *
     * @return array{key: string, label: string, locality: ?string, district: ?string, state: ?string, pincode: ?string, source: string}
     */
    public function resolveArea(float $latitude, float $longitude): array
    {
        $cacheKey = sprintf('service-area-votes:area:%.2f:%.2f', $latitude, $longitude);

        $address = Cache::remember($cacheKey, now()->addDays(30), function () use ($latitude, $longitude): array {
            try {
                $resolved = $this->geocoding->reverse($latitude, $longitude);
            } catch (\Throwable $e) {
                report($e);
                $resolved = null;
            }

            // The offline mock lane invents addresses; only a real provider
            // may name an area.
            return is_array($resolved) && ($resolved['provider'] ?? 'mock') !== 'mock' ? $resolved : [];
        });

        $pincode = $this->clean($address['postal_code'] ?? null, 12);
        $locality = $this->clean($address['locality'] ?? $address['area'] ?? $address['city'] ?? null, 120);
        $city = $this->clean($address['city'] ?? null, 120);
        $state = $this->clean($address['state'] ?? null, 120);
        $district = $this->clean($address['district'] ?? null, 120) ?? $this->districtForTown($city ?? $locality);

        if ($pincode !== null && preg_match('/^\d{6}$/', $pincode) === 1) {
            return $this->area('pin:'.$pincode, $locality ?? $city ?? $district, $locality, $district, $state, $pincode, 'pincode', $pincode);
        }

        if ($locality !== null && $state !== null) {
            $key = 'loc:'.Str::limit(Str::slug($state).':'.Str::slug($district ?? '').':'.Str::slug($locality), 70, '');

            return $this->area($key, $locality, $locality, $district, $state, null, 'locality', null);
        }

        $cellLatitude = floor($latitude / self::GRID_DEGREES) * self::GRID_DEGREES;
        $cellLongitude = floor($longitude / self::GRID_DEGREES) * self::GRID_DEGREES;
        $key = sprintf('grid:%.2f:%.2f', $cellLatitude, $cellLongitude);

        return $this->area(
            $key,
            sprintf('Area near %.2f, %.2f', $cellLatitude + self::GRID_DEGREES / 2, $cellLongitude + self::GRID_DEGREES / 2),
            $locality,
            $district,
            $state,
            null,
            'grid',
            null,
        );
    }

    /**
     * Votes cast for the area at a coordinate and whether this voter has
     * already voted there.
     *
     * @return array{area: array<string, mixed>, votes: int, has_voted: bool, is_served: bool}
     */
    public function summary(float $latitude, float $longitude, ?User $user, ?string $deviceId): array
    {
        $area = $this->resolveArea($latitude, $longitude);

        return [
            'area' => $area,
            'votes' => $this->countFor($area['key']),
            'has_voted' => $this->hasVoted($area['key'], $user, $this->deviceHash($deviceId)),
            'is_served' => $this->zones->candidateZones($latitude, $longitude)->isNotEmpty(),
        ];
    }

    /**
     * Record a vote. Returns the new summary plus `created` (false when this
     * voter had already voted for the area). Throws AreaVoteRejectedException when the
     * area is already served or the guest network cap is reached.
     *
     * @return array{area: array<string, mixed>, votes: int, has_voted: bool, is_served: bool, created: bool}
     */
    public function vote(float $latitude, float $longitude, string $service, ?User $user, ?string $deviceId, ?string $ip): array
    {
        if ($this->isServed($latitude, $longitude, $service)) {
            throw new AreaVoteRejectedException('Vooket already delivers here. Pull to refresh to see what is available.', self::REASON_ALREADY_SERVED, 422);
        }

        $area = $this->resolveArea($latitude, $longitude);
        $deviceHash = $this->deviceHash($deviceId);
        $ipHash = $ip !== null && $ip !== '' ? $this->hash('ip:'.$ip) : null;

        if ($this->hasVoted($area['key'], $user, $deviceHash)) {
            return $this->result($area, true, false);
        }

        if ($user === null && $ipHash !== null) {
            $fromNetwork = ServiceAreaVote::query()
                ->where('area_key', $area['key'])
                ->where('ip_hash', $ipHash)
                ->whereNull('user_id')
                ->where('created_at', '>=', now()->subHours(self::GUEST_IP_WINDOW_HOURS))
                ->count();

            if ($fromNetwork >= self::GUEST_VOTES_PER_IP_PER_AREA) {
                throw new AreaVoteRejectedException('Too many votes for this area from your network. Sign in to add yours.', self::REASON_NETWORK_LIMIT, 429);
            }
        }

        try {
            ServiceAreaVote::create([
                'user_id' => $user?->id,
                'device_hash' => $deviceHash,
                'ip_hash' => $ipHash,
                'voter_key' => $user !== null ? 'u:'.$user->id : 'd:'.$deviceHash,
                'area_key' => $area['key'],
                'area_label' => $area['label'],
                'latitude' => round($latitude, 7),
                'longitude' => round($longitude, 7),
                'pincode' => $area['pincode'],
                'locality' => $area['locality'],
                'district' => $area['district'],
                'state' => $area['state'],
                'service' => in_array($service, ServiceAreaVote::SERVICES, true) ? $service : 'all',
            ]);
        } catch (QueryException $e) {
            // A concurrent duplicate hit the unique (area_key, voter_key) index.
            if (! $this->hasVoted($area['key'], $user, $deviceHash)) {
                throw $e;
            }

            return $this->result($area, true, false);
        }

        return $this->result($area, true, true);
    }

    public function countFor(string $areaKey): int
    {
        return ServiceAreaVote::query()->where('area_key', $areaKey)->count();
    }

    /**
     * A voter has voted when their account, or the device they use, already
     * voted for the area — a guest who votes and then signs in on the same
     * phone does not get a second vote.
     */
    public function hasVoted(string $areaKey, ?User $user, ?string $deviceHash): bool
    {
        if ($user === null && $deviceHash === null) {
            return false;
        }

        return ServiceAreaVote::query()
            ->where('area_key', $areaKey)
            ->where(function ($query) use ($user, $deviceHash): void {
                if ($user !== null) {
                    $query->orWhere('voter_key', 'u:'.$user->id);
                }

                if ($deviceHash !== null) {
                    $query->orWhere('device_hash', $deviceHash);
                }
            })
            ->exists();
    }

    public function deviceHash(?string $deviceId): ?string
    {
        $deviceId = trim((string) $deviceId);

        return $deviceId === '' ? null : $this->hash('device:'.$deviceId);
    }

    /**
     * Geometry of every active zone for the customer "where we deliver" map:
     * the drawn polygon when there is one, else the centre + radius circle
     * the backend falls back to.
     *
     * @return array{zones: list<array<string, mixed>>, version: int}
     */
    public function servedZones(): array
    {
        $version = $this->zones->configurationVersion();

        return Cache::remember('service-area-votes:zones:v'.$version, now()->addMinutes(10), function () use ($version): array {
            $zones = Zone::query()
                ->where('is_active', true)
                ->orderByDesc('priority')
                ->orderBy('id')
                ->get()
                ->map(fn (Zone $zone): array => [
                    'id' => $zone->id,
                    'name' => $zone->name,
                    'city' => $zone->city,
                    'state' => $zone->state,
                    'services' => [
                        'food' => (bool) $zone->food_enabled,
                        'grocery' => (bool) $zone->grocery_enabled,
                        'ride' => (bool) $zone->ride_enabled,
                    ],
                    'center' => $zone->center_latitude !== null && $zone->center_longitude !== null
                        ? ['latitude' => (float) $zone->center_latitude, 'longitude' => (float) $zone->center_longitude]
                        : null,
                    'radius_km' => $zone->radius_km !== null ? (float) $zone->radius_km : null,
                    'polygon' => array_map(
                        fn (array $point): array => ['latitude' => $point['latitude'], 'longitude' => $point['longitude']],
                        $zone->boundary,
                    ),
                ])
                ->filter(fn (array $zone): bool => $zone['polygon'] !== [] || ($zone['center'] !== null && ($zone['radius_km'] ?? 0) > 0))
                ->values()
                ->all();

            return ['zones' => $zones, 'version' => $version];
        });
    }

    protected function isServed(float $latitude, float $longitude, string $service): bool
    {
        if ($this->zones->candidateZones($latitude, $longitude)->isEmpty()) {
            return false;
        }

        return $service === 'all' || $this->zones->resolve($latitude, $longitude, $service) !== null;
    }

    /**
     * @param  array{key: string, label: string, locality: ?string, district: ?string, state: ?string, pincode: ?string, source: string}  $area
     * @return array{area: array<string, mixed>, votes: int, has_voted: bool, is_served: bool, created: bool}
     */
    protected function result(array $area, bool $hasVoted, bool $created): array
    {
        return [
            'area' => $area,
            'votes' => $this->countFor($area['key']),
            'has_voted' => $hasVoted,
            'is_served' => false,
            'created' => $created,
        ];
    }

    /**
     * @return array{key: string, label: string, locality: ?string, district: ?string, state: ?string, pincode: ?string, source: string}
     */
    protected function area(string $key, ?string $label, ?string $locality, ?string $district, ?string $state, ?string $pincode, string $source, ?string $fallbackLabel): array
    {
        $label = $label ?? $fallbackLabel ?? 'your area';

        if ($pincode !== null && ! str_contains($label, $pincode)) {
            $label .= ' ('.$pincode.')';
        }

        return [
            'key' => $key,
            'label' => Str::limit($label, 150, ''),
            'locality' => $locality,
            'district' => $district,
            'state' => $state,
            'pincode' => $pincode,
            'source' => $source,
        ];
    }

    protected function districtForTown(?string $town): ?string
    {
        $normalized = Str::lower(trim((string) $town));

        return $normalized === '' ? null : (DistrictBackfillService::TOWN_DISTRICTS[$normalized]['district'] ?? null);
    }

    protected function clean(mixed $value, int $max): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : Str::limit($value, $max, '');
    }

    protected function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
