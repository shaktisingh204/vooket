<?php

namespace App\Observers\Realtime;

use App\Events\Realtime\UserNotificationCreated;
use App\Models\Notification;
use App\Support\Realtime\RealtimePublisher;

/**
 * Pushes new in-app inbox rows live as 'notification' on user.{id}.
 */
class NotificationRealtimeObserver
{
    public function created(Notification $notification): void
    {
        if (! $notification->user_id) {
            return;
        }

        RealtimePublisher::publish(new UserNotificationCreated((int) $notification->user_id, [
            'id' => (int) $notification->id,
            'title' => $notification->title,
            'body' => $notification->body,
            'type' => $notification->type,
            'reference_type' => $notification->reference_type,
            'reference_id' => $notification->reference_id,
            'data' => $notification->data,
            'image' => $notification->image,
            'created_at' => $notification->created_at?->toISOString(),
        ]));
    }
}
