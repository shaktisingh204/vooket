<?php

namespace Tests\Feature\Notifications;

use App\Infrastructure\Interfaces\SmsProviderInterface;
use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Models\Order;
use App\Models\OtpCode;
use App\Models\PushToken;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\Role;
use App\Models\SosIncident;
use App\Models\User;
use App\Models\Vendor;
use App\Services\DeliveryOtpService;
use App\Services\Integration\IntegrationManager;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationEventsTest extends TestCase
{
    use RefreshDatabase;

    private FakePushNotificationService $push;

    protected function setUp(): void
    {
        parent::setUp();

        $this->push = new FakePushNotificationService;
        $this->app->instance(PushNotificationService::class, $this->push);
    }

    public function test_food_order_lifecycle_notifies_customer_vendor_and_partner(): void
    {
        [$order, $vendorUser] = $this->makeOrder();
        $customerId = $order->user_id;

        $this->assertNotified($customerId, 'order.placed');
        $this->assertNotified($vendorUser->id, 'vendor.order_new');

        $order->update(['status' => 'ACCEPTED']);
        $this->assertNotified($customerId, 'order.accepted');

        $order->update(['status' => 'PREPARING']);
        $this->assertNotified($customerId, 'order.preparing');

        $order->update(['status' => 'READY']);
        $this->assertNotified($customerId, 'order.ready');

        [$partner, $partnerUser] = $this->makePartner();
        $order->update(['status' => 'PARTNER_ASSIGNED', 'delivery_partner_id' => $partner->id]);
        $this->assertNotified($customerId, 'order.partner_assigned');
        $this->assertNotified($partnerUser->id, 'partner.delivery_assigned');

        $order->update(['status' => 'PICKED_UP']);
        $this->assertNotified($customerId, 'order.out_for_delivery');
        $this->assertNotified($vendorUser->id, 'vendor.order_status');

        $order->update(['status' => 'DELIVERED']);
        $this->assertNotified($customerId, 'order.delivered');
        $this->assertNotified($partnerUser->id, 'partner.delivery_completed');

        $row = Notification::where('user_id', $customerId)->where('reference_type', 'order')->first();
        $this->assertSame($order->id, (int) $row->reference_id);
        $this->assertStringContainsString($order->order_number, $row->body);
    }

    public function test_cancelled_order_notifies_customer_vendor_and_assigned_partner(): void
    {
        [$order, $vendorUser] = $this->makeOrder();
        [$partner, $partnerUser] = $this->makePartner();
        $order->update(['status' => 'READY']);
        $order->update(['delivery_partner_id' => $partner->id]);

        $order->update(['status' => 'CANCELLED']);

        $this->assertNotified($order->user_id, 'order.cancelled');
        $this->assertNotified($vendorUser->id, 'vendor.order_cancelled');
        $this->assertNotified($partnerUser->id, 'partner.delivery_cancelled');
    }

    public function test_partner_gets_pickup_reminder_when_assigned_order_becomes_ready(): void
    {
        [$order] = $this->makeOrder();
        [$partner, $partnerUser] = $this->makePartner();
        $order->update(['status' => 'PREPARING', 'delivery_partner_id' => $partner->id]);

        $order->update(['status' => 'READY']);

        $this->assertNotified($partnerUser->id, 'partner.pickup_ready');
    }

    public function test_unpaid_online_order_reaches_vendor_only_after_payment(): void
    {
        [$order, $vendorUser] = $this->makeOrder(['payment_method' => 'online', 'payment_status' => 'pending', 'status' => 'PENDING']);

        $this->assertNotNotified($order->user_id, 'order.placed');
        $this->assertNotNotified($vendorUser->id, 'vendor.order_new');

        $order->update(['payment_status' => 'paid']);

        $this->assertNotified($order->user_id, 'order.placed');
        $this->assertNotified($vendorUser->id, 'vendor.order_new');
        $this->assertSame(1, $this->eventCount($vendorUser->id, 'vendor.order_new'));
        $this->assertSame(1, $this->eventCount($order->user_id, 'order.placed'));
    }

    public function test_cancelling_an_unpaid_prepaid_order_never_alerts_the_vendor(): void
    {
        [$order, $vendorUser] = $this->makeOrder(['payment_method' => 'online', 'payment_status' => 'pending', 'status' => 'PENDING']);

        $order->update(['status' => 'CANCELLED']);

        $this->assertNotified($order->user_id, 'order.cancelled');
        $this->assertNotNotified($vendorUser->id, 'vendor.order_cancelled');
        $this->assertFalse(collect($this->push->sent)->contains(fn ($s) => $s['user_id'] === $vendorUser->id));
    }

    public function test_admin_unassign_tells_the_removed_partner_and_does_not_repeat_customer_updates(): void
    {
        [$order] = $this->makeOrder();
        $customerId = $order->user_id;
        $order->update(['status' => 'READY', 'ready_at' => now()]);
        [$first, $firstUser] = $this->makePartner();
        $order->update(['status' => 'PARTNER_ASSIGNED', 'delivery_partner_id' => $first->id]);
        $this->assertSame(1, $this->eventCount($customerId, 'order.ready'));

        // DeliveryService::unassignPartner: status rolls back with the partner cleared.
        $order->update(['status' => 'READY', 'delivery_partner_id' => null]);

        $this->assertNotified($firstUser->id, 'partner.delivery_unassigned');
        $this->assertSame(1, $this->eventCount($customerId, 'order.ready'));

        [$second, $secondUser] = $this->makePartner();
        $order->update(['status' => 'PARTNER_ASSIGNED', 'delivery_partner_id' => $second->id]);

        $this->assertNotified($secondUser->id, 'partner.delivery_assigned');
        $this->assertNotNotified($secondUser->id, 'partner.delivery_unassigned');
        $this->assertSame(1, $this->eventCount($firstUser->id, 'partner.delivery_unassigned'));
    }

    public function test_ride_lifecycle_notifies_customer_and_driver(): void
    {
        $ride = $this->makeRide();
        $driver = Driver::factory()->create();
        $customerId = $ride->user_id;

        $ride->update(['status' => Ride::STATUS_DRIVER_ASSIGNED, 'driver_id' => $driver->id]);
        $this->assertNotified($customerId, 'ride.accepted');
        $this->assertNotified($driver->user_id, 'driver.customer_pickup');

        $ride->update(['status' => Ride::STATUS_DRIVER_ARRIVING]);
        $this->assertNotified($customerId, 'ride.driver_arriving');

        $ride->update(['status' => Ride::STATUS_DRIVER_ARRIVED]);
        $this->assertNotified($customerId, 'ride.driver_arrived');

        $ride->update(['status' => Ride::STATUS_IN_PROGRESS]);
        $this->assertNotified($customerId, 'ride.started');
        $this->assertNotified($driver->user_id, 'driver.trip_started');

        $ride->update(['status' => Ride::STATUS_COMPLETED, 'final_fare' => 310]);
        $this->assertNotified($customerId, 'ride.completed');
        $this->assertNotified($driver->user_id, 'driver.trip_completed');
    }

    public function test_cancelled_ride_notifies_customer_and_driver(): void
    {
        $ride = $this->makeRide();
        $driver = Driver::factory()->create();
        $ride->update(['status' => Ride::STATUS_DRIVER_ASSIGNED, 'driver_id' => $driver->id]);

        $ride->update(['status' => Ride::STATUS_CANCELLED]);

        $this->assertNotified($ride->user_id, 'ride.cancelled');
        $this->assertNotified($driver->user_id, 'driver.trip_cancelled');
    }

    public function test_active_delivery_offer_notifies_partner_but_queued_offer_waits(): void
    {
        [$order] = $this->makeOrder(['status' => 'READY']);
        [$first, $firstUser] = $this->makePartner();
        [$second, $secondUser] = $this->makePartner();

        DispatchLog::create([
            'dispatch_type' => 'delivery', 'order_id' => $order->id, 'candidate_id' => $first->id,
            'candidate_type' => DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER, 'distance_km' => 1.2,
            'status' => DispatchLog::STATUS_PENDING, 'expires_at' => now()->addMinute(),
        ]);
        $queued = DispatchLog::create([
            'dispatch_type' => 'delivery', 'order_id' => $order->id, 'candidate_id' => $second->id,
            'candidate_type' => DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER, 'distance_km' => 2.5,
            'status' => DispatchLog::STATUS_SENT,
        ]);

        $this->assertNotified($firstUser->id, 'partner.offer_new');
        $this->assertNotNotified($secondUser->id, 'partner.offer_new');

        $queued->update(['status' => DispatchLog::STATUS_PENDING, 'expires_at' => now()->addMinute()]);
        $this->assertNotified($secondUser->id, 'partner.offer_new');
    }

    public function test_ride_request_offer_notifies_driver(): void
    {
        $ride = $this->makeRide();
        $driver = Driver::factory()->create();

        RideRequest::create([
            'ride_id' => $ride->id, 'driver_id' => $driver->id, 'distance_km' => 0.8,
            'status' => RideRequest::STATUS_PENDING, 'sent_at' => now(), 'expires_at' => now()->addSeconds(30), 'attempt' => 1,
        ]);

        $this->assertNotified($driver->user_id, 'driver.ride_request');
    }

    public function test_sos_notifies_every_admin_and_not_customers(): void
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'super_admin']);
        $admin->roles()->sync([$role->id]);
        $bystander = User::factory()->create(['user_type' => 'customer']);

        SosIncident::factory()->create();

        $pushedTo = collect($this->push->sent)->filter(fn ($s) => ($s['data']['event'] ?? null) === 'admin.sos')->pluck('user_id')->all();
        $this->assertSame([$admin->id], $pushedTo);
        $this->assertNotContains($bystander->id, $pushedTo);
    }

    public function test_sos_push_skips_deactivated_banned_and_role_less_admins(): void
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $active = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $deactivated = User::factory()->create(['user_type' => 'super_admin', 'is_active' => false]);
        $banned = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true, 'banned_at' => now()]);
        foreach ([$active, $deactivated, $banned] as $admin) {
            $admin->roles()->sync([$role->id]);
        }
        $roleLess = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);

        SosIncident::factory()->create();

        $pushedTo = collect($this->push->sent)->filter(fn ($s) => ($s['data']['event'] ?? null) === 'admin.sos')->pluck('user_id')->all();
        $this->assertSame([$active->id], $pushedTo);
        $this->assertNotContains($roleLess->id, $pushedTo);
    }

    public function test_banning_a_user_disables_their_push_tokens_and_stops_pushes(): void
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        PushToken::create(['user_id' => $customer->id, 'token' => 'ExponentPushToken[banned]', 'platform' => 'android', 'provider' => 'expo', 'app_id' => 'customer_app']);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/users/{$customer->id}/status", ['action' => 'ban'])
            ->assertOk();

        $this->assertNotNull(PushToken::where('token', 'ExponentPushToken[banned]')->first()->disabled_at);

        app(NotificationDispatcher::class)->deliver($customer->id, 'order.delivered', ['order_number' => 'ORD_1']);
        $this->assertFalse(collect($this->push->sent)->contains(fn ($s) => $s['user_id'] === $customer->id));
    }

    public function test_inbox_api_returns_lifecycle_notifications_only_to_owner(): void
    {
        [$order] = $this->makeOrder();
        $order->update(['status' => 'ACCEPTED']);
        $customer = User::find($order->user_id);
        $other = User::factory()->create(['user_type' => 'customer']);

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.data.event', 'order.accepted');

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.total', 0);
    }

    public function test_admin_can_override_or_disable_a_template(): void
    {
        NotificationTemplate::create([
            'key' => 'order.placed', 'name' => 'Placed', 'title_template' => 'Yay {{order_number}}',
            'body_template' => 'Custom body', 'is_active' => true,
        ]);
        NotificationTemplate::create([
            'key' => 'vendor.order_new', 'name' => 'New order', 'is_active' => false,
        ]);

        [$order, $vendorUser] = $this->makeOrder();

        $row = Notification::where('user_id', $order->user_id)->first();
        $this->assertSame('Yay '.$order->order_number, $row->title);
        $this->assertSame('Custom body', $row->body);
        $this->assertNotNotified($vendorUser->id, 'vendor.order_new');
    }

    public function test_notifications_can_be_switched_off_globally(): void
    {
        config(['notifications.enabled' => false]);

        [$order] = $this->makeOrder();

        $this->assertSame(0, Notification::count());
        $this->assertSame([], $this->push->sent);
    }

    public function test_delivery_otp_is_texted_only_when_enabled(): void
    {
        $sms = new class implements SmsProviderInterface
        {
            public array $sent = [];

            public function send(string $phoneNumber, string $message, array $options = []): bool
            {
                $this->sent[] = [$phoneNumber, $message, $options];

                return true;
            }

            public function sendOtp(string $phoneNumber, string $otp): bool
            {
                return true;
            }
        };
        $this->partialMock(IntegrationManager::class, fn ($m) => $m->shouldReceive('otp')->andReturn($sms));

        [$order] = $this->makeOrder();
        $customer = User::find($order->user_id);
        $customer->forceFill(['phone' => '9876543210'])->save();
        $issue = fn (string $otp) => OtpCode::create([
            'order_id' => $order->id, 'phone' => $customer->phone, 'otp' => $otp,
            'purpose' => DeliveryOtpService::PURPOSE_DELIVERY,
            'token' => Str::random(64), 'expires_at' => now()->addMinutes(10),
        ]);

        $issue('111111');
        $this->assertSame([], $sms->sent);

        config(['notifications.sms.delivery_otp' => true]);
        $issue('482913');

        $this->assertCount(1, $sms->sent);
        $this->assertSame((string) $customer->phone, $sms->sent[0][0]);
        $this->assertStringContainsString('482913', $sms->sent[0][1]);
        $this->assertSame('delivery_otp_flow_id', $sms->sent[0][2]['flow']);
        $this->assertSame('482913', $sms->sent[0][2]['variables']['otp']);
        $this->assertNotNotified($customer->id, 'order.delivery_otp');
    }

    // ---------------------------------------------------------------------

    private function assertNotified(int $userId, string $event): void
    {
        $this->assertGreaterThan(0, $this->eventCount($userId, $event), "No inbox row for {$event} (user {$userId})");
        $this->assertTrue(
            collect($this->push->sent)->contains(fn ($s) => $s['user_id'] === $userId && ($s['data']['event'] ?? null) === $event),
            "No push for {$event} (user {$userId})"
        );
    }

    private function assertNotNotified(int $userId, string $event): void
    {
        $this->assertSame(0, $this->eventCount($userId, $event), "Unexpected {$event} for user {$userId}");
    }

    private function eventCount(int $userId, string $event): int
    {
        return Notification::where('user_id', $userId)->get()
            ->filter(fn ($n) => ($n->data['event'] ?? null) === $event)
            ->count();
    }

    private function makeOrder(array $overrides = []): array
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor']);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Spice Villa',
            'owner_name' => 'Rahul Sharma',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Spice Villa',
            'slug' => 'spice-villa-'.Str::lower(Str::random(6)),
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
        $customer = User::factory()->create(['user_type' => 'customer']);

        $order = Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'order_type' => 'food',
            'status' => 'PLACED',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ], $overrides));

        return [$order, $vendorUser];
    }

    private function makePartner(): array
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner']);
        $partner = DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => 12.9717,
            'longitude' => 77.5947,
            'last_location_at' => now(),
        ]);

        return [$partner, $user];
    }

    private function makeRide(): Ride
    {
        $customer = User::factory()->create(['user_type' => 'customer']);

        return Ride::create([
            'ride_number' => 'RD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'status' => Ride::STATUS_REQUESTING,
            'pickup_address' => '12 MG Road',
            'pickup_latitude' => 26.9124,
            'pickup_longitude' => 75.7873,
            'destination_address' => 'Airport Road',
            'destination_latitude' => 26.9490,
            'destination_longitude' => 75.8017,
            'estimated_fare' => 275,
        ]);
    }
}

class FakePushNotificationService extends PushNotificationService
{
    /** @var array<int,array{user_id:int,title:string,body:string,data:array}> */
    public array $sent = [];

    public function __construct() {}

    public function sendToUser(int $userId, string $title, string $body, array $data = [], ?array $appIds = null): int
    {
        $this->sent[] = ['user_id' => $userId, 'title' => $title, 'body' => $body, 'data' => $data];

        return 1;
    }
}
