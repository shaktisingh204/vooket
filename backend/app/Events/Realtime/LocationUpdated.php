<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * 'location' on order.{id} (delivery partner) or ride.{id} (driver).
 */
class LocationUpdated implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 1;

    /**
     * @param  'order'|'ride'  $subject
     */
    public function __construct(
        public string $subject,
        public int $subjectId,
        public float $lat,
        public float $lng,
        public ?float $heading,
        public string $at,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel($this->subject.'.'.$this->subjectId);
    }

    public function broadcastAs(): string
    {
        return 'location';
    }

    /**
     * @return array{lat: float, lng: float, heading: float|null, at: string}
     */
    public function broadcastWith(): array
    {
        return [
            'lat' => $this->lat,
            'lng' => $this->lng,
            'heading' => $this->heading,
            'at' => $this->at,
        ];
    }
}
