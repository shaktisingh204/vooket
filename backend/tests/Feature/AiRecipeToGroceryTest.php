<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Infrastructure\Interfaces\AiProviderInterface;
use App\Infrastructure\Providers\Ai\AnthropicAiProvider;
use App\Infrastructure\Providers\Ai\GeminiAiProvider;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Ai\RecipeCatalog;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * §7.1 recipe-to-grocery for any dish: LLM structured extraction when a
 * provider is configured, otherwise the built-in recipe book (Indian and
 * Odia dishes) and the ingredient phrase parser.
 */
class AiRecipeToGroceryTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Vendor $groceryVendor;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $this->groceryVendor = Vendor::create([
            'user_id' => User::factory()->create()->id,
            'business_name' => 'Grocery Co '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $this->store = Store::create([
            'vendor_id' => $this->groceryVendor->id,
            'name' => 'Fresh Mart',
            'slug' => 'fresh-mart-'.Str::random(5),
            'is_open' => true,
        ]);
    }

    private function grocery(string $name): Product
    {
        return Product::create([
            'vendor_id' => $this->groceryVendor->id,
            'store_id' => $this->store->id,
            'type' => 'grocery',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'price' => 60,
            'is_active' => true,
            'is_available' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ask(string $message, ?string $context = null): array
    {
        return $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/ai/assistant', array_filter(['message' => $message, 'context' => $context]))
            ->assertOk()
            ->assertJsonPath('data.intent', 'recipe')
            ->json('data');
    }

    // --- Recipe book (no LLM) ----------------------------------------------

    public function test_recipe_book_covers_sixty_plus_dishes_including_odia_ones(): void
    {
        $this->assertGreaterThanOrEqual(60, RecipeCatalog::count());

        foreach (['dalma', 'pakhala', 'santula', 'chhena poda', 'machha besara', 'chakuli pitha', 'rasagola'] as $odiaDish) {
            $this->assertNotEmpty(RecipeCatalog::ingredientsFor($odiaDish), $odiaDish);
        }
    }

    public function test_dish_names_match_through_aliases_typos_and_longest_name(): void
    {
        $this->assertSame('chhena poda', RecipeCatalog::match('how do I make chenna poda at home')['dish']);
        $this->assertSame('paneer butter masala', RecipeCatalog::match('recipe for panner butter masala')['dish']);
        $this->assertSame('chicken biryani', RecipeCatalog::match('cook chicken biryani tonight')['dish']);
        $this->assertSame('biryani', RecipeCatalog::match('biriyani ingredients')['dish']);
        $this->assertSame('maggi', RecipeCatalog::match('make maggi noodles')['dish']);
        $this->assertSame('pani puri', RecipeCatalog::match('gupchup recipe')['dish']);
        $this->assertNull(RecipeCatalog::match('how to make thukpa'));
        $this->assertNull(RecipeCatalog::match('ginger garlic paste'), 'short dish names must not fuzzy-match other words');
    }

    public function test_ingredient_parser_strips_quantities_units_and_qualifiers(): void
    {
        $this->assertSame(
            ['basmati rice', 'turmeric powder', 'salt', 'garlic', 'paneer', 'curry leaves'],
            RecipeCatalog::parseIngredients('Shopping list: 2 kg basmati rice, 1 tsp turmeric powder (haldi), salt to taste, 4 cloves garlic and 500g fresh paneer; a few curry leaves'),
        );
        $this->assertSame(['milk', 'bread', 'eggs'], RecipeCatalog::parseIngredients("I need\n- 1L milk\n- bread\n- 6 eggs"));
        $this->assertSame(['cloves'], RecipeCatalog::parseIngredients('cloves'));
    }

    public function test_odia_dish_maps_to_orderable_groceries_without_llm(): void
    {
        $dal = $this->grocery('Tata Sampann Toor Dal 1kg');
        $pumpkin = $this->grocery('Pumpkin (Kakharu) 500g');
        $ghee = $this->grocery('Amul Ghee 500ml');
        $this->grocery('Dettol Handwash');

        $data = $this->ask('What are the ingredients for dalma?');

        $this->assertSame('heuristic', $data['source']);
        $this->assertSame('dalma', $data['recipe']['dish']);
        $this->assertSame('recipe_book', $data['recipe']['ingredients_source']);
        $this->assertContains('raw banana', $data['recipe']['missing']);
        $this->assertEqualsCanonicalizing([$dal->id, $pumpkin->id, $ghee->id], collect($data['items'])->pluck('id')->all());
        $this->assertSame('add_to_cart', $data['actions'][0]['type']);
    }

    public function test_pasted_ingredient_list_is_parsed_into_clean_grocery_matches(): void
    {
        $rice = $this->grocery('India Gate Basmati Rice 5kg');
        $turmeric = $this->grocery('Everest Turmeric Powder 100g');
        $garlic = $this->grocery('Garlic 250g');

        $data = $this->ask('Make this for me: 2 cups basmati rice, 1 tsp turmeric powder, 6 cloves garlic, salt to taste');

        $this->assertSame('parsed', $data['recipe']['ingredients_source']);
        $this->assertSame(['basmati rice', 'turmeric powder', 'garlic', 'salt'], $data['recipe']['ingredients']);
        $this->assertSame(['salt'], $data['recipe']['missing']);
        $this->assertEqualsCanonicalizing([$rice->id, $turmeric->id, $garlic->id], collect($data['items'])->pluck('id')->all());
    }

    public function test_unknown_dish_without_llm_asks_for_the_ingredient_list(): void
    {
        $data = $this->ask('how to make thukpa');

        $this->assertSame([], $data['items']);
        $this->assertStringContainsString("I don't have a recipe for thukpa", $data['reply']);
    }

    // --- LLM structured extraction -----------------------------------------

    public function test_llm_extracts_ingredients_for_any_dish_as_structured_json(): void
    {
        $noodles = $this->grocery('Hakka Noodles 150g');
        $cabbage = $this->grocery('Cabbage 1pc');
        $llm = new RecipeFakeLlm('{"dish": "Thukpa", "ingredients": ["noodles", "2 cups cabbage (shredded)", "spring onion", "noodles"]}');
        $this->app->instance(AiProviderInterface::class, $llm);

        $data = $this->ask('how to make thukpa');

        $this->assertSame('llm', $data['recipe']['ingredients_source']);
        $this->assertSame('thukpa', $data['recipe']['dish']);
        $this->assertSame(['noodles', 'cabbage', 'spring onion'], $data['recipe']['ingredients']);
        $this->assertEqualsCanonicalizing([$noodles->id, $cabbage->id], collect($data['items'])->pluck('id')->all());

        $extraction = $llm->calls[0];
        $this->assertSame(['dish', 'ingredients'], $extraction['options']['json_schema']['required']);
        $this->assertStringContainsString('thukpa', $extraction['prompt']);
    }

    public function test_unusable_llm_output_falls_back_to_the_recipe_book(): void
    {
        $dal = $this->grocery('Toor Dal 1kg');
        $this->app->instance(AiProviderInterface::class, new RecipeFakeLlm('Sorry, here is a story instead.'));

        $data = $this->ask('ingredients for dalma');

        $this->assertSame('recipe_book', $data['recipe']['ingredients_source']);
        $this->assertContains($dal->id, collect($data['items'])->pluck('id')->all());
    }

    public function test_failing_llm_falls_back_to_the_recipe_book(): void
    {
        $this->grocery('Toor Dal 1kg');
        $this->app->instance(AiProviderInterface::class, new RecipeFakeLlm(null));

        $data = $this->ask('ingredients for dalma');

        $this->assertSame('recipe_book', $data['recipe']['ingredients_source']);
        $this->assertSame('heuristic', $data['source']);
    }

    // --- Providers ---------------------------------------------------------

    public function test_anthropic_provider_requests_structured_output_for_a_json_schema(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => '{"dish":"thukpa","ingredients":["noodles"]}']],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
        ]))]));
        $stack->push(Middleware::history($history));

        $provider = new AnthropicAiProvider(['credentials' => ['api_key' => 'test-key']]);
        $client = new Client(apiKey: 'test-key', requestOptions: ['transporter' => new \GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]);
        (new \ReflectionProperty($provider, 'client'))->setValue($provider, $client);

        $schema = ['type' => 'object', 'properties' => ['dish' => ['type' => 'string']], 'required' => ['dish'], 'additionalProperties' => false];
        $this->assertSame('{"dish":"thukpa","ingredients":["noodles"]}', $provider->generateText('thukpa', ['json_schema' => $schema]));

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertSame($schema, $body['output_config']['format']['schema']);
    }

    public function test_gemini_provider_requests_json_output_for_a_json_schema(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '{"dish":"thukpa","ingredients":[]}']]]]],
        ])]);

        $schema = ['type' => 'object', 'properties' => ['dish' => ['type' => 'string']]];
        (new GeminiAiProvider(['credentials' => ['api_key' => 'gem-secret']]))->generateText('thukpa', ['json_schema' => $schema]);

        Http::assertSent(fn (HttpRequest $request) => $request['generationConfig']['responseMimeType'] === 'application/json'
            && $request['generationConfig']['responseJsonSchema'] === $schema);
    }
}

class RecipeFakeLlm implements AiProviderInterface
{
    /** @var list<array{prompt: string, options: array<string, mixed>}> */
    public array $calls = [];

    /**
     * @param  string|null  $extraction  reply to the structured extraction call; null throws
     */
    public function __construct(private ?string $extraction) {}

    public function generateText(string $prompt, array $options = []): string
    {
        $this->calls[] = ['prompt' => $prompt, 'options' => $options];

        if (isset($options['json_schema'])) {
            if ($this->extraction === null) {
                throw new \RuntimeException('provider down');
            }

            return $this->extraction;
        }

        if ($this->extraction === null) {
            throw new \RuntimeException('provider down');
        }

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
}
