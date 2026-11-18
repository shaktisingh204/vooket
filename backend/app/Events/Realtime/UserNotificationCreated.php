<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * 'notification' on user.{id} — in-app inbox items pushed live.
 */
class UserNotificationCreated implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 2;

    /**
     * @param  array<string, mixed>  $notification
     */
    public function __construct(
        public int $userId,
        public array $notification,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('user.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'notification';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->notification;
    }
}
