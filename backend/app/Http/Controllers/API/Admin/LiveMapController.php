<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use App\Models\Zone;
use App\Services\RideService;
use App\Services\Tracking\OrderTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Live operations map (module `live_map`): every online delivery partner and
 * ride driver at their last reported location with their status, customers
 * with an active order (delivery address, the courier's live position once
 * assigned, and the customer's own live location while their app shares it)
 * and the pickup / drop (plus the rider's live location) of every active ride.
 *
 * The admin page polls this endpoint, so it returns plain coordinates only,
 * never KYC, bank or token data.
 */
class LiveMapController extends BaseController
{
    public const TYPES = ['partners', 'drivers', 'orders', 'rides'];

    /** Order statuses that count as an active order on the map. */
    public const ACTIVE_ORDER_STATUSES = [
        'PENDING', 'ACCEPTED', 'CONFIRMED', 'PREPARING', 'PICKING', 'PROCESSING', 'PACKING', 'PACKED', 'READY',
        'PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED',
    ];

    /** Upper bound per layer so one poll can never return an unbounded payload. */
    private const LIMIT = 500;

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'zone_id' => 'nullable|integer',
            'types' => 'nullable|array',
            'types.*' => ['string', Rule::in(self::TYPES)],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $filters = $validator->validated();
        $zoneId = isset($filters['zone_id']) ? (int) $filters['zone_id'] : null;
        $types = $filters['types'] ?? self::TYPES;

        $partners = in_array('partners', $types, true) ? $this->partners($zoneId) : [];
        $drivers = in_array('drivers', $types, true) ? $this->drivers($zoneId) : [];
        $orders = in_array('orders', $types, true) ? $this->orders($zoneId) : [];
        $rides = in_array('rides', $types, true) ? $this->rides($zoneId) : [];

        return $this->success([
            'partners' => $partners,
            'drivers' => $drivers,
            'orders' => $orders,
            'rides' => $rides,
            'zones' => Zone::query()->orderBy('name')->get(['id', 'name', 'center_latitude', 'center_longitude'])
                ->map(fn (Zone $zone) => [
                    'id' => $zone->id,
                    'name' => $zone->name,
                    'latitude' => $zone->center_latitude !== null ? (float) $zone->center_latitude : null,
                    'longitude' => $zone->center_longitude !== null ? (float) $zone->center_longitude : null,
                ])->values(),
            'counts' => [
                'partners_online' => count($partners),
                'partners_on_order' => collect($partners)->where('status', 'on_order')->count(),
                'drivers_online' => count($drivers),
                'drivers_on_ride' => collect($drivers)->where('status', 'on_ride')->count(),
                'active_orders' => count($orders),
                'active_rides' => count($rides),
            ],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function partners(?int $zoneId): array
    {
        $partners = DeliveryPartner::query()
            ->with('user:id,name,phone')
            ->where('is_online', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->when($zoneId, fn ($q) => $q->where('current_zone_id', $zoneId))
            ->orderByDesc('last_location_at')
            ->limit(self::LIMIT)
            ->get();

        $activeOrders = Order::query()
            ->whereIn('delivery_partner_id', $partners->pluck('id'))
            ->whereIn('status', self::caseless(OrderTrackingService::ACTIVE_TRACKING_STATUSES))
            ->get(['id', 'order_number', 'delivery_partner_id', 'status'])
            ->groupBy('delivery_partner_id');

        return $partners->map(function (DeliveryPartner $partner) use ($activeOrders): array {
            $orders = $activeOrders->get($partner->id, collect());

            return [
                'id' => $partner->id,
                'name' => $partner->user?->name,
                'phone' => $partner->user?->phone,
                'vehicle_type' => $partner->vehicle_type,
                'latitude' => (float) $partner->latitude,
                'longitude' => (float) $partner->longitude,
                'heading' => $partner->heading !== null ? (float) $partner->heading : null,
                'zone_id' => $partner->current_zone_id,
                'last_location_at' => $partner->last_location_at?->toIso8601String(),
                'status' => $orders->isNotEmpty() ? 'on_order' : 'idle',
                'orders' => $orders->map(fn (Order $order) => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'status' => strtoupper((string) $order->status),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function drivers(?int $zoneId): array
    {
        $drivers = Driver::query()
            ->with('user:id,name,phone')
            ->where('is_online', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->when($zoneId, fn ($q) => $q->where('current_zone_id', $zoneId))
            ->orderByDesc('last_location_at')
            ->limit(self::LIMIT)
            ->get();

        $activeRides = Ride::query()
            ->whereIn('driver_id', $drivers->pluck('id'))
            ->whereIn('status', RideService::DRIVER_ACTIVE_STATUSES)
            ->get(['id', 'ride_number', 'driver_id', 'status'])
            ->keyBy('driver_id');

        return $drivers->map(function (Driver $driver) use ($activeRides): array {
            $ride = $activeRides->get($driver->id);

            return [
                'id' => $driver->id,
                'name' => $driver->user?->name,
                'phone' => $driver->user?->phone,
                'latitude' => (float) $driver->latitude,
                'longitude' => (float) $driver->longitude,
                'heading' => $driver->heading !== null ? (float) $driver->heading : null,
                'zone_id' => $driver->current_zone_id,
                'last_location_at' => $driver->last_location_at?->toIso8601String(),
                'status' => $ride !== null ? 'on_ride' : 'idle',
                'ride' => $ride === null ? null : [
                    'id' => $ride->id,
                    'ride_number' => $ride->ride_number,
                    'status' => $ride->status,
                ],
            ];
        })->values()->all();
    }

    /**
     * Customers with an active order: the delivery address, and the
     * assigned courier's live position as the order's live location.
     *
     * @return list<array<string, mixed>>
     */
    private function orders(?int $zoneId): array
    {
        return Order::query()
            ->with(['user:id,name,live_latitude,live_longitude,live_location_accuracy,live_location_at', 'deliveryPartner:id,latitude,longitude,last_location_at'])
            ->whereIn('status', self::caseless(self::ACTIVE_ORDER_STATUSES))
            ->when($zoneId, fn ($q) => $q->where('drop_zone_id', $zoneId))
            ->latest('id')
            ->limit(self::LIMIT)
            ->get(['id', 'order_number', 'user_id', 'order_type', 'status', 'delivery_partner_id', 'drop_zone_id', 'delivery_address_snapshot', 'created_at'])
            ->map(function (Order $order): ?array {
                $snapshot = is_array($order->delivery_address_snapshot) ? $order->delivery_address_snapshot : [];
                $latitude = $snapshot['latitude'] ?? null;
                $longitude = $snapshot['longitude'] ?? null;

                if ($latitude === null || $longitude === null) {
                    return null;
                }

                $partner = $order->deliveryPartner;
                $live = $partner !== null && $partner->latitude !== null && $partner->longitude !== null;

                return [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_type' => $order->order_type,
                    'status' => strtoupper((string) $order->status),
                    'customer_name' => $order->user?->name,
                    'zone_id' => $order->drop_zone_id,
                    'delivery_latitude' => (float) $latitude,
                    'delivery_longitude' => (float) $longitude,
                    'delivery_address' => trim(implode(', ', array_filter([
                        $snapshot['address_line_1'] ?? null,
                        $snapshot['city'] ?? null,
                    ]))) ?: null,
                    'partner_id' => $order->delivery_partner_id,
                    'live_latitude' => $live ? (float) $partner->latitude : null,
                    'live_longitude' => $live ? (float) $partner->longitude : null,
                    'live_updated_at' => $live ? $partner->last_location_at?->toIso8601String() : null,
                    ...self::customerLive($order->user),
                    'created_at' => $order->created_at?->toIso8601String(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rides(?int $zoneId): array
    {
        return Ride::query()
            ->with('user:id,name,live_latitude,live_longitude,live_location_accuracy,live_location_at')
            ->whereIn('status', RideManagementController::ACTIVE_STATUSES)
            ->when($zoneId, fn ($q) => $q->where('pickup_zone_id', $zoneId))
            ->latest('id')
            ->limit(self::LIMIT)
            ->get()
            ->filter(fn (Ride $ride) => $ride->pickup_latitude !== null && $ride->pickup_longitude !== null)
            ->map(fn (Ride $ride) => [
                'id' => $ride->id,
                'ride_number' => $ride->ride_number,
                'status' => $ride->status,
                'customer_name' => $ride->user?->name,
                ...self::customerLive($ride->user),
                'driver_id' => $ride->driver_id,
                'zone_id' => $ride->pickup_zone_id,
                'pickup' => [
                    'latitude' => (float) $ride->pickup_latitude,
                    'longitude' => (float) $ride->pickup_longitude,
                    'address' => $ride->pickup_address,
                ],
                'drop' => $ride->destination_latitude === null || $ride->destination_longitude === null ? null : [
                    'latitude' => (float) $ride->destination_latitude,
                    'longitude' => (float) $ride->destination_longitude,
                    'address' => $ride->destination_address,
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * The ordering customer's own device position (POST /customer/location),
     * only while it is fresh; null fields when the customer has not shared it
     * or it is older than tracking.customer_live_location.stale_after_minutes.
     *
     * @return array{customer_live_latitude: float|null, customer_live_longitude: float|null, customer_live_accuracy: float|null, customer_live_updated_at: string|null}
     */
    private static function customerLive(?User $user): array
    {
        $staleAfter = (int) config('tracking.customer_live_location.stale_after_minutes', 15);
        $fresh = $user !== null
            && $user->live_latitude !== null
            && $user->live_longitude !== null
            && $user->live_location_at !== null
            && $user->live_location_at->gte(now()->subMinutes($staleAfter));

        return [
            'customer_live_latitude' => $fresh ? (float) $user->live_latitude : null,
            'customer_live_longitude' => $fresh ? (float) $user->live_longitude : null,
            'customer_live_accuracy' => $fresh && $user->live_location_accuracy !== null ? (float) $user->live_location_accuracy : null,
            'customer_live_updated_at' => $fresh ? $user->live_location_at->toIso8601String() : null,
        ];
    }

    /**
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private static function caseless(array $statuses): array
    {
        return [...$statuses, ...array_map('strtolower', $statuses)];
    }
}
