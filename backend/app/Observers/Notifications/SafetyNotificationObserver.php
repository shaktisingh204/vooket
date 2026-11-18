<?php

namespace App\Observers\Notifications;

use App\Models\Order;
use App\Models\OtpCode;
use App\Models\SosIncident;
use App\Services\DeliveryOtpService;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * SOS incidents -> push to every admin (inbox row written by SosIncidentService); delivery OTP issued -> optional SMS to the
 * customer (config notifications.sms.delivery_otp).
 */
class SafetyNotificationObserver
{
    public function __construct(protected NotificationDispatcher $notifications) {}

    public function created(Model $model): void
    {
        try {
            if ($model instanceof SosIncident) {
                $this->sos($model);
            } elseif ($model instanceof OtpCode) {
                $this->deliveryOtp($model);
            }
        } catch (\Throwable $e) {
            Log::warning('notifications.safety_observer_failed', ['error' => $e->getMessage()]);
        }
    }

    private function sos(SosIncident $incident): void
    {
        $ride = $incident->ride;

        $this->notifications->notifyAdmins('admin.sos', [
            'ride_number' => $ride?->ride_number ?? $incident->ride_id,
            'reporter' => $incident->user?->name ?: 'A rider',
            'message' => (string) ($incident->message ?? ''),
        ], [
            'reference' => [SosIncident::class, $incident->id],
            // SosIncidentService already writes the admin inbox row; this
            // adds the push so on-call admins are alerted immediately.
            'inbox' => false,
            'data' => [
                'sos_incident_id' => $incident->id,
                'ride_id' => $incident->ride_id,
                'latitude' => $incident->latitude,
                'longitude' => $incident->longitude,
                'audience' => 'admin',
            ],
        ]);
    }

    private function deliveryOtp(OtpCode $code): void
    {
        if (! config('notifications.sms.delivery_otp', false)
            || $code->purpose !== DeliveryOtpService::PURPOSE_DELIVERY
            || ! $code->order_id) {
            return;
        }

        $order = Order::query()->find($code->order_id);
        if (! $order) {
            return;
        }

        $this->notifications->notify($order->user_id, 'order.delivery_otp', [
            'order_number' => $order->order_number ?? $order->id,
            'otp' => (string) $code->otp,
        ], [
            'reference' => ['order', $order->id],
            'sms' => true,
            'inbox' => false,
            'push' => false,
        ]);
    }
}
