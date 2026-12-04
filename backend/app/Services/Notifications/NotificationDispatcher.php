<?php

namespace App\Services\Notifications;

use App\Jobs\SendUserNotification;
use App\Models\Notification;
use App\Models\User;
use App\Services\Integration\IntegrationManager;
use App\Support\Admins\PlatformAdmins;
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
     * Notify every active platform admin (PlatformAdmins: active, not banned,
     * super_admin role) — the same people SosIncidentService writes inbox
     * rows for.
     */
    public function notifyAdmins(string $key, array $vars = [], array $options = []): void
    {
        foreach (PlatformAdmins::activeIds() as $id) {
            $this->notify($id, $key, $vars, $options);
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
        // The dispatcher's lifecycle key is the canonical event id the apps
        // key off of (voice-prompt handler, notification routing); it wins
        // over any 'event' field a caller happens to put in options['data'].
        $data = array_merge((array) ($options['data'] ?? []), ['event' => $key]);
        [$refType, $refId] = array_pad((array) ($options['reference'] ?? []), 2, null);

        // Order lifecycle pushes travel with a top-level data.order_id so the
        // mobile handlers do not have to peek at reference_type/reference_id.
        if (! array_key_exists('order_id', $data) && $refType === 'order' && $refId !== null) {
            $data['order_id'] = $refId;
        }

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

        // The customer's notification_preferences (Settings screen) switch
        // off push + SMS for that category; the inbox row is still written.
        $optedOut = $this->optedOut($user, $key, (string) $template['type']);

        // A deactivated or banned account keeps its device tokens; never push
        // to it (covers jobs queued before the ban).
        if (($options['push'] ?? true) !== false && ! $optedOut && $user->isActive()) {
            $pushData = $data + array_filter([
                'notification_id' => $notification?->id,
                'type' => $template['type'],
                'reference_type' => $refType,
                'reference_id' => $refId,
            ], fn ($v) => $v !== null);

            $this->push->sendToUser($userId, $title, $body, $pushData, $options['app_ids'] ?? null);
        }

        if (! empty($options['sms']) && ! $optedOut && $template['sms'] && $user->phone) {
            try {
                // MSG91 sends through a DLT-approved flow: the flow id is the
                // otp credential the template names (sms_flow, e.g.
                // delivery_otp_flow_id) and template variables go by name.
                $sent = $this->integrations->otp()->send(
                    (string) $user->phone,
                    NotificationTemplateCatalog::render((string) $template['sms'], $vars),
                    array_filter([
                        'flow' => $template['sms_flow'] ?? null,
                        'variables' => array_filter($vars, fn ($value) => is_scalar($value)),
                    ])
                );
                if ($sent === false) {
                    Log::warning('notifications.sms_not_sent', ['key' => $key]);
                }
            } catch (\Throwable $e) {
                Log::warning('notifications.sms_failed', ['key' => $key, 'error' => $e->getMessage()]);
            }
        }

        return $notification;
    }

    /**
     * Templates that are never filtered by preferences: security codes and
     * safety alerts must always reach the user.
     */
    private const PREFERENCE_EXEMPT = ['order.delivery_otp', 'admin.sos'];

    /**
     * The notification_preferences key that governs a template, or null when
     * the template is not user-controllable.
     *   order_updates  customer order.* / ride.* status notifications
     *   promotions     offer / promotion / marketing templates
     * Vendor, partner, driver and admin operational notifications are never
     * filtered.
     */
    public static function preferenceKeyFor(string $key, string $type): ?string
    {
        if (in_array($key, self::PREFERENCE_EXEMPT, true)) {
            return null;
        }
        if (in_array($type, ['promotion', 'promo', 'marketing'], true)
            || preg_match('/^(promo|promotion|promotions|marketing)\./', $key) === 1) {
            return 'promotions';
        }
        if (str_starts_with($key, 'order.') || str_starts_with($key, 'ride.')) {
            return 'order_updates';
        }

        return null;
    }

    private function optedOut(User $user, string $key, string $type): bool
    {
        $prefKey = self::preferenceKeyFor($key, $type);
        if ($prefKey === null) {
            return false;
        }
        $prefs = $user->notification_preferences;
        if (! is_array($prefs) || ! array_key_exists($prefKey, $prefs)) {
            return false;
        }

        return filter_var($prefs[$prefKey], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false;
    }
}
