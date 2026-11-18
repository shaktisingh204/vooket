<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * 'order.new' / 'order.cancelled' on vendor.{id}. The payload carries only
 * order identifiers and totals, never customer PII.
 */
class VendorOrderEvent implements ShouldBroadcast
{
    use Dispatchable;

    public const NEW = 'order.new';

    public const CANCELLED = 'order.cancelled';

    public int $tries = 3;

    /**
     * @param  array<string, mixed>  $order
     */
    public function __construct(
        public string $name,
        public int $vendorId,
        public array $order,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('vendor.'.$this->vendorId);
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->order;
    }
}
