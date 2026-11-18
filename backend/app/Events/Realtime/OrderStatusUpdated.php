<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * 'order.status' on order.{id}, plus the owning vendor, the assigned partner
 * and the admin channel so every live board can refresh without polling.
 */
class OrderStatusUpdated implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 3;

    public function __construct(
        public int $orderId,
        public string $status,
        public string $updatedAt,
        public ?int $vendorId = null,
        public ?int $deliveryPartnerId = null,
        public ?string $previousStatus = null,
    ) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('order.'.$this->orderId), new PrivateChannel('admin')];

        if ($this->vendorId) {
            $channels[] = new PrivateChannel('vendor.'.$this->vendorId);
        }

        if ($this->deliveryPartnerId) {
            $channels[] = new PrivateChannel('partner.'.$this->deliveryPartnerId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'order.status';
    }

    /**
     * @return array{order_id: int, status: string, previous_status: string|null, updated_at: string}
     */
    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->orderId,
            'status' => $this->status,
            'previous_status' => $this->previousStatus,
            'updated_at' => $this->updatedAt,
        ];
    }
}
