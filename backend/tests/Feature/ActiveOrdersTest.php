<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The home "track order" card reads the customer's live orders and ride.
 */
class ActiveOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_only_the_customers_live_orders_and_ride(): void
    {
        $customer = $this->customer();
        $restaurant = $this->restaurant('Biryani House');

        $preparing = $this->order($customer, 'PREPARING', ['restaurant_id' => $restaurant->id, 'vendor_id' => $restaurant->vendor_id]);
        $outForDelivery = $this->order($customer, 'OUT_FOR_DELIVERY', ['order_type' => 'grocery']);
        $this->order($customer, 'DELIVERED');
        $this->order($customer, 'CANCELLED');
        // An online order still waiting for payment is not live yet.
        $this->order($customer, 'PENDING', ['payment_method' => 'online', 'payment_status' => 'pending']);
        // Another customer's order never leaks.
        $this->order($this->customer(), 'PREPARING');

        $this->ride($customer, Ride::STATUS_COMPLETED);
        $ride = $this->ride($customer, Ride::STATUS_DRIVER_ARRIVING);

        Sanctum::actingAs($customer);

        $response = $this->getJson('/api/v1/active-orders')->assertOk();

        $this->assertEqualsCanonicalizing(
            [$preparing->id, $outForDelivery->id],
            collect($response->json('data.orders'))->pluck('id')->all()
        );

        $cards = collect($response->json('data.orders'))->keyBy('id');
        $this->assertSame('Preparing your order', $cards[$preparing->id]['status_text']);
        $this->assertSame('Biryani House', $cards[$preparing->id]['title']);
        $this->assertSame('food', $cards[$preparing->id]['kind']);
        $this->assertSame('Out for delivery', $cards[$outForDelivery->id]['status_text']);

        $response
            ->assertJsonPath('data.ride.id', $ride->id)
            ->assertJsonPath('data.ride.kind', 'ride')
            ->assertJsonPath('data.ride.status_text', 'Driver arriving');
    }

    public function test_nothing_live_returns_empty_state(): void
    {
        $customer = $this->customer();
        $this->order($customer, 'DELIVERED');
        $this->ride($customer, Ride::STATUS_CANCELLED);

        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/active-orders')
            ->assertOk()
            ->assertJsonPath('data.orders', [])
            ->assertJsonPath('data.ride', null);
    }

    public function test_guests_cannot_read_active_orders(): void
    {
        $this->getJson('/api/v1/active-orders')->assertUnauthorized();
    }

    private function customer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function restaurant(string $name): Restaurant
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        return Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'is_open' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(User $user, string $status, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ], $overrides));
    }

    private function ride(User $user, string $status): Ride
    {
        return Ride::create([
            'ride_number' => 'RD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'status' => $status,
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
