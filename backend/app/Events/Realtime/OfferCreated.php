<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * 'offer.new' on partner.{id} (delivery offer) or driver.{id} (ride offer).
 */
class OfferCreated implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 2;

    /**
     * @param  'partner'|'driver'  $audience
     * @param  array<string, mixed>  $offer
     */
    public function __construct(
        public string $audience,
        public int $audienceId,
        public array $offer,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel($this->audience.'.'.$this->audienceId);
    }

    public function broadcastAs(): string
    {
        return 'offer.new';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->offer;
    }
}
