<?php

namespace App\Http\Controllers\API;

use App\Models\Order;
use App\Models\Ride;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's in-progress Food / Grocery orders and ride, in the compact
 * shape the home "track order" card needs: a thumbnail, the outlet name, a
 * plain-English status line and where tracking lives.
 *
 * Delivered, cancelled and failed records are never returned, nor are prepaid
 * orders still waiting for their payment (they are not live yet).
 */
class ActiveOrderController extends BaseController
{
    /** Order statuses after which there is nothing left to track. */
    public const FINISHED_ORDER_STATUSES = ['DELIVERED', 'CANCELLED', 'REJECTED', 'FAILED', 'REFUNDED', 'RETURNED', 'EXPIRED'];

    /** Ride statuses after which there is nothing left to track. */
    public const FINISHED_RIDE_STATUSES = [Ride::STATUS_COMPLETED, 'TRIP_COMPLETED', Ride::STATUS_CANCELLED, Ride::STATUS_NO_DRIVER_FOUND];

    private const MAX_ORDERS = 5;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $orders = Order::query()
            ->where('user_id', $user->id)
            ->whereIn('order_type', ['food', 'grocery'])
            ->whereNotIn('status', self::FINISHED_ORDER_STATUSES)
            ->where('created_at', '>=', now()->subDays(2))
            ->with(['restaurant.vendor', 'store.vendor', 'vendor'])
            ->withCount('items')
            ->latest()
            ->limit(self::MAX_ORDERS * 2)
            ->get()
            ->reject(fn (Order $order) => $order->isAwaitingOnlinePayment())
            ->take(self::MAX_ORDERS)
            ->map(fn (Order $order) => $this->orderCard($order))
            ->values();

        $ride = Ride::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', self::FINISHED_RIDE_STATUSES)
            ->where('created_at', '>=', now()->subDay())
            ->with('vehicleType')
            ->latest()
            ->first();

        return $this->success([
            'orders' => $orders,
            'ride' => $ride === null ? null : $this->rideCard($ride),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderCard(Order $order): array
    {
        $outlet = $order->order_type === 'grocery' ? $order->store : $order->restaurant;

        return [
            'kind' => $order->order_type,
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'status_text' => $this->orderStatusText((string) $order->status, (string) $order->order_type),
            'title' => $outlet?->name ?? $order->vendor?->business_name ?? 'Your order',
            'image' => $outlet?->logo ?? $outlet?->cover_image,
            'items_count' => (int) $order->items_count,
            'placed_at' => $order->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rideCard(Ride $ride): array
    {
        return [
            'kind' => 'ride',
            'id' => $ride->id,
            'ride_number' => $ride->ride_number,
            'status' => $ride->status,
            'status_text' => $this->rideStatusText((string) $ride->status),
            'title' => $ride->destination_address ? 'Ride to '.$ride->destination_address : 'Your ride',
            'vehicle' => $ride->vehicleType?->name,
            'vehicle_code' => $ride->vehicleType?->code,
            'placed_at' => $ride->created_at?->toIso8601String(),
        ];
    }

    private function orderStatusText(string $status, string $type): string
    {
        $outlet = $type === 'grocery' ? 'store' : 'restaurant';

        return match ($status) {
            'SCHEDULED' => 'Order scheduled',
            'PENDING', 'PLACED' => "Waiting for the {$outlet} to accept",
            'ACCEPTED', 'CONFIRMED' => 'Order accepted',
            'PREPARING' => $type === 'grocery' ? 'Packing your order' : 'Preparing your order',
            'PICKING', 'PROCESSING', 'PACKED' => 'Packing your order',
            'READY' => 'Order is ready, a delivery partner is on the way',
            'PARTNER_ASSIGNED' => 'Delivery partner assigned',
            'PICKED_UP', 'OUT_FOR_DELIVERY' => 'Out for delivery',
            'ARRIVED' => 'Delivery partner has arrived',
            default => 'Order in progress',
        };
    }

    private function rideStatusText(string $status): string
    {
        return match ($status) {
            Ride::STATUS_REQUESTING, 'REQUESTED', 'SEARCHING_DRIVER' => 'Finding a driver',
            Ride::STATUS_DRIVER_ASSIGNED, Ride::STATUS_DRIVER_ARRIVING => 'Driver arriving',
            Ride::STATUS_DRIVER_ARRIVED => 'Driver has arrived',
            Ride::STATUS_IN_PROGRESS, 'TRIP_STARTED', 'TRIP_IN_PROGRESS' => 'On the way to your destination',
            default => 'Ride in progress',
        };
    }
}
