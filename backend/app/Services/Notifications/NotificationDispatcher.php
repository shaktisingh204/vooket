<?php

namespace App\Services\Notifications;

use App\Jobs\SendUserNotification;
use App\Models\Notification;
use App\Models\User;
use App\Services\Integration\IntegrationManager;
use Illuminate\Support\Facades\Log;

/**
 * Single entry point for transactional notifications (proposal §7.2).
 *
 * notify() queues a SendUserNotification job (after the surrounding DB
 * transaction commits); the job calls deliver(), which writes the in-app
 * inbox row, pushes to the user's devices (Expo / FCM v1), optionally sends
 * an SMS. The realtime 'notification' broadcast on user.{id} is fired by
 * NotificationRealtimeObserver when the inbox row is created.
 *
 * Options:
 *   data           extra payload merged into inbox data + push data
 *   reference      [type, id] stored on the inbox row (e.g. ['order', 12])
 *   app_ids        restrict push to these app_ids
 *   sms            true to also send the template's SMS text to the user's phone
 *   inbox / push   false to skip that channel
 */
class NotificationDispatcher
{
    public function __construct(
        protected NotificationTemplateCatalog $templates,
        protected PushNotificationService $push,
        protected IntegrationManager $integrations,
    ) {}

    public function notify(?int $userId, string $key, array $vars = [], array $options = []): void
    {
        if (! $userId || ! config('notifications.enabled', true)) {
            return;
        }

        try {
            $pending = SendUserNotification::dispatch($userId, $key, $vars, $options)->afterCommit();
            if ($queue = config('notifications.queue')) {
                $pending->onQueue($queue);
            }
        } catch (\Throwable $e) {
            Log::warning('notifications.dispatch_failed', ['key' => $key, 'user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Notify every platform admin (super_admin role, or admin user_type).
     */
    public function notifyAdmins(string $key, array $vars = [], array $options = []): void
    {
        $ids = User::query()
            ->where(function ($q) {
                $q->whereHas('roles', fn ($r) => $r->where('slug', 'super_admin'))
                    ->orWhereIn('user_type', ['admin', 'super_admin']);
            })
            ->pluck('id');

        foreach ($ids as $id) {
            $this->notify((int) $id, $key, $vars, $options);
        }
    }

    /**
     * Deliver synchronously. Returns the inbox row (null when the template is
     * disabled/unknown or the inbox channel was skipped).
     */
    public function deliver(int $userId, string $key, array $vars = [], array $options = []): ?Notification
    {
        $template = $this->templates->resolve($key);
        if ($template === null) {
            return null;
        }

        $user = User::query()->find($userId);
        if (! $user) {
            return null;
        }

        $title = NotificationTemplateCatalog::render($template['title'], $vars);
        $body = NotificationTemplateCatalog::render($template['body'], $vars);
        $data = array_merge(['event' => $key], (array) ($options['data'] ?? []));
        [$refType, $refId] = array_pad((array) ($options['reference'] ?? []), 2, null);

        $notification = null;
        if (($options['inbox'] ?? true) !== false) {
            $notification = Notification::create([
                'user_id' => $userId,
                'title' => $title,
                'body' => $body,
                'type' => $template['type'],
                'channel' => 'in_app',
                'reference_type' => $refType,
                'reference_id' => $refId,
                'data' => $data,
                'is_read' => false,
                'sent_at' => now(),
            ]);
        }

        if (($options['push'] ?? true) !== false) {
            $pushData = $data + array_filter([
                'notification_id' => $notification?->id,
                'type' => $template['type'],
                'reference_type' => $refType,
                'reference_id' => $refId,
            ], fn ($v) => $v !== null);

            $this->push->sendToUser($userId, $title, $body, $pushData, $options['app_ids'] ?? null);
        }

        if (! empty($options['sms']) && $template['sms'] && $user->phone) {
            try {
                $this->integrations->otp()->send(
                    (string) $user->phone,
                    NotificationTemplateCatalog::render((string) $template['sms'], $vars)
                );
            } catch (\Throwable $e) {
                Log::warning('notifications.sms_failed', ['key' => $key, 'error' => $e->getMessage()]);
            }
        }

        return $notification;
    }
}
