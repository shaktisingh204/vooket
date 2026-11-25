<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\AiProviderInterface;
use App\Infrastructure\Providers\Ai\AnthropicAiProvider;
use App\Models\FeatureFlag;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\UserActivityEvent;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\Ai\ActivityTracker;
use App\Services\Integration\IntegrationManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AiEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Vendor $foodVendor;

    private Restaurant $restaurant;

    private Vendor $groceryVendor;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $this->foodVendor = $this->makeVendor('restaurant');
        $this->restaurant = Restaurant::create([
            'vendor_id' => $this->foodVendor->id,
            'name' => 'Spice Villa',
            'slug' => 'spice-villa-'.Str::random(5),
            'is_open' => true,
        ]);

        $this->groceryVendor = $this->makeVendor('grocery');
        $this->store = Store::create([
            'vendor_id' => $this->groceryVendor->id,
            'name' => 'Fresh Mart',
            'slug' => 'fresh-mart-'.Str::random(5),
            'is_open' => true,
        ]);
    }

    private function makeVendor(string $type, string $status = 'approved'): Vendor
    {
        return Vendor::create([
            'user_id' => User::factory()->create()->id,
            'business_name' => ucfirst($type).' Co '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => $status,
            'is_active' => true,
        ]);
    }

    /**
     * Put the shared restaurant inside a Food zone and return the matching
     * location query: food search results only include serviceable outlets.
     */
    private function servedLocation(): string
    {
        $zone = Zone::create([
            'name' => 'Search Zone',
            'code' => 'SRCH-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => 12.97,
            'center_longitude' => 77.59,
            'radius_km' => 10,
            'is_active' => true,
        ]);
        $this->foodVendor->update(['zone_id' => $zone->id]);
        $this->restaurant->update(['latitude' => 12.97, 'longitude' => 77.59]);

        return '&latitude=12.97&longitude=77.59';
    }

    private function food(string $name, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $this->foodVendor->id,
            'restaurant_id' => $this->restaurant->id,
            'type' => 'food',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'price' => 150,
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    private function grocery(string $name, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $this->groceryVendor->id,
            'store_id' => $this->store->id,
            'type' => 'grocery',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'price' => 60,
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }

    private function orderOf(User $user, Product $product, int $daysAgo, string $status = 'DELIVERED', int $quantity = 1): Order
    {
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'vendor_id' => $product->vendor_id,
            'restaurant_id' => $product->restaurant_id,
            'store_id' => $product->store_id,
            'order_type' => $product->type,
            'status' => $status,
            'payment_status' => 'PAID',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => $product->price * $quantity,
            'total_amount' => $product->price * $quantity,
        ]);
        $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => $product->price,
            'price_snapshot' => $product->price,
            'quantity' => $quantity,
            'line_total' => $product->price * $quantity,
        ]);

        return $order;
    }

    public function test_food_recommendations_no_longer_500_and_rank_repeat_items_first(): void
    {
        // Biryani is a lunch/dinner dish; outside those windows the meal rail
        // (correctly) swaps it for popular evening/breakfast picks. Pin lunch.
        $this->travelTo(now(config('app.business_timezone', 'Asia/Kolkata'))->setTime(13, 0));

        $biryani = $this->food('Chicken Biryani');
        $this->food('Veg Thali');
        $this->orderOf($this->customer, $biryani, 3);
        $this->orderOf($this->customer, $biryani, 10);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations/food')
            ->assertOk()
            ->assertJsonPath('data.0.id', $biryani->id);

        $res = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk();

        $this->assertSame($biryani->id, $res->json('data.items.0.id'));
        $this->assertStringContainsString('2 times', (string) $res->json('data.items.0.recommendation_reason'));
        $this->assertNotEmpty($res->json('data.reason'));
    }

    public function test_recommendations_exclude_unavailable_items_and_closed_or_unapproved_vendors(): void
    {
        $ok = $this->food('Paneer Tikka');
        $unavailable = $this->food('Sold Out Curry', ['is_available' => false]);

        $closedRestaurant = Restaurant::create(['vendor_id' => $this->foodVendor->id, 'name' => 'Closed', 'slug' => 'closed-'.Str::random(5), 'is_open' => false]);
        $closed = $this->food('Closed Kebab', ['restaurant_id' => $closedRestaurant->id]);

        $pendingVendor = $this->makeVendor('restaurant', 'pending');
        $pending = $this->food('Pending Pizza', ['vendor_id' => $pendingVendor->id, 'restaurant_id' => null]);

        foreach ([$ok, $unavailable, $closed, $pending] as $p) {
            $this->orderOf($this->customer, $p, 2);
        }

        $ids = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->json('data.items'))->pluck('id');

        $this->assertContains($ok->id, $ids);
        $this->assertNotContains($unavailable->id, $ids);
        $this->assertNotContains($closed->id, $ids);
        $this->assertNotContains($pending->id, $ids);
    }

    public function test_cold_start_falls_back_to_popular_items(): void
    {
        $popular = $this->food('Masala Dosa');
        $other = User::factory()->create();
        $this->orderOf($other, $popular, 1);

        $res = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk();

        $this->assertContains($popular->id, collect($res->json('data.items'))->pluck('id'));
    }

    public function test_recommendations_respect_ai_feature_flag(): void
    {
        $this->food('Masala Dosa');
        FeatureFlag::create(['key' => 'ai_recommendations_enabled', 'name' => 'AI', 'enabled' => false]);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    public function test_grocery_repurchase_cycle_predicts_due_items_with_real_dates(): void
    {
        $milk = $this->grocery('Toned Milk 1L');
        $rice = $this->grocery('Basmati Rice 5kg');
        foreach ([40, 30, 20] as $days) {
            $this->orderOf($this->customer, $milk, $days, 'DELIVERED', 2);
        }
        $this->orderOf($this->customer, $rice, 25);

        $data = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/grocery/predictions')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $data);
        $this->assertSame($milk->id, $data[0]['product']['id']);
        $this->assertEquals(10.0, $data[0]['average_interval_days']);
        $this->assertSame(now()->subDays(20)->toDateString(), $data[0]['last_purchased_at']);
        $this->assertSame(now()->subDays(10)->toDateString(), $data[0]['next_due_date']);
        $this->assertSame(2, $data[0]['suggested_quantity']);
        $this->assertTrue($data[0]['is_due']);

        $cards = $this->actingAs($this->customer, 'sanctum')->getJson('/api/v1/ai/suggestions')->assertOk()->json('data');
        $this->assertSame('replenish', $cards[0]['type']);
        $this->assertSame([$milk->id], $cards[0]['action']['product_ids']);
    }

    public function test_cancelled_orders_do_not_count_toward_repurchase_cycles(): void
    {
        $milk = $this->grocery('Toned Milk 1L');
        $this->orderOf($this->customer, $milk, 40, 'CANCELLED');
        $this->orderOf($this->customer, $milk, 20);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/grocery/predictions')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_activity_events_are_recorded_and_feed_recently_viewed(): void
    {
        $tikka = $this->food('Paneer Tikka');

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/events', ['type' => 'view', 'entity_type' => 'product', 'entity_id' => $tikka->id, 'meta' => ['source' => 'home']])
            ->assertCreated();

        $this->assertDatabaseHas('user_activity_events', ['user_id' => $this->customer->id, 'type' => 'view', 'entity_id' => $tikka->id]);

        $viewed = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/discovery/home')
            ->assertOk()
            ->json('data.grocery.recently_viewed');

        $this->assertSame([$tikka->id], collect($viewed)->pluck('id')->all());
    }

    public function test_activity_events_reject_bad_input_and_guests(): void
    {
        $this->postJson('/api/v1/ai/events', ['type' => 'view', 'entity_type' => 'product', 'entity_id' => 1])->assertUnauthorized();

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/events', ['type' => 'purchase', 'entity_type' => 'product', 'entity_id' => 1])
            ->assertUnprocessable();

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/events', ['type' => 'view', 'entity_type' => 'product'])
            ->assertUnprocessable();

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/events', ['type' => 'search', 'entity_type' => 'query', 'meta' => ['q' => str_repeat('x', 3000)]])
            ->assertUnprocessable();

        $this->assertSame(0, UserActivityEvent::count());
    }

    public function test_placed_order_is_recorded_server_side(): void
    {
        $order = $this->orderOf($this->customer, $this->food('Masala Dosa'), 0);

        app(ActivityTracker::class)->recordOrder($order);

        $event = UserActivityEvent::where('type', 'order')->firstOrFail();
        $this->assertSame($order->id, (int) $event->entity_id);
        $this->assertSame('food', $event->vertical);
        $this->assertSame([$order->items->first()->product_id], $event->meta['product_ids']);
    }

    public function test_assistant_maps_recipe_to_available_grocery_products_without_llm(): void
    {
        $paneer = $this->grocery('Fresh Paneer 200g');
        $butter = $this->grocery('Amul Butter 100g');
        $tomato = $this->grocery('Tomato 1kg');
        $this->grocery('Hidden Cream', ['is_available' => false]);

        $res = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'Ingredients for paneer butter masala please'])
            ->assertOk();

        $res->assertJsonPath('data.intent', 'recipe')->assertJsonPath('data.source', 'heuristic');
        $ids = collect($res->json('data.items'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$paneer->id, $butter->id, $tomato->id])->sort()->values()->all(), $ids);
        $this->assertSame('add_to_cart', $res->json('data.actions.0.type'));
        $this->assertNotEmpty($res->json('data.reply'));
    }

    public function test_assistant_uses_llm_provider_for_reply(): void
    {
        $this->food('Chicken Biryani');

        $this->app->instance(AiProviderInterface::class, new FakeAiProvider('Try the Chicken Biryani!'));

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'biriyani', 'context' => 'food'])
            ->assertOk()
            ->assertJsonPath('data.source', 'llm')
            ->assertJsonPath('data.reply', 'Try the Chicken Biryani!')
            ->assertJsonPath('data.items.0.name', 'Chicken Biryani');
    }

    public function test_assistant_falls_back_to_heuristic_reply_when_llm_fails(): void
    {
        $this->food('Chicken Biryani');

        $this->app->instance(AiProviderInterface::class, new FakeAiProvider(null));

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'biriyani', 'context' => 'food'])
            ->assertOk()
            ->assertJsonPath('data.source', 'heuristic')
            ->assertJsonPath('data.items.0.name', 'Chicken Biryani');
    }

    public function test_assistant_validates_input(): void
    {
        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => str_repeat('a', 1001)])
            ->assertUnprocessable();
    }

    public function test_assistant_requires_authentication(): void
    {
        $this->postJson('/api/v1/ai/assistant', ['message' => 'hi'])->assertUnauthorized();
    }

    public function test_smart_search_tolerates_typos_and_synonyms(): void
    {
        $location = $this->servedLocation();
        $this->food('Paneer Tikka');
        $this->food('Fresh Curd Bowl');
        $this->food('Chocolate Shake');

        $typo = $this->getJson('/api/v1/discovery/search?q=panner'.$location)->assertOk()->json('data.products');
        $this->assertContains('Paneer Tikka', collect($typo)->pluck('name'));

        $synonym = $this->getJson('/api/v1/discovery/search?q=dahi'.$location)->assertOk()->json('data.products');
        $this->assertContains('Fresh Curd Bowl', collect($synonym)->pluck('name'));
        $this->assertNotContains('Chocolate Shake', collect($synonym)->pluck('name'));
    }

    public function test_anthropic_provider_is_selectable_via_config(): void
    {
        config([
            'integrations.mode' => 'live',
            'integrations.provider.ai' => 'anthropic',
            'integrations.credentials.ai.api_key' => 'test-key',
        ]);

        $this->assertInstanceOf(AnthropicAiProvider::class, app(IntegrationManager::class)->ai());
    }
}

class FakeAiProvider implements AiProviderInterface
{
    public function __construct(private ?string $reply) {}

    public function generateText(string $prompt, array $options = []): string
    {
        if ($this->reply === null) {
            throw new \RuntimeException('provider down');
        }

        return $this->reply;
    }

    public function generateRecommendations(array $context): array
    {
        return [];
    }

    public function generateEmbeddings(string $text): array
    {
        return [];
    }

    public function analyzeIntent(string $userMessage): array
    {
        return [];
    }
}
