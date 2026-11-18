<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * 'ride.status' on ride.{id}, plus the assigned driver and the admin channel.
 */
class RideStatusUpdated implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 3;

    public function __construct(
        public int $rideId,
        public string $status,
        public string $updatedAt,
        public ?int $driverId = null,
        public ?string $previousStatus = null,
    ) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('ride.'.$this->rideId), new PrivateChannel('admin')];

        if ($this->driverId) {
            $channels[] = new PrivateChannel('driver.'.$this->driverId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'ride.status';
    }

    /**
     * @return array{ride_id: int, status: string, previous_status: string|null, updated_at: string}
     */
    public function broadcastWith(): array
    {
        return [
            'ride_id' => $this->rideId,
            'status' => $this->status,
            'previous_status' => $this->previousStatus,
            'updated_at' => $this->updatedAt,
        ];
    }
}
