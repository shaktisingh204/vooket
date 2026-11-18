<?php

namespace App\Observers\Notifications;

use App\Models\Driver;
use App\Models\Ride;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Facades\Log;

/**
 * Proposal §7.2 ride events for customer and driver, derived from Ride
 * status changes (RideService is not modified).
 */
class RideNotificationObserver
{
    public function __construct(protected NotificationDispatcher $notifications) {}

    public function updated(Ride $ride): void
    {
        if (! $ride->wasChanged('status')) {
            return;
        }

        try {
            $this->statusChanged($ride, strtoupper((string) $ride->status));
        } catch (\Throwable $e) {
            Log::warning('notifications.ride_observer_failed', ['error' => $e->getMessage()]);
        }
    }

    private function statusChanged(Ride $ride, string $status): void
    {
        switch ($status) {
            case Ride::STATUS_DRIVER_ASSIGNED:
                $this->customer($ride, 'ride.accepted');
                $this->driver($ride, 'driver.customer_pickup');
                break;
            case Ride::STATUS_DRIVER_ARRIVING:
                $this->customer($ride, 'ride.driver_arriving');
                break;
            case Ride::STATUS_DRIVER_ARRIVED:
                $this->customer($ride, 'ride.driver_arrived');
                break;
            case Ride::STATUS_IN_PROGRESS:
                $this->customer($ride, 'ride.started');
                $this->driver($ride, 'driver.trip_started');
                break;
            case Ride::STATUS_COMPLETED:
                $this->customer($ride, 'ride.completed');
                $this->driver($ride, 'driver.trip_completed');
                break;
            case Ride::STATUS_CANCELLED:
                $this->customer($ride, 'ride.cancelled');
                $this->driver($ride, 'driver.trip_cancelled');
                break;
            case Ride::STATUS_NO_DRIVER_FOUND:
                $this->customer($ride, 'ride.no_driver');
                break;
        }
    }

    private function vars(Ride $ride): array
    {
        $driver = $ride->driver_id ? Driver::query()->with('user:id,name')->find($ride->driver_id) : null;
        $plate = $ride->vehicle?->registration_number;

        return [
            'ride_number' => $ride->ride_number ?? $ride->id,
            'ride_id' => $ride->id,
            'driver_name' => $driver?->user?->name ?: 'Your driver',
            'vehicle' => $plate,
            'vehicle_suffix' => $plate ? " ({$plate})" : '',
            'customer_name' => $ride->user?->name ?: 'your rider',
            'pickup' => $ride->pickup_address ?: 'the pickup point',
            'destination' => $ride->destination_address ?: 'your destination',
            'fare' => number_format((float) ($ride->final_fare ?? $ride->estimated_fare ?? 0), 2),
        ];
    }

    private function options(Ride $ride, string $audience): array
    {
        return [
            'reference' => ['ride', $ride->id],
            'data' => [
                'ride_id' => $ride->id,
                'ride_number' => $ride->ride_number,
                'status' => $ride->status,
                'audience' => $audience,
            ],
        ];
    }

    private function customer(Ride $ride, string $key): void
    {
        $this->notifications->notify($ride->user_id, $key, $this->vars($ride), $this->options($ride, 'customer'));
    }

    private function driver(Ride $ride, string $key): void
    {
        if (! $ride->driver_id) {
            return;
        }
        $userId = Driver::query()->whereKey($ride->driver_id)->value('user_id');
        $this->notifications->notify($userId, $key, $this->vars($ride), $this->options($ride, 'driver'));
    }
}
