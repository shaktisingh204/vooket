<?php

namespace App\Services\Ai;

use App\Infrastructure\Interfaces\AiProviderInterface;
use App\Infrastructure\Providers\Ai\MockAiProvider;
use App\Infrastructure\Providers\Implementations\LogAiProvider;
use App\Models\Order;
use App\Models\Product;
use App\Models\SavedPlace;
use App\Models\User;
use App\Services\AiRecommendationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Grounded shopping assistant (C12 POST /ai/assistant).
 *
 * The server always does the grounding itself (catalog search over available
 * items, order history, recipe-to-grocery matching, replenishment, rides) and
 * returns real items/actions. When an LLM provider is configured it phrases
 * the reply from that grounded context and extracts recipe ingredients as
 * structured JSON; otherwise a heuristic reply and the built-in recipe book
 * are used, so the endpoint works with no API key.
 */
class AiAssistantService
{
    public function __construct(
        private AiProviderInterface $ai,
        private AiRecommendationService $recommendations,
    ) {}

    public function llmConfigured(): bool
    {
        return ! ($this->ai instanceof MockAiProvider) && ! ($this->ai instanceof LogAiProvider);
    }

    /** JSON schema for LLM ingredient extraction (structured output). */
    private const INGREDIENTS_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'dish' => ['type' => 'string'],
            'ingredients' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['dish', 'ingredients'],
        'additionalProperties' => false,
    ];

    /** Rows the assistant's typo-tolerant fallback search scores. */
    private const FUZZY_POOL = 300;

    /** Messages with more search tokens than this skip the fuzzy fallback. */
    private const FUZZY_MAX_TOKENS = 4;

    /**
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return array{reply: string, response: string, items: list<Product>, actions: list<array<string, mixed>>, intent: string, source: string}
     */
    public function respond(User $user, string $message, ?string $context = null, ?array $location = null): array
    {
        $intent = $this->detectIntent($message, $context);

        $grounded = match ($intent) {
            'recipe' => $this->recipe($message, $location, $user),
            'reorder' => $this->reorder($user, $location),
            'replenish' => $this->replenish($user),
            'ride' => $this->ride($user, $message),
            'recommend' => $this->recommend($user, $context, $location),
            default => $this->catalogSearch($message, $context, $location),
        };

        $this->recommendations->withCardRelations($grounded['items']);

        $reply = $grounded['reply'];
        $source = 'heuristic';

        if ($this->llmConfigured() && $this->consumeLlmBudget($user)) {
            try {
                $reply = $this->ai->generateText($this->llmPrompt($user, $message, $intent, $grounded), [
                    'system' => 'You are the shopping assistant of Vooket, a food delivery, grocery and ride-hailing app in India. '
                        .'Answer in at most 3 short sentences. Only mention items, prices, orders and places present in the provided JSON context; '
                        .'never invent products, prices or offers. If the context has no items, say so and suggest what the user can try.',
                    'max_tokens' => 1024,
                ]);
                $source = 'llm';
            } catch (\Throwable $e) {
                Log::warning('[AI] assistant LLM failed, using heuristic reply', ['error' => $e->getMessage()]);
            }
        }

        $response = [
            'reply' => $reply,
            'response' => $reply,
            'items' => array_values($grounded['items']),
            'actions' => array_values($grounded['actions']),
            'intent' => $intent,
            'source' => $source,
        ];

        if ($intent === 'recipe' && isset($grounded['context'])) {
            $response['recipe'] = $grounded['context'];
        }

        return $response;
    }

    /**
     * Per-user and global daily caps on LLM phrasing calls. Past either cap
     * the grounded heuristic reply is used, so spend is bounded.
     */
    private function consumeLlmBudget(User $user): bool
    {
        $perUser = (int) config('services.ai.assistant_daily_user_limit', 100);
        $global = (int) config('services.ai.assistant_daily_global_limit', 5000);
        $day = now()->toDateString();
        $userKey = "ai-assistant-llm:user:{$user->id}:{$day}";
        $globalKey = "ai-assistant-llm:global:{$day}";

        if (($perUser > 0 && RateLimiter::tooManyAttempts($userKey, $perUser))
            || ($global > 0 && RateLimiter::tooManyAttempts($globalKey, $global))) {
            return false;
        }

        RateLimiter::hit($userKey, 86400);
        RateLimiter::hit($globalKey, 86400);

        return true;
    }

    public function detectIntent(string $message, ?string $context = null): string
    {
        $text = SmartSearch::normalize($message);
        $has = fn (array $words) => collect($words)->contains(fn ($w) => preg_match('/\b'.preg_quote($w, '/').'\b/u', $text) === 1);
        // Separators must be read off the raw message: normalize() strips them.
        $isList = preg_match('/[,;\n]/', $message) === 1;

        return match (true) {
            $has(['recipe', 'ingredient', 'ingredients', 'cook', 'make', 'prepare', 'what do i need', 'shopping list', 'grocery list', 'groceries for'])
                || ($isList && $context === 'grocery') => 'recipe',
            $has(['again', 'reorder', 'usual', 'last order', 'repeat']) => 'reorder',
            $has(['running low', 'restock', 'replenish', 'run out', 'finished']) => 'replenish',
            $context === 'rides' || $has(['ride', 'cab', 'taxi', 'auto', 'drop me', 'go to', 'take me']) => 'ride',
            $has(['suggest', 'recommend', 'hungry', 'what should i', 'surprise']) => 'recommend',
            default => 'search',
        };
    }

    /**
     * Recipe-to-grocery for any dish. Ingredients come from, in order:
     * the configured LLM (structured JSON output), the built-in
     * {@see RecipeCatalog} of common Indian/Odia dishes, or the ingredient
     * phrase parser for pasted lists and unknown dishes. Each ingredient is
     * then matched to an orderable grocery product.
     *
     * @param  array{latitude: float, longitude: float}|null  $location
     * @return array{reply: string, items: list<Product>, actions: list<array<string, mixed>>, context?: array<string, mixed>}
     */
    public function recipe(string $message, ?array $location = null, ?User $user = null): array
    {
        $dish = null;
        $ingredients = [];
        $ingredientsSource = 'parsed';

        $fromLlm = $user ? $this->llmIngredients($user, $message) : null;
        $parsed = RecipeCatalog::parseIngredients($message);
        $isList = preg_match('/[,;\n]/', $message) === 1 && count($parsed) >= 2;
        $known = $isList ? null : RecipeCatalog::match($message);

        if ($fromLlm) {
            [$dish, $ingredients] = [$fromLlm['dish'], $fromLlm['ingredients']];
            $ingredientsSource = 'llm';
        } elseif ($known) {
            [$dish, $ingredients] = [$known['dish'], $known['ingredients']];
            $ingredientsSource = 'recipe_book';
        } else {
            $ingredients = $parsed;
        }

        $matched = [];
        $missing = [];
        $pool = $this->recommendations->orderable(
            $this->recommendations->availableProducts('grocery')->latest('id')->limit(2000)->get(),
            $location,
        );

        foreach ($ingredients as $ingredient) {
            $best = SmartSearch::rank($ingredient, $pool, fn (Product $p) => (string) $p->name, 0.65)[0] ?? null;
            if ($best && ! isset($matched[$best->id])) {
                $best->setAttribute('matched_ingredient', $ingredient);
                $matched[$best->id] = $best;
            } elseif (! $best) {
                $missing[] = $ingredient;
            }
        }

        $label = $dish ? "For {$dish}" : 'For your list';
        $reply = match (true) {
            (bool) $matched => "{$label}, I found ".count($matched).' item(s): '.collect($matched)->pluck('name')->implode(', ').'.'
                .($missing ? ' Not available right now: '.implode(', ', $missing).'.' : ''),
            $ingredientsSource === 'parsed' && ! $isList && count($ingredients) === 1 => "I don't have a recipe for {$ingredients[0]} yet. "
                .'Send me its ingredients as a list (for example "rice, moong dal, ghee") and I will find them for you.',
            default => "{$label}, I couldn't find matching grocery items available right now.",
        };

        return [
            'reply' => $reply,
            'items' => array_values($matched),
            'actions' => $matched ? [['type' => 'add_to_cart', 'product_ids' => array_keys($matched), 'label' => 'Add all to cart']] : [],
            'context' => [
                'dish' => $dish,
                'ingredients' => $ingredients,
                'missing' => $missing,
                'ingredients_source' => $ingredientsSource,
            ],
        ];
    }

    /**
     * Ask the configured LLM for a dish's grocery ingredients as structured
     * JSON. Returns null (so the built-in recipe book / parser is used) when
     * no LLM is configured, the daily budget is spent, the call fails or the
     * answer is not usable.
     *
     * @return array{dish: string|null, ingredients: list<string>}|null
     */
    private function llmIngredients(User $user, string $message): ?array
    {
        if (! $this->llmConfigured() || ! $this->consumeLlmBudget($user)) {
            return null;
        }

        try {
            $raw = $this->ai->generateText(
                "Message:\n".mb_substr($message, 0, 1000),
                [
                    'system' => 'You turn cooking requests into grocery shopping lists for an Indian quick-commerce app. '
                        .'Given a dish name (any cuisine, including regional Indian dishes such as Odia food) or a pasted list of items, '
                        .'return the grocery ingredients needed as short generic product names a shop would stock '
                        .'(e.g. "basmati rice", "toor dal", "turmeric powder", "paneer"), without quantities or preparation steps, at most '
                        .RecipeCatalog::MAX_INGREDIENTS.' items. Skip water. If the message is not about food or cooking, return an empty list. '
                        .'Reply with JSON only: {"dish": string, "ingredients": string[]} (dish is "" for a plain list).',
                    'max_tokens' => 1024,
                    'json_schema' => self::INGREDIENTS_SCHEMA,
                ],
            );
        } catch (\Throwable $e) {
            Log::warning('[AI] recipe ingredient extraction failed, using recipe book', ['error' => $e->getMessage()]);

            return null;
        }

        $data = self::decodeJsonObject($raw);
        if (! is_array($data) || ! is_array($data['ingredients'] ?? null)) {
            return null;
        }

        $ingredients = [];
        foreach ($data['ingredients'] as $ingredient) {
            $clean = is_string($ingredient) ? RecipeCatalog::cleanPhrase($ingredient) : '';
            if ($clean !== '' && ! in_array($clean, $ingredients, true)) {
                $ingredients[] = $clean;
            }
        }

        if ($ingredients === []) {
            return null;
        }

        $dish = is_string($data['dish'] ?? null) ? trim(mb_substr($data['dish'], 0, 80)) : '';

        return [
            'dish' => $dish !== '' ? mb_strtolower($dish) : null,
            'ingredients' => array_slice($ingredients, 0, RecipeCatalog::MAX_INGREDIENTS),
        ];
    }

    /**
     * Parse a JSON object out of an LLM reply, tolerating code fences or
     * prose around it (providers without enforced structured output).
     *
     * @return array<string, mixed>|null
     */
    private static function decodeJsonObject(string $raw): ?array
    {
        $decoded = json_decode(trim($raw), true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(substr($raw, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{reply: string, items: list<Product>, actions: list<array<string, mixed>>, context?: array<string, mixed>}
     */
    public function reorder(User $user, ?array $location = null): array
    {
        $orders = Order::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['DELIVERED', 'COMPLETED'])
            ->with('items:id,order_id,product_id,product_name,quantity')
            ->latest('id')
            ->limit(3)
            ->get();

        if ($orders->isEmpty()) {
            return ['reply' => "You don't have any completed orders yet. Want me to suggest something?", 'items' => [], 'actions' => [['type' => 'browse', 'vertical' => 'food']]];
        }

        $last = $orders->first();
        $productIds = $last->items->pluck('product_id')->all();
        $items = $this->recommendations->orderable(
            $this->recommendations->availableProducts()->whereIn('id', $productIds ?: [0])->get(),
            $location,
        )->all();

        return [
            'reply' => 'Your last order #'.$last->order_number.' had '.$last->items->pluck('product_name')->implode(', ').'. I can rebuild your cart with the items still available.',
            'items' => $items,
            'actions' => $orders->map(fn (Order $o) => ['type' => 'reorder', 'order_id' => $o->id, 'label' => 'Reorder #'.$o->order_number])->all(),
            'context' => ['recent_orders' => $orders->map(fn (Order $o) => ['order_number' => $o->order_number, 'type' => $o->order_type, 'items' => $o->items->pluck('product_name')->all()])->all()],
        ];
    }

    /**
     * @return array{reply: string, items: list<Product>, actions: list<array<string, mixed>>}
     */
    public function replenish(User $user): array
    {
        $due = $this->recommendations->getReplenishmentSuggestions($user);

        if (! $due) {
            return ['reply' => 'Nothing looks due for a restock yet based on your purchase history.', 'items' => [], 'actions' => []];
        }

        $items = collect($due)->pluck('product')->all();

        return [
            'reply' => 'You may be running low on '.collect($items)->pluck('name')->implode(', ').'.',
            'items' => $items,
            'actions' => [['type' => 'add_to_cart', 'product_ids' => collect($items)->pluck('id')->all(), 'label' => 'Add to cart']],
        ];
    }

    /**
     * @return array{reply: string, items: list<Product>, actions: list<array<string, mixed>>}
     */
    public function ride(User $user, string $message): array
    {
        $places = SavedPlace::query()->where('user_id', $user->id)->get();
        $text = SmartSearch::normalize($message);
        $match = $places->first(fn (SavedPlace $p) => $p->label && str_contains($text, mb_strtolower((string) $p->label)));

        if ($match) {
            return [
                'reply' => "Booking a ride to {$match->label} ({$match->address}).",
                'items' => [],
                'actions' => [['type' => 'book_ride', 'destination' => ['label' => $match->label, 'address' => $match->address, 'latitude' => (float) $match->latitude, 'longitude' => (float) $match->longitude]]],
            ];
        }

        return [
            'reply' => $places->isEmpty()
                ? 'Where would you like to go? Save places like Home or Work for one-tap rides.'
                : 'Where would you like to go? Your saved places: '.$places->pluck('label')->implode(', ').'.',
            'items' => [],
            'actions' => $places->take(4)->map(fn (SavedPlace $p) => ['type' => 'book_ride', 'destination' => ['label' => $p->label, 'address' => $p->address, 'latitude' => (float) $p->latitude, 'longitude' => (float) $p->longitude]])->values()->all(),
        ];
    }

    /**
     * @return array{reply: string, items: list<Product>, actions: list<array<string, mixed>>}
     */
    public function recommend(User $user, ?string $context, ?array $location = null): array
    {
        $vertical = $context === 'grocery' ? 'grocery' : 'food';
        $result = $this->recommendations->recommend($user, $vertical, 6, null, $location);

        return [
            'reply' => $result['items']
                ? $result['reason'].': '.collect($result['items'])->pluck('name')->take(4)->implode(', ').'.'
                : 'Nothing is available to recommend right now.',
            'items' => $result['items'],
            'actions' => $result['items'] ? [['type' => 'browse', 'vertical' => $vertical]] : [],
        ];
    }

    /**
     * @return array{reply: string, items: list<Product>, actions: list<array<string, mixed>>}
     */
    public function catalogSearch(string $message, ?string $context, ?array $location = null): array
    {
        $vertical = in_array($context, ['food', 'grocery'], true) ? $context : null;
        $terms = SmartSearch::likeTerms($message);

        $query = $this->recommendations->availableProducts($vertical);
        if ($terms) {
            $query->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $q->orWhere('name', 'like', '%'.$term.'%');
                }
            });
        }

        $candidates = $query->limit(200)->get();
        $items = SmartSearch::rank($message, $candidates, fn (Product $p) => (string) $p->name, 0.5);

        // Typo rescue only for short queries: long messages average below the
        // threshold anyway, and scoring them is the expensive part.
        if (! $items && count(SmartSearch::tokens($message)) <= self::FUZZY_MAX_TOKENS) {
            $pool = $this->recommendations->availableProducts($vertical)->latest('id')->limit(self::FUZZY_POOL)->get();
            $items = SmartSearch::rank($message, $pool, fn (Product $p) => (string) $p->name, 0.65);
        }

        $items = $this->recommendations->orderable(array_slice($items, 0, 24), $location)->take(8)->all();

        return [
            'reply' => $items
                ? 'Here is what I found: '.collect($items)->take(4)->map(fn (Product $p) => $p->name.' (₹'.$p->price.')')->implode(', ').'.'
                : "I couldn't find that right now. I can help with food, groceries, recipes or booking a ride.",
            'items' => $items,
            'actions' => $items ? [['type' => 'add_to_cart', 'product_ids' => collect($items)->pluck('id')->take(1)->all(), 'label' => 'Add top match']] : [],
        ];
    }

    /**
     * @param  array{reply: string, items: list<Product>, actions: list<array<string, mixed>>, context?: array<string, mixed>}  $grounded
     */
    private function llmPrompt(User $user, string $message, string $intent, array $grounded): string
    {
        $recentOrders = Order::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(5)
            ->with('items:id,order_id,product_name')
            ->get()
            ->map(fn (Order $o) => ['type' => $o->order_type, 'status' => $o->status, 'items' => $o->items->pluck('product_name')->all()])
            ->all();

        $context = [
            'intent' => $intent,
            'items' => collect($grounded['items'])->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'price' => (float) $p->price,
                'type' => $p->type,
                'reason' => $p->getAttribute('recommendation_reason'),
            ])->all(),
            'actions' => $grounded['actions'],
            'extra' => $grounded['context'] ?? null,
            'recent_orders' => $recentOrders,
            'draft_reply' => $grounded['reply'],
        ];

        return "Context JSON:\n".json_encode($context, JSON_UNESCAPED_UNICODE)."\n\nUser message:\n".$message;
    }
}
