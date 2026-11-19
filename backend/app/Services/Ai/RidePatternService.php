<?php

namespace App\Services\Ai;

use App\Models\Address;
use App\Models\DeliverySlot;
use App\Models\Ride;
use App\Models\SavedPlace;
use App\Models\Store;
use App\Models\User;
use App\Services\DeliverySlotService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Learns a customer's travel patterns from their completed rides (§7.1
 * personalised rides + cross-vertical insights). Works without any AI key.
 *
 * - Destinations are clustered (within CLUSTER_RADIUS_KM) and ranked by how
 *   often, how recently and at what time of day the customer goes there, so
 *   the rides screen can offer one-tap trips with the destination prefilled.
 * - Rides that start or end near the customer's home (a saved place or
 *   address labelled home, or the default address) reveal when they usually
 *   leave and get back, which feeds delivery timing: a grocery slot after
 *   they get home and "it will arrive as you get home" meal suggestions.
 */
class RidePatternService
{
    public const CLUSTER_RADIUS_KM = 0.3;

    private const HOME_RADIUS_KM = 0.4;

    private const HISTORY_DAYS = 90;

    private const HISTORY_LIMIT = 200;

    /** Rides needed before a home leave/return time is treated as a habit. */
    private const MIN_HOME_RIDES = 2;

    /**
     * Completed rides, newest first, cached per user for the request.
     *
     * @var array<int, Collection<int, Ride>>
     */
    private array $rideCache = [];

    public function timezone(): string
    {
        return (string) config('services.ai.timezone', 'Asia/Kolkata');
    }

    /**
     * @return Collection<int, Ride>
     */
    public function completedRides(User $user): Collection
    {
        return $this->rideCache[$user->id] ??= Ride::query()
            ->where('user_id', $user->id)
            ->where('status', Ride::STATUS_COMPLETED)
            ->where('created_at', '>=', now()->subDays(self::HISTORY_DAYS))
            ->whereNotNull('destination_latitude')
            ->whereNotNull('destination_longitude')
            ->latest('id')
            ->limit(self::HISTORY_LIMIT)
            ->get([
                'id', 'vehicle_type_id', 'pickup_address', 'pickup_latitude', 'pickup_longitude',
                'destination_address', 'destination_latitude', 'destination_longitude',
                'duration_min', 'trip_started_at', 'trip_completed_at', 'created_at',
            ]);
    }

    /**
     * Destination clusters with frequency and time-of-day habits.
     *
     * @return list<array{latitude: float, longitude: float, address: string, ride_count: int, hours: list<int>, weekday_rides: int, typical_hour: int, last_ride_at: CarbonInterface, vehicle_type_id: int|null}>
     */
    public function destinationClusters(User $user): array
    {
        $tz = $this->timezone();
        $clusters = [];

        foreach ($this->completedRides($user) as $ride) {
            $lat = (float) $ride->destination_latitude;
            $lng = (float) $ride->destination_longitude;
            $startedAt = ($ride->trip_started_at ?? $ride->created_at)?->copy()->setTimezone($tz);
            if ($startedAt === null) {
                continue;
            }

            $index = null;
            foreach ($clusters as $i => $cluster) {
                if (self::distanceKm($lat, $lng, $cluster['latitude'], $cluster['longitude']) <= self::CLUSTER_RADIUS_KM) {
                    $index = $i;
                    break;
                }
            }

            if ($index === null) {
                // Rides are newest first, so the first ride seen sets the
                // cluster's coordinates and address to the latest ones.
                $clusters[] = [
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'address' => (string) ($ride->destination_address ?: 'Previous destination'),
                    'ride_count' => 0,
                    'hours' => [],
                    'weekday_rides' => 0,
                    'typical_hour' => 0,
                    'last_ride_at' => $startedAt,
                    'vehicle_types' => [],
                ];
                $index = array_key_last($clusters);
            }

            $clusters[$index]['ride_count']++;
            $clusters[$index]['hours'][] = (int) $startedAt->format('G');
            $clusters[$index]['weekday_rides'] += $startedAt->isWeekday() ? 1 : 0;
            if ($ride->vehicle_type_id) {
                $clusters[$index]['vehicle_types'][] = (int) $ride->vehicle_type_id;
            }
        }

        return array_map(function (array $cluster) {
            $vehicleTypes = array_count_values($cluster['vehicle_types']);
            arsort($vehicleTypes);
            unset($cluster['vehicle_types']);
            $cluster['typical_hour'] = self::typicalHour($cluster['hours']);
            $cluster['vehicle_type_id'] = $vehicleTypes ? (int) array_key_first($vehicleTypes) : null;

            return $cluster;
        }, $clusters);
    }

