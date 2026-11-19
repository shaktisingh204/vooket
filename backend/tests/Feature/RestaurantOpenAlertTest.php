<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Restaurant;
use App\Models\RestaurantOpenSubscription;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Notifications\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class RestaurantOpenAlertTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kolkata';

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['delivery_slots.timezone' => self::TZ]);

        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => 'Basanti',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        $this->restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Basanti Fast Food',
            'slug' => 'basanti-'.Str::random(6),
            'is_open' => true,
            'opening_hours' => array_map(fn (int $day) => ['day' => $day, 'open' => '16:30', 'close' => '23:00', 'closed' => false], range(0, 6)),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function at(string $localDateTime): void
    {
        $this->travelTo(Carbon::parse($localDateTime, self::TZ));
    }

    private function customer(): User
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($customer, ['*']);

        return $customer;
    }

    private function alertsFor(User $user): int
    {
        return Notification::where('user_id', $user->id)->get()
            ->filter(fn (Notification $n) => ($n->data['event'] ?? null) === 'restaurant.opened')
            ->count();
    }

    public function test_customer_subscribes_to_a_closed_restaurant_once(): void
    {
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();

        $this->postJson("/api/v1/food/restaurants/{$this->restaurant->id}/notify-when-open")
            ->assertOk()
            ->assertJsonPath('data.notify_subscribed', true)
            ->assertJsonPath('data.opens_at_label', 'Opens at 4:30 PM');
        $this->postJson("/api/v1/food/restaurants/{$this->restaurant->id}/notify-when-open")->assertOk();

        $this->assertSame(1, RestaurantOpenSubscription::where('user_id', $customer->id)->count());
        $this->getJson("/api/v1/food/restaurants/{$this->restaurant->id}")
            ->assertJsonPath('data.notify_subscribed', true);
    }

    public function test_subscribing_is_refused_when_open_unknown_or_unauthenticated(): void
    {
        $this->at('2026-11-19 10:00');
        $this->postJson("/api/v1/food/restaurants/{$this->restaurant->id}/notify-when-open")->assertUnauthorized();

        $this->customer();
        $this->postJson('/api/v1/food/restaurants/999999/notify-when-open')->assertNotFound();

        $this->at('2026-11-19 18:00');
        $this->postJson("/api/v1/food/restaurants/{$this->restaurant->id}/notify-when-open")
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'already_open');

        $this->assertSame(0, RestaurantOpenSubscription::count());
    }

    public function test_subscribers_get_one_inbox_and_push_alert_when_the_restaurant_opens(): void
    {
        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('sendToUser')->once()->withArgs(fn ($userId, $title) => $title === 'Basanti Fast Food is open now')->andReturn(1);
        $this->app->instance(PushNotificationService::class, $push);

        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $this->postJson("/api/v1/food/restaurants/{$this->restaurant->id}/notify-when-open")->assertOk();

        // Still closed: nothing is sent and the subscription stays.
        $this->at('2026-11-19 16:29');
        $this->artisan('food:notify-opened-restaurants')->assertSuccessful();
        $this->assertSame(0, $this->alertsFor($customer));
        $this->assertSame(1, RestaurantOpenSubscription::count());

        $this->at('2026-11-19 16:31');
        $this->artisan('food:notify-opened-restaurants')->assertSuccessful();
        $this->artisan('food:notify-opened-restaurants')->assertSuccessful();

        $this->assertSame(1, $this->alertsFor($customer));
        $this->assertSame(0, RestaurantOpenSubscription::count());
        $alert = Notification::where('user_id', $customer->id)->latest('id')->first();
        $this->assertSame('restaurant', $alert->reference_type);
        $this->assertSame($this->restaurant->id, (int) $alert->reference_id);
    }

    public function test_switched_off_restaurant_does_not_alert_until_switched_on(): void
    {
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $this->postJson("/api/v1/food/restaurants/{$this->restaurant->id}/notify-when-open")->assertOk();

        $this->restaurant->update(['is_open' => false]);
        $this->at('2026-11-19 17:00');
        $this->artisan('food:notify-opened-restaurants')->assertSuccessful();
        $this->assertSame(0, $this->alertsFor($customer));

        $this->restaurant->update(['is_open' => true]);
        $this->artisan('food:notify-opened-restaurants')->assertSuccessful();
        $this->assertSame(1, $this->alertsFor($customer));
    }

    public function test_unsubscribed_customer_is_not_alerted(): void
    {
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $this->postJson("/api/v1/food/restaurants/{$this->restaurant->id}/notify-when-open")->assertOk();
        $this->deleteJson("/api/v1/food/restaurants/{$this->restaurant->id}/notify-when-open")
            ->assertOk()
            ->assertJsonPath('data.notify_subscribed', false);

        $this->at('2026-11-19 17:00');
        $this->artisan('food:notify-opened-restaurants')->assertSuccessful();

        $this->assertSame(0, $this->alertsFor($customer));
    }
}
