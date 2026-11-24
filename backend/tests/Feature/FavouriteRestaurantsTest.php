<?php

namespace Tests\Feature;

use App\Models\FavouriteRestaurant;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FavouriteRestaurantsTest extends TestCase
{
    use RefreshDatabase;

    private function makeRestaurant(string $name = 'Madhura Mishtanna Ghara', string $vendorStatus = 'approved'): Restaurant
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => $vendorStatus,
            'is_active' => true,
            'latitude' => 21.49,
            'longitude' => 86.93,
        ]);

        return Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'latitude' => 21.49,
            'longitude' => 86.93,
            'is_open' => true,
            'is_veg' => true,
        ]);
    }

    private function customer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    public function test_customer_saves_lists_and_removes_a_restaurant(): void
    {
        $first = $this->makeRestaurant('Madhura Mishtanna Ghara');
        $second = $this->makeRestaurant('Dalma Ghara');
        $customer = $this->customer();
        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/food/restaurants/{$first->id}/favourite")
            ->assertCreated()
            ->assertJsonPath('data.is_favourite', true);
        $this->travel(1)->minutes();
        $this->postJson("/api/v1/food/restaurants/{$second->id}/favourite")->assertCreated();
        // Saving twice is harmless.
        $this->postJson("/api/v1/food/restaurants/{$second->id}/favourite")->assertCreated();

        $this->assertSame(2, FavouriteRestaurant::where('user_id', $customer->id)->count());

        $this->getJson('/api/v1/food/favourites')
            ->assertOk()
            ->assertJsonCount(2, 'data.data')
            ->assertJsonPath('data.data.0.name', 'Dalma Ghara')
            ->assertJsonPath('data.data.0.is_favourite', true)
            ->assertJsonPath('data.data.1.name', 'Madhura Mishtanna Ghara');

        $this->getJson('/api/v1/food/favourites/ids')
            ->assertOk()
            ->assertJsonPath('data.restaurant_ids', [$second->id, $first->id]);

        $this->deleteJson("/api/v1/food/restaurants/{$first->id}/favourite")
            ->assertOk()
            ->assertJsonPath('data.is_favourite', false);

        $this->getJson('/api/v1/food/favourites')->assertOk()->assertJsonCount(1, 'data.data');
    }

    public function test_restaurant_detail_and_listing_flag_the_customers_saved_restaurants(): void
    {
        $saved = $this->makeRestaurant('Saved Kitchen');
        $other = $this->makeRestaurant('Other Kitchen');
        $customer = $this->customer();
        FavouriteRestaurant::create(['user_id' => $customer->id, 'restaurant_id' => $saved->id]);

        // A guest has no saved list, so the flag is unknown (null), not false.
        $guest = $this->getJson("/api/v1/food/restaurants/{$saved->id}")->assertOk()->json('data');
        $this->assertArrayHasKey('is_favourite', $guest);
        $this->assertNull($guest['is_favourite']);

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/food/restaurants/{$saved->id}")->assertOk()->assertJsonPath('data.is_favourite', true);
        $this->getJson("/api/v1/food/restaurants/{$other->id}")->assertOk()->assertJsonPath('data.is_favourite', false);

    }

    public function test_favourites_are_private_to_each_customer_and_need_login(): void
    {
        $restaurant = $this->makeRestaurant();
        $owner = $this->customer();
        FavouriteRestaurant::create(['user_id' => $owner->id, 'restaurant_id' => $restaurant->id]);

        $this->getJson('/api/v1/food/favourites')->assertUnauthorized();
        $this->postJson("/api/v1/food/restaurants/{$restaurant->id}/favourite")->assertUnauthorized();

        Sanctum::actingAs($this->customer());
        $this->getJson('/api/v1/food/favourites')->assertOk()->assertJsonCount(0, 'data.data');
        $this->deleteJson("/api/v1/food/restaurants/{$restaurant->id}/favourite")->assertOk();

        $this->assertDatabaseHas('favourite_restaurants', ['user_id' => $owner->id, 'restaurant_id' => $restaurant->id]);
    }

    public function test_unknown_or_unapproved_restaurant_cannot_be_saved(): void
    {
        $pending = $this->makeRestaurant('Pending Kitchen', 'pending');
        Sanctum::actingAs($this->customer());

        $this->postJson('/api/v1/food/restaurants/999999/favourite')->assertNotFound();
        $this->postJson("/api/v1/food/restaurants/{$pending->id}/favourite")->assertNotFound();

        $this->assertSame(0, FavouriteRestaurant::count());
    }
}
