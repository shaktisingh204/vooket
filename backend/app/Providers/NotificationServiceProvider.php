<?php

namespace App\Providers;

use App\Models\DispatchLog;
use App\Models\Order;
use App\Models\OtpCode;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\SosIncident;
use App\Observers\Notifications\OfferNotificationObserver;
use App\Observers\Notifications\OrderNotificationObserver;
use App\Observers\Notifications\RideNotificationObserver;
use App\Observers\Notifications\SafetyNotificationObserver;
use Illuminate\Support\ServiceProvider;

/**
 * Wires proposal §7.2 lifecycle events to the NotificationDispatcher via
 * model observers.
 */
class NotificationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->hydrateFirebaseCredentials();

        Order::observe(OrderNotificationObserver::class);
        Ride::observe(RideNotificationObserver::class);
        DispatchLog::observe(OfferNotificationObserver::class);
        RideRequest::observe(OfferNotificationObserver::class);
        SosIncident::observe(SafetyNotificationObserver::class);
        OtpCode::observe(SafetyNotificationObserver::class);
    }

    /**
     * FIREBASE_CREDENTIALS (service-account JSON, inline or a file path)
     * fills the discrete push credentials the integration resolver checks,
     * unless they are already set explicitly.
     */
    private function hydrateFirebaseCredentials(): void
    {
        $raw = config('notifications.fcm.service_account');
        if (! is_string($raw) || trim($raw) === '' || config('integrations.credentials.push.private_key')) {
            return;
        }

        $json = str_starts_with(ltrim($raw), '{') ? $raw : (is_readable($raw) ? (string) file_get_contents($raw) : '');
        $account = json_decode($json, true);
        if (! is_array($account)) {
            return;
        }

        foreach (['project_id', 'client_email', 'private_key'] as $key) {
            if (! empty($account[$key])) {
                config(["integrations.credentials.push.{$key}" => $account[$key]]);
            }
        }
    }
}
