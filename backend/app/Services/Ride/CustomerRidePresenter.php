<?php

namespace App\Services\Ride;

use App\Models\Driver;
use App\Models\Ride;

/**
 * Shapes a ride for the customer who booked it.
 *
 * The customer is the only party that ever receives the trip-start OTP (they
 * read it to the driver). The assigned driver is reduced to what the booking
 * and tracking screens render: name, photo, rating and vehicle. Contact
 * number and live position are only shared while the trip is active, and
 * never any KYC, bank or document data.
 */
class CustomerRidePresenter
{
    /**
     * Statuses during which the customer needs to reach and locate the driver.
     *
     * @var list<string>
     */
    public const ACTIVE_STATUSES = [
        Ride::STATUS_DRIVER_ASSIGNED,
        Ride::STATUS_DRIVER_ARRIVING,
        Ride::STATUS_DRIVER_ARRIVED,
        Ride::STATUS_IN_PROGRESS,
    ];

    /**
     * @return array<string, mixed>
     */
    public function present(Ride $ride): array
    {
        $payload = $ride->makeVisible('otp')->toArray();

        // What the customer still owes on the trip (or got credited back),
        // so ride detail and history can offer "Pay now".
        $payload['payment_summary'] = app(RidePaymentService::class)->customerSummary($ride);

        if ($ride->relationLoaded('driver')) {
            $payload['driver'] = $ride->driver ? $this->driver($ride->driver, $ride) : null;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function driver(Driver $driver, Ride $ride): array
    {
        $isActive = in_array($ride->status, self::ACTIVE_STATUSES, true);
        $user = $driver->user;
        $phone = $isActive ? ($user?->phone ?: null) : null;

        return [
            'id' => $driver->id,
            'name' => $user?->name ?: 'Driver',
            'photo' => $user?->avatar,
            'phone' => $phone,
            'rating' => $driver->rating,
            'rating_count' => (int) $driver->rating_count,
            'vehicle_type' => $driver->vehicleType ? [
                'id' => $driver->vehicleType->id,
                'name' => $driver->vehicleType->name,
            ] : null,
            'vehicle_number' => $driver->vehicle_number,
            'vehicle_model' => $driver->vehicle_model,
            'vehicle_color' => $driver->vehicle_color,
            'latitude' => $isActive ? $driver->latitude : null,
            'longitude' => $isActive ? $driver->longitude : null,
            'heading' => $isActive ? $driver->heading : null,
            'last_location_at' => $isActive ? $driver->last_location_at?->toISOString() : null,
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $phone,
                'avatar' => $user->avatar,
            ] : null,
        ];
    }
}
