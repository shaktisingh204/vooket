<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Infrastructure\Interfaces\AiProviderInterface;
use App\Infrastructure\Providers\Ai\AnthropicAiProvider;
use App\Infrastructure\Providers\Ai\GeminiAiProvider;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\VariationOption;
use App\Models\VariationOptionValue;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\Ai\AiAssistantService;
use App\Services\Ai\SmartSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression tests for the AI / smart-search review findings: abuse bounds on
 * public search and the assistant, provider wiring, and that every AI surface
 * only offers items a customer can actually order.
 */
class AiHardeningTest extends TestCase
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
        $this->store = $this->makeStore('Fresh Mart');
    }

    private function makeVendor(string $type, string $status = 'approved', array $overrides = []): Vendor
    {
        return Vendor::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'business_name' => ucfirst($type).' Co '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => $status,
            'is_active' => true,
        ], $overrides));
    }

    private function makeStore(string $name, array $overrides = []): Store
    {
        return Store::create(array_merge([
            'vendor_id' => $this->groceryVendor->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'is_open' => true,
        ], $overrides));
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

    /** Weekly hours closed every day of the week. */
    private function closedAllWeek(): array
    {
        return collect(range(0, 6))->map(fn ($d) => ['day' => $d, 'open' => '09:00', 'close' => '10:00', 'closed' => true])->all();
    }

    private function fakeLlm(): AiProviderInterface
    {
        return new class implements AiProviderInterface
        {
            public function generateText(string $prompt, array $options = []): string
            {
                return 'LLM reply';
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
        };
    }

    // --- Public search -----------------------------------------------------

    public function test_public_search_is_rate_limited(): void
    {
        config(['services.search.per_minute' => 3]);
        $this->food('Paneer Tikka');

        foreach (range(1, 3) as $_) {
            $this->getJson('/api/v1/discovery/search?q=paneer')->assertOk();
        }

        $this->getJson('/api/v1/discovery/search?q=paneer')->assertStatus(429);
    }

    public function test_search_hides_inactive_unavailable_unapproved_and_closed_rows(): void
    {
        $location = $this->servedLocation();
        $visible = $this->food('Paneer Tikka');
        $inactive = $this->food('Paneer Draft', ['is_active' => false]);
        $soldOut = $this->food('Paneer Soldout', ['is_available' => false]);

        $closedRestaurant = Restaurant::create(['vendor_id' => $this->foodVendor->id, 'name' => 'Paneer Palace', 'slug' => 'pp-'.Str::random(5), 'is_open' => false]);
        $closedItem = $this->food('Paneer Closed', ['restaurant_id' => $closedRestaurant->id]);

        $rejected = $this->makeVendor('restaurant', 'rejected');
        $rejectedRestaurant = Restaurant::create(['vendor_id' => $rejected->id, 'name' => 'Paneer Rejected', 'slug' => 'pr-'.Str::random(5), 'is_open' => true]);
        $rejectedItem = $this->food('Paneer Rejected Dish', ['vendor_id' => $rejected->id, 'restaurant_id' => $rejectedRestaurant->id]);

        $data = $this->getJson('/api/v1/discovery/search?q=paneer'.$location)->assertOk()->json('data');

        $productIds = collect($data['products'])->pluck('id');
        $this->assertContains($visible->id, $productIds);
        foreach ([$inactive, $soldOut, $closedItem, $rejectedItem] as $hidden) {
            $this->assertNotContains($hidden->id, $productIds, $hidden->name.' should be hidden');
        }

        // Variation options are hydrated on the final page of products.
        $this->assertArrayHasKey('variation_options', $data['products'][0]);
    }

    public function test_search_bounds_query_tokens_and_skips_fuzzy_pass_for_long_queries(): void
    {
        $long = implode(' ', array_map(fn ($i) => 'word'.$i, range(1, 40)));

        $this->assertCount(SmartSearch::MAX_QUERY_TOKENS, SmartSearch::queryTokens($long));
        $this->assertLessThanOrEqual(SmartSearch::MAX_LIKE_TERMS, count(SmartSearch::likeTerms($long)));

        $this->food('Paneer Tikka');
        \DB::enableQueryLog();
        $this->getJson('/api/v1/discovery/search?q='.urlencode(mb_substr($long, 0, 100)))->assertOk();
        $fuzzy = collect(\DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'order by') && str_contains($q['query'], '"id" desc'));
        \DB::disableQueryLog();

        $this->assertCount(0, $fuzzy, 'long queries must not trigger the fuzzy catalog scan');

        // Scores are unchanged by the prepared fast path.
        $this->assertSame(SmartSearch::score('panner', 'Paneer Tikka'), SmartSearch::scorePrepared(SmartSearch::prepare('panner'), 'Paneer Tikka'));
    }

    // --- Assistant ---------------------------------------------------------

    public function test_comma_separated_grocery_list_routes_to_recipe_matching(): void
    {
        $milk = $this->grocery('Amul Taaza Milk');
        $bread = $this->grocery('Brown Bread');
        $eggs = $this->grocery('Farm Eggs 6pc');

        $this->assertSame('recipe', app(AiAssistantService::class)->detectIntent('milk, bread, eggs', 'grocery'));

        $res = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'milk, bread, eggs', 'context' => 'grocery'])
            ->assertOk()
            ->assertJsonPath('data.intent', 'recipe');

        $this->assertEqualsCanonicalizing([$milk->id, $bread->id, $eggs->id], collect($res->json('data.items'))->pluck('id')->all());
    }

    public function test_assistant_llm_calls_are_capped_per_user_per_day(): void
    {
        config(['services.ai.assistant_daily_user_limit' => 1]);
        $this->food('Chicken Biryani');
        $this->app->instance(AiProviderInterface::class, $this->fakeLlm());

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'biryani', 'context' => 'food'])
            ->assertOk()
            ->assertJsonPath('data.source', 'llm');

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'biryani', 'context' => 'food'])
            ->assertOk()
            ->assertJsonPath('data.source', 'heuristic')
            ->assertJsonPath('data.items.0.name', 'Chicken Biryani');
    }

    public function test_assistant_llm_calls_are_capped_globally_per_day(): void
    {
        config(['services.ai.assistant_daily_global_limit' => 1]);
        $this->food('Chicken Biryani');
        $this->app->instance(AiProviderInterface::class, $this->fakeLlm());

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'biryani', 'context' => 'food'])
            ->assertJsonPath('data.source', 'llm');

        $other = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $this->actingAs($other, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'biryani', 'context' => 'food'])
            ->assertJsonPath('data.source', 'heuristic');
    }

    public function test_long_assistant_message_skips_fuzzy_fallback(): void
    {
        $this->food('Chicken Biryani');
        $message = implode(' ', array_map(fn ($i) => 'qwzx'.$i, range(1, 120)));

        \DB::enableQueryLog();
        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => $message])
            ->assertOk()
            ->assertJsonPath('data.intent', 'search');
        $scans = collect(\DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '"id" desc limit'));
        \DB::disableQueryLog();

        $this->assertCount(0, $scans, $scans->pluck('query')->implode(PHP_EOL));
    }

    // --- Orderability of AI picks -----------------------------------------

    public function test_ai_picks_exclude_outlets_outside_operating_hours(): void
    {
        $open = $this->food('Paneer Tikka');
        $lateNight = Restaurant::create([
            'vendor_id' => $this->foodVendor->id,
            'name' => 'Lunch Only',
            'slug' => 'lunch-'.Str::random(5),
            'is_open' => true,
            'opening_hours' => $this->closedAllWeek(),
        ]);
        $closedNow = $this->food('Paneer Butter Masala', ['restaurant_id' => $lateNight->id]);

        $ids = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->json('data.items'))->pluck('id');

        $this->assertContains($open->id, $ids);
        $this->assertNotContains($closedNow->id, $ids);

        $searchIds = collect($this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'paneer', 'context' => 'food'])
            ->assertOk()
            ->json('data.items'))->pluck('id');

        $this->assertContains($open->id, $searchIds);
        $this->assertNotContains($closedNow->id, $searchIds);
    }

    public function test_ai_picks_are_limited_to_the_customers_zone_when_a_location_is_sent(): void
    {
        $zone = Zone::create([
            'name' => 'Central',
            'code' => 'AI-'.Str::upper(Str::random(6)),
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
        $near = $this->food('Masala Dosa');

        $farVendor = $this->makeVendor('restaurant', 'approved', ['zone_id' => $zone->id]);
        $farRestaurant = Restaurant::create(['vendor_id' => $farVendor->id, 'name' => 'Far Away', 'slug' => 'far-'.Str::random(5), 'is_open' => true, 'latitude' => 19.07, 'longitude' => 72.87]);
        $far = $this->food('Masala Dosa Far', ['vendor_id' => $farVendor->id, 'restaurant_id' => $farRestaurant->id]);

        $ids = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food&latitude=12.97&longitude=77.59')
            ->assertOk()
            ->json('data.items'))->pluck('id');

        $this->assertContains($near->id, $ids);
        $this->assertNotContains($far->id, $ids);

        // Without a location the endpoint keeps its previous behaviour.
        $all = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->json('data.items'))->pluck('id');
        $this->assertContains($far->id, $all);
    }

    public function test_grocery_recommendations_are_scoped_to_the_requested_store(): void
    {
        $other = $this->makeStore('Other Dark Store');
        foreach (range(1, 12) as $i) {
            $this->grocery('Other Item '.$i, ['store_id' => $other->id, 'is_featured' => true]);
        }
        $mine = $this->grocery('My Store Milk', ['is_featured' => true]);

        $items = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=grocery&store_id='.$this->store->id)
            ->assertOk()
            ->json('data.items'));

        $this->assertSame([$mine->id], $items->pluck('id')->all());
        $this->assertSame([$this->store->id], $items->pluck('store_id')->unique()->values()->all());

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=grocery&store_id=999999')
            ->assertUnprocessable();
    }

    public function test_ai_items_carry_variation_options_for_the_option_picker(): void
    {
        $dish = $this->food('Paneer Tikka');
        $option = VariationOption::create(['product_id' => $dish->id, 'name' => 'Choose size', 'is_required' => true, 'is_active' => true, 'sort_order' => 0]);
        VariationOptionValue::create(['variation_option_id' => $option->id, 'name' => 'Half', 'price_adjustment' => 0, 'is_available' => true, 'sort_order' => 0]);

        $item = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->json('data.items.0');

        $this->assertSame($dish->id, $item['id']);
        $this->assertSame('Choose size', $item['variation_options'][0]['name']);
        $this->assertSame('Half', $item['variation_options'][0]['values'][0]['name']);

        $assistantItem = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', ['message' => 'paneer', 'context' => 'food'])
            ->json('data.items.0');
        $this->assertSame('Choose size', $assistantItem['variation_options'][0]['name']);
    }

    // --- Providers ---------------------------------------------------------

    public function test_gemini_sends_api_key_header_and_system_instruction(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Hello there']]]]],
        ])]);

        $provider = new GeminiAiProvider(['credentials' => ['api_key' => 'gem-secret']]);
        $this->assertSame('Hello there', $provider->generateText('hi', ['system' => 'Ground rules', 'max_tokens' => 50]));

        Http::assertSent(function (HttpRequest $request) {
            return $request->hasHeader('x-goog-api-key', 'gem-secret')
                && str_contains($request->url(), 'gemini-2.5-flash:generateContent')
                && ! str_contains($request->url(), 'key=')
                && $request['systemInstruction']['parts'][0]['text'] === 'Ground rules'
                && $request['generationConfig']['maxOutputTokens'] === 50;
        });
    }

    public function test_anthropic_client_has_a_bounded_transport_timeout(): void
    {
        $provider = new AnthropicAiProvider(['credentials' => ['api_key' => 'test-key']]);
        $method = new \ReflectionMethod($provider, 'client');
        /** @var Client $client */
        $client = $method->invoke($provider);

        $options = $client->mergedOptions(null);
        $this->assertInstanceOf(\GuzzleHttp\Client::class, $options->transporter);
        $this->assertEquals(30, $options->transporter->getConfig('timeout'));
        $this->assertEquals(5, $options->transporter->getConfig('connect_timeout'));
        $this->assertSame(1, $options->maxRetries);
    }
}
