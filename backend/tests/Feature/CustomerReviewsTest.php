<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Review;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerReviewsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $type, string $name = 'Priya Sharma'): User
    {
        return User::create([
            'name' => $name,
            'email' => Str::random(8).'@example.com',
            'phone' => '9'.random_int(100000000, 999999999),
            'password' => Hash::make('secret'),
            'user_type' => $type,
            'is_active' => true,
        ]);
    }

    private function makeRestaurant(): Restaurant
    {
        $vendor = Vendor::create([
            'user_id' => $this->makeUser('vendor', 'Vendor Owner')->id,
            'business_name' => 'Review Kitchen',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.97,
            'longitude' => 77.59,
        ]);

        return Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Review Kitchen',
            'slug' => 'review-kitchen-'.uniqid(),
            'latitude' => 12.97,
            'longitude' => 77.59,
            'is_open' => true,
        ]);
    }

    private function makePartner(): DeliveryPartner
    {
        return DeliveryPartner::create([
            'user_id' => $this->makeUser('delivery_partner', 'Ravi Rider')->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
        ]);
    }

    private function makeOrder(User $user, Restaurant $restaurant, ?DeliveryPartner $partner, string $status = 'DELIVERED'): Order
    {
        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'order_type' => 'food',
            'restaurant_id' => $restaurant->id,
            'delivery_partner_id' => $partner?->id,
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    public function test_restaurant_reviews_list_only_visible_reviews_with_masked_names_and_summary(): void
    {
        $restaurant = $this->makeRestaurant();
        $customer = $this->makeUser('customer');
        Review::create(['user_id' => $customer->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 1, 'rating' => 5, 'comment' => 'Great', 'status' => 'approved']);
        Review::create(['user_id' => $customer->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 2, 'rating' => 3, 'comment' => 'Ok', 'status' => 'approved']);
        Review::create(['user_id' => $customer->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 3, 'rating' => 1, 'comment' => 'Hidden', 'status' => 'hidden']);

        $response = $this->getJson("/api/v1/food/restaurants/{$restaurant->id}/reviews");

        $response->assertOk()
            ->assertJsonCount(2, 'data.data')
            ->assertJsonPath('data.data.0.reviewer_name', 'Priya S.')
            ->assertJsonPath('meta.summary.count', 2)
            ->assertJsonPath('meta.summary.average', 4)
            ->assertJsonMissingPath('data.data.0.user_id');
        $this->assertStringNotContainsString($customer->email, $response->getContent());

        $this->getJson("/api/v1/vendors/{$restaurant->vendor_id}/reviews")
            ->assertOk()
            ->assertJsonPath('meta.summary.count', 2);
    }

    public function test_restaurant_reviews_carry_initials_photos_and_rating_breakdown(): void
    {
        $restaurant = $this->makeRestaurant();
        $priya = $this->makeUser('customer', 'Priya Sharma');
        $ravi = $this->makeUser('customer', 'Ravi');
        Review::create(['user_id' => $priya->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 1, 'rating' => 5, 'comment' => 'Fresh rasagola', 'images' => ['https://cdn.example.com/r1.jpg', ''], 'status' => 'published']);
        Review::create(['user_id' => $ravi->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 2, 'rating' => 1, 'comment' => 'Arrived cold', 'status' => 'approved']);

        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}/reviews?per_page=1")
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.last_page', 2)
            ->assertJsonPath('data.data.0.reviewer_name', 'Ravi')
            ->assertJsonPath('data.data.0.reviewer_initials', 'R')
            ->assertJsonPath('data.data.0.comment', 'Arrived cold')
            ->assertJsonPath('meta.summary.count', 2)
            ->assertJsonPath('meta.summary.distribution', ['5' => 1, '4' => 0, '3' => 0, '2' => 0, '1' => 1]);

        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}/reviews?per_page=1&page=2")
            ->assertOk()
            ->assertJsonPath('data.data.0.reviewer_initials', 'PS')
            ->assertJsonPath('data.data.0.images', ['https://cdn.example.com/r1.jpg']);
    }

    public function test_restaurant_rating_is_computed_from_visible_customer_reviews_only(): void
    {
        $restaurant = $this->makeRestaurant();
        $customer = $this->makeUser('customer');
        Review::create(['user_id' => $customer->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 1, 'rating' => 4, 'status' => 'approved']);
        Review::create(['user_id' => $customer->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 2, 'rating' => 2, 'status' => 'published']);
        Review::create(['user_id' => $customer->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 3, 'rating' => 5, 'status' => 'hidden']);

        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}")
            ->assertOk()
            ->assertJsonPath('data.rating_count', 2)
            ->assertJsonPath('data.rating', 3);
    }

    public function test_restaurant_owner_cannot_hide_or_delete_customer_reviews(): void
    {
        $restaurant = $this->makeRestaurant();
        $owner = $restaurant->vendor->user;
        $customer = $this->makeUser('customer');
        $review = Review::create(['user_id' => $customer->id, 'reviewable_type' => Restaurant::class, 'reviewable_id' => $restaurant->id, 'order_id' => 1, 'rating' => 1, 'comment' => 'Too sweet', 'status' => 'published']);
        $headers = $this->auth($owner);

        $attempts = [
            ['DELETE', "/api/v1/food/restaurants/{$restaurant->id}/reviews/{$review->id}"],
            ['PUT', "/api/v1/food/restaurants/{$restaurant->id}/reviews/{$review->id}"],
            ['DELETE', "/api/v1/vendor/reviews/{$review->id}"],
            ['PUT', "/api/v1/vendor/reviews/{$review->id}"],
            ['POST', "/api/v1/vendor/reviews/{$review->id}/hide"],
        ];

        foreach ($attempts as [$method, $uri]) {
            $status = $this->json($method, $uri, ['status' => 'hidden'], $headers)->status();
            $this->assertContains($status, [403, 404, 405], "{$method} {$uri} must not be allowed");
        }

        $this->assertDatabaseHas('reviews', ['id' => $review->id, 'status' => 'published']);
        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}/reviews")
            ->assertOk()
            ->assertJsonPath('data.data.0.comment', 'Too sweet');
    }

    public function test_reviews_for_unknown_outlet_return_404(): void
    {
        $this->getJson('/api/v1/food/restaurants/999999/reviews')->assertNotFound();
        $this->getJson('/api/v1/grocery/stores/999999/reviews')->assertNotFound();
        $this->getJson('/api/v1/vendors/999999/reviews')->assertNotFound();
    }

    public function test_customer_can_rate_restaurant_and_delivery_partner_together(): void
    {
        $restaurant = $this->makeRestaurant();
        $partner = $this->makePartner();
        $customer = $this->makeUser('customer');
        $order = $this->makeOrder($customer, $restaurant, $partner);

        $this->postJson("/api/v1/orders/{$order->id}/rate", [
            'rating' => 4,
            'comment' => 'Tasty',
            'partner_rating' => 5,
            'partner_comment' => 'Quick delivery',
        ], $this->auth($customer))->assertCreated();

        $this->assertDatabaseHas('reviews', ['order_id' => $order->id, 'reviewable_type' => Restaurant::class]);
        $this->assertDatabaseHas('reviews', ['order_id' => $order->id, 'reviewable_type' => DeliveryPartner::class, 'reviewable_id' => $partner->id]);
        $partner->refresh();
        $this->assertSame(1, (int) $partner->rating_count);
        $this->assertEquals(5.0, (float) $partner->rating);
    }

    public function test_partner_can_be_rated_after_outlet_but_not_twice(): void
    {
        $restaurant = $this->makeRestaurant();
        $partner = $this->makePartner();
        $customer = $this->makeUser('customer');
        $order = $this->makeOrder($customer, $restaurant, $partner);

        $this->postJson("/api/v1/orders/{$order->id}/rate", ['rating' => 4], $this->auth($customer))->assertCreated();
        $this->postJson("/api/v1/orders/{$order->id}/rate", ['partner_rating' => 3], $this->auth($customer))->assertCreated();
        $this->postJson("/api/v1/orders/{$order->id}/rate", ['partner_rating' => 1], $this->auth($customer))->assertStatus(400);

        $this->assertSame(1, Review::where('reviewable_type', DeliveryPartner::class)->count());
    }

    public function test_partner_rating_rejected_without_partner_or_for_other_users_order(): void
    {
        $restaurant = $this->makeRestaurant();
        $customer = $this->makeUser('customer');
        $order = $this->makeOrder($customer, $restaurant, null);

        $this->postJson("/api/v1/orders/{$order->id}/rate", ['partner_rating' => 5], $this->auth($customer))
            ->assertStatus(422);

        $partnerOrder = $this->makeOrder($customer, $restaurant, $this->makePartner());
        $intruder = $this->makeUser('customer', 'Other Person');
        $this->postJson("/api/v1/orders/{$partnerOrder->id}/rate", ['partner_rating' => 1], $this->auth($intruder))
            ->assertNotFound();

        $this->postJson("/api/v1/orders/{$partnerOrder->id}/rate", ['partner_rating' => 9], $this->auth($customer))
            ->assertStatus(422);

        $this->assertSame(0, Review::count());
    }
}