    /**
     * Personalised ride suggestions for the rides screen, best first.
     *
     * A return trip is offered when the customer's last ride ended near where
     * they are now in the last few hours; otherwise destinations are scored on
     * frequency, recency and how close their usual time is to now. The place
     * the customer is standing at is never suggested.
     *
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return list<array{key: string, type: string, label: string, address: string, latitude: float, longitude: float, ride_count: int, typical_hour: int|null, typical_time_label: string|null, vehicle_type_id: int|null, reason: string}>
     */
    public function rideSuggestions(User $user, ?array $location = null, int $limit = 5, ?CarbonInterface $now = null): array
    {
        $now = ($now ?? now())->copy()->setTimezone($this->timezone());
        $hour = (int) $now->format('G');
        $places = $this->namedPlaces($user);
        $suggestions = [];

        $returnTrip = $this->returnTrip($user, $location, $now);
        if ($returnTrip) {
            $suggestions[] = $returnTrip;
        }

        $scored = [];
        foreach ($this->destinationClusters($user) as $cluster) {
            if ($location && self::distanceKm($location['latitude'], $location['longitude'], $cluster['latitude'], $cluster['longitude']) <= self::CLUSTER_RADIUS_KM) {
                continue;
            }
            if ($returnTrip && self::distanceKm($returnTrip['latitude'], $returnTrip['longitude'], $cluster['latitude'], $cluster['longitude']) <= self::CLUSTER_RADIUS_KM) {
                continue;
            }

            $hourGap = self::hourGap($hour, $cluster['typical_hour']);
            $habitual = $cluster['ride_count'] >= 2;
            $daysSince = max(0, $cluster['last_ride_at']->diffInDays($now));
            $score = $cluster['ride_count']
                + ($habitual && $hourGap <= 1 ? 3 : ($habitual && $hourGap <= 2 ? 1.5 : 0))
                + ($habitual && $now->isWeekday() === ($cluster['ride_count'] <= $cluster['weekday_rides'] * 2) ? 0.5 : 0)
                + max(0, 1 - $daysSince / 30);

            $name = $this->placeName($places, $cluster['latitude'], $cluster['longitude']);
            $time = self::hourLabel($cluster['typical_hour']);
            $reason = match (true) {
                $habitual && $hourGap <= 1 => "You usually ride here around {$time}",
                $habitual => "You've ridden here {$cluster['ride_count']} times",
                default => 'Your recent trip',
            };

            $scored[] = ['score' => $score, 'row' => [
                'key' => 'dest-'.round($cluster['latitude'], 4).'-'.round($cluster['longitude'], 4),
                'type' => $habitual ? ($hourGap <= 1 ? 'usual_time' : 'frequent') : 'recent',
                'label' => $name ?? self::shortAddress($cluster['address']),
                'address' => $cluster['address'],
                'latitude' => round($cluster['latitude'], 7),
                'longitude' => round($cluster['longitude'], 7),
                'ride_count' => $cluster['ride_count'],
                'typical_hour' => $habitual ? $cluster['typical_hour'] : null,
                'typical_time_label' => $habitual ? $time : null,
                'vehicle_type_id' => $cluster['vehicle_type_id'],
                'reason' => $reason,
            ]];
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        foreach ($scored as $item) {
            $suggestions[] = $item['row'];
        }

        return array_slice($suggestions, 0, max(1, $limit));
    }

    /**
     * When the customer usually leaves home and gets back, from rides that
     * start or end near home.
     *
     * @return array{home: array{label: string, latitude: float, longitude: float}, leaves_home_hour: int|null, returns_home_hour: int|null, rides_from_home: int, rides_to_home: int}|null
     */
    public function homePattern(User $user): ?array
    {
        $home = $this->home($user);
        if ($home === null) {
            return null;
        }

        $tz = $this->timezone();
        $leave = [];
        $return = [];

        foreach ($this->completedRides($user) as $ride) {
            $started = ($ride->trip_started_at ?? $ride->created_at)?->copy()->setTimezone($tz);
            if ($started === null) {
                continue;
            }

            if ($ride->pickup_latitude !== null
                && self::distanceKm((float) $ride->pickup_latitude, (float) $ride->pickup_longitude, $home['latitude'], $home['longitude']) <= self::HOME_RADIUS_KM) {
                $leave[] = (int) $started->format('G');
            }

            if (self::distanceKm((float) $ride->destination_latitude, (float) $ride->destination_longitude, $home['latitude'], $home['longitude']) <= self::HOME_RADIUS_KM) {
                $arrived = $ride->trip_completed_at?->copy()->setTimezone($tz)
                    ?? $started->copy()->addMinutes((int) ($ride->duration_min ?? 0));
                $return[] = (int) $arrived->format('G');
            }
        }

        if (count($leave) < self::MIN_HOME_RIDES && count($return) < self::MIN_HOME_RIDES) {
            return null;
        }

        return [
            'home' => $home,
            'leaves_home_hour' => count($leave) >= self::MIN_HOME_RIDES ? self::typicalHour($leave) : null,
            'returns_home_hour' => count($return) >= self::MIN_HOME_RIDES ? self::typicalHour($return) : null,
            'rides_from_home' => count($leave),
            'rides_to_home' => count($return),
        ];
    }

    /**
     * Delivery timing advice from ride habits: deliver after the customer
     * usually gets home, and say so when they are usually out right now.
     * With a store, the earliest bookable slot inside that window is picked.
     *
     * @return array{returns_home_hour: int|null, leaves_home_hour: int|null, away_now: bool, arriving_home_soon: bool, preferred_window: array{start: string, end: string, label: string}, message: string, recommended_slot: array{id: int, slot_date: string, label: string, starts_at: string}|null, based_on_rides: int}|null
     */
    public function deliveryTiming(User $user, ?Store $store = null, ?CarbonInterface $now = null): ?array
    {
        $pattern = $this->homePattern($user);
        if ($pattern === null || $pattern['returns_home_hour'] === null) {
            return null;
        }

        $now = ($now ?? now())->copy()->setTimezone($this->timezone());
        $hour = (int) $now->format('G');
        $returns = $pattern['returns_home_hour'];
        $leaves = $pattern['leaves_home_hour'];
        $windowStart = $returns;
        $windowEnd = min(24, $returns + 2);

        $awayNow = $leaves !== null && $leaves < $returns && $hour >= $leaves && $hour < $returns;
        $minutesToReturn = ($returns * 60) - ($hour * 60 + (int) $now->format('i'));
        $arrivingSoon = $minutesToReturn > 0 && $minutesToReturn <= 90;

        $returnLabel = self::hourLabel($returns);
        $windowLabel = self::hourLabel($windowStart).' – '.self::hourLabel($windowEnd % 24);
        $message = match (true) {
            $awayNow => "You're usually out at this time and back home around {$returnLabel}. Schedule delivery for {$windowLabel} so it reaches you at home.",
            $arrivingSoon => "You usually get home around {$returnLabel}. Order now and it will arrive as you get in.",
            default => "You usually get home around {$returnLabel}. A {$windowLabel} slot fits your day.",
        };

        return [
            'returns_home_hour' => $returns,
            'leaves_home_hour' => $leaves,
            'away_now' => $awayNow,
            'arriving_home_soon' => $arrivingSoon,
            'preferred_window' => [
                'start' => sprintf('%02d:00', $windowStart),
                'end' => sprintf('%02d:00', $windowEnd % 24),
                'label' => $windowLabel,
            ],
            'message' => $message,
            'recommended_slot' => $store ? $this->slotInWindow($store, $windowStart, $windowEnd) : null,
            'based_on_rides' => $pattern['rides_to_home'] + $pattern['rides_from_home'],
        ];
    }

    /**
     * The earliest bookable slot of the store starting inside [start, end).
     *
     * @return array{id: int, slot_date: string, label: string, starts_at: string}|null
     */
    public function slotInWindow(Store $store, int $startHour, int $endHour): ?array
    {
        $tz = $this->timezone();

        /** @var DeliverySlot|null $slot */
        $slot = app(DeliverySlotService::class)
            ->availabilityForStore($store)
            ->first(function (DeliverySlot $slot) use ($tz, $startHour, $endHour) {
                $hour = (int) $slot->startsAt()->setTimezone($tz)->format('G');

                return $hour >= $startHour && $hour < $endHour;
            });

        return $slot ? [
            'id' => (int) $slot->id,
            'slot_date' => $slot->localDate(),
            'label' => $slot->label,
            'starts_at' => $slot->startsAt()->toIso8601String(),
        ] : null;
    }

    /**
     * The customer's home: a saved place or address labelled home, else the
     * default address.
     *
     * @return array{label: string, latitude: float, longitude: float}|null
     */
    public function home(User $user): ?array
    {
        $saved = SavedPlace::query()
            ->where('user_id', $user->id)
            ->whereNotNull('latitude')
            ->get(['label', 'latitude', 'longitude'])
            ->first(fn (SavedPlace $p) => str_contains(mb_strtolower((string) $p->label), 'home'));
        if ($saved) {
            return ['label' => (string) $saved->label, 'latitude' => (float) $saved->latitude, 'longitude' => (float) $saved->longitude];
        }

        $addresses = Address::query()
            ->where('user_id', $user->id)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get(['label', 'type', 'is_default', 'latitude', 'longitude']);
        $address = $addresses->first(fn (Address $a) => str_contains(mb_strtolower((string) $a->label.' '.$a->type), 'home'))
            ?? $addresses->firstWhere('is_default', true);

        return $address
            ? ['label' => (string) ($address->label ?: 'Home'), 'latitude' => (float) $address->latitude, 'longitude' => (float) $address->longitude]
            : null;
    }

    /**
     * Offer the way back when the last ride ended near the customer within
     * the last six hours.
     *
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return array{key: string, type: string, label: string, address: string, latitude: float, longitude: float, ride_count: int, typical_hour: int|null, typical_time_label: string|null, vehicle_type_id: int|null, reason: string}|null
     */
    private function returnTrip(User $user, ?array $location, CarbonInterface $now): ?array
    {
        if ($location === null) {
            return null;
        }

        $last = $this->completedRides($user)->first();
        $endedAt = $last?->trip_completed_at ?? $last?->created_at;
        if (! $last || $last->pickup_latitude === null || ! $endedAt || $endedAt->lt($now->copy()->subHours(6))) {
            return null;
        }

        $atDestination = self::distanceKm($location['latitude'], $location['longitude'], (float) $last->destination_latitude, (float) $last->destination_longitude) <= 0.5;
        if (! $atDestination) {
            return null;
        }

        $name = $this->placeName($this->namedPlaces($user), (float) $last->pickup_latitude, (float) $last->pickup_longitude);
        $address = (string) ($last->pickup_address ?: 'Where you came from');

        return [
            'key' => 'return-'.$last->id,
            'type' => 'return_trip',
            'label' => $name ? "Back to {$name}" : 'Ride back',
            'address' => $address,
            'latitude' => round((float) $last->pickup_latitude, 7),
            'longitude' => round((float) $last->pickup_longitude, 7),
            'ride_count' => 1,
            'typical_hour' => null,
            'typical_time_label' => null,
            'vehicle_type_id' => $last->vehicle_type_id ? (int) $last->vehicle_type_id : null,
            'reason' => 'Head back to where your last ride started',
        ];
    }

    /**
     * Saved places and labelled addresses, used to name destinations.
     *
     * @return list<array{label: string, latitude: float, longitude: float}>
     */
    private function namedPlaces(User $user): array
    {
        $saved = SavedPlace::query()->where('user_id', $user->id)->whereNotNull('latitude')->get(['label', 'latitude', 'longitude'])
            ->map(fn (SavedPlace $p) => ['label' => (string) $p->label, 'latitude' => (float) $p->latitude, 'longitude' => (float) $p->longitude]);
        $addresses = Address::query()->where('user_id', $user->id)->whereNotNull('latitude')->whereNotNull('label')->get(['label', 'latitude', 'longitude'])
            ->map(fn (Address $a) => ['label' => (string) $a->label, 'latitude' => (float) $a->latitude, 'longitude' => (float) $a->longitude]);

        return $saved->concat($addresses)->filter(fn ($p) => $p['label'] !== '')->values()->all();
    }

    /**
     * @param  list<array{label: string, latitude: float, longitude: float}>  $places
     */
    private function placeName(array $places, float $lat, float $lng): ?string
    {
        foreach ($places as $place) {
            if (self::distanceKm($lat, $lng, $place['latitude'], $place['longitude']) <= self::CLUSTER_RADIUS_KM) {
                return $place['label'];
            }
        }

        return null;
    }

    /**
     * The median hour, so one late-night outlier does not skew a habit.
     *
     * @param  list<int>  $hours
     */
    public static function typicalHour(array $hours): int
    {
        if ($hours === []) {
            return 0;
        }

        sort($hours);

        return $hours[intdiv(count($hours) - 1, 2)];
    }

    public static function hourGap(int $a, int $b): int
    {
        $gap = abs($a - $b);

        return min($gap, 24 - $gap);
    }

    public static function hourLabel(int $hour): string
    {
        return Carbon::createFromTime($hour % 24)->format('g A');
    }

    public static function shortAddress(string $address): string
    {
        $first = trim(explode(',', $address)[0]);

        return $first !== '' ? $first : $address;
    }

    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
