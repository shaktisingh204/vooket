<?php

namespace Tests\Feature\Notifications;

use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The customer app's Settings toggles (notification_preferences) must stop
 * the matching pushes: order_updates for order.* / ride.* and promotions for
 * promotional templates. Safety/OTP templates are never filtered, and the
 * in-app inbox row is still written.
 */
class NotificationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private FakePushNotificationService $push;

    protected function setUp(): void
    {
        parent::setUp();

        $this->push = new FakePushNotificationService;
        $this->app->instance(PushNotificationService::class, $this->push);
    }

    private function customer(?array $prefs): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'name' => 'Pref Customer '.$n,
            'phone' => '98000000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'password' => Hash::make('secret'),
            'user_type' => 'customer',
            'is_active' => true,
            'notification_preferences' => $prefs,
        ]);
    }

    private function dispatcher(): NotificationDispatcher
    {
        return $this->app->make(NotificationDispatcher::class);
    }

    private function pushedTo(int $userId): int
    {
        return count(array_filter($this->push->sent, fn ($s) => $s['user_id'] === $userId));
    }

    public function test_order_updates_off_skips_order_and_ride_push_but_keeps_inbox(): void
    {
        $user = $this->customer(['order_updates' => false, 'promotions' => true]);

        $this->dispatcher()->deliver($user->id, 'order.accepted', ['order_number' => 'ORD1', 'vendor_name' => 'Cafe']);
        $this->dispatcher()->deliver($user->id, 'ride.started', ['destination' => 'Home']);

        $this->assertSame(0, $this->pushedTo($user->id));
        $this->assertSame(2, Notification::where('user_id', $user->id)->count());
    }

    public function test_promotions_off_skips_promotional_push(): void
    {
        NotificationTemplate::create([
            'key' => 'promo.weekend', 'name' => 'Weekend deal', 'type' => 'promotion',
            'title_template' => 'Weekend deal', 'body_template' => '50% off', 'is_active' => true,
        ]);
        $user = $this->customer(['order_updates' => true, 'promotions' => false]);

        $this->dispatcher()->deliver($user->id, 'promo.weekend');
        $this->assertSame(0, $this->pushedTo($user->id));

        // Order updates are still on.
        $this->dispatcher()->deliver($user->id, 'order.delivered', ['order_number' => 'ORD2']);
        $this->assertSame(1, $this->pushedTo($user->id));
    }

    public function test_delivery_otp_is_never_filtered(): void
    {
        $user = $this->customer(['order_updates' => false, 'promotions' => false]);

        $this->dispatcher()->deliver($user->id, 'order.delivery_otp', ['order_number' => 'ORD3', 'otp' => '1234']);

        $this->assertSame(1, $this->pushedTo($user->id));
    }

    public function test_missing_preferences_default_to_on(): void
    {
        $user = $this->customer(null);

        $this->dispatcher()->deliver($user->id, 'order.accepted', ['order_number' => 'ORD4', 'vendor_name' => 'Cafe']);

        $this->assertSame(1, $this->pushedTo($user->id));
    }

    public function test_operational_templates_are_not_controlled_by_customer_preferences(): void
    {
        $this->assertNull(NotificationDispatcher::preferenceKeyFor('vendor.order_new', 'order'));
        $this->assertNull(NotificationDispatcher::preferenceKeyFor('partner.offer_new', 'order'));
        $this->assertNull(NotificationDispatcher::preferenceKeyFor('driver.ride_request', 'ride'));
        $this->assertNull(NotificationDispatcher::preferenceKeyFor('admin.sos', 'system'));
        $this->assertSame('order_updates', NotificationDispatcher::preferenceKeyFor('ride.cancelled', 'ride'));
    }
}
