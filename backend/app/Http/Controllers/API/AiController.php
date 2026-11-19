<?php

namespace App\Http\Controllers\API;

use App\Models\Cart;
use App\Models\Store;
use App\Models\UserActivityEvent;
use App\Services\Ai\ActivityTracker;
use App\Services\Ai\AiAssistantService;
use App\Services\Ai\OfferSuggestionService;
use App\Services\AiRecommendationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AiController extends BaseController
{
    /** Optional customer coordinates: when sent, picks are limited to outlets serving them. */
    private const LOCATION_RULES = [
        'latitude' => 'sometimes|nullable|numeric|between:-90,90|required_with:longitude',
        'longitude' => 'sometimes|nullable|numeric|between:-180,180|required_with:latitude',
    ];

    public function __construct(
        private AiRecommendationService $aiService,
        private AiAssistantService $assistantService,
        private ActivityTracker $tracker,
    ) {}

    /**
     * C12: GET /ai/recommendations?vertical=food|grocery -> {items, reason}.
     */
    public function recommend(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vertical' => 'sometimes|in:food,grocery',
            'limit' => 'sometimes|integer|min:1|max:30',
            'store_id' => 'sometimes|nullable|integer|exists:stores,id',
            'veg' => 'sometimes|boolean',
        ] + self::LOCATION_RULES);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $result = $this->aiService->recommend(
                $request->user(),
                (string) $request->input('vertical', 'food'),
                (int) $request->input('limit', 10),
                $request->filled('store_id') ? (int) $request->input('store_id') : null,
                $this->location($request),
                $request->boolean('veg'),
            );

            return $this->success($result);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Legacy: GET /ai/recommendations/{service} -> list of items.
     */
    public function recommendations(Request $request, $service)
    {
        try {
            $user = $request->user();

            $recommendations = match ($service) {
                'food' => $this->aiService->recommendFood($user),
                'grocery' => $this->aiService->recommendGrocery($user),
                default => [],
            };

            return $this->success($recommendations);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * C12: GET /ai/suggestions -> proactive cards.
     */
    public function suggestions(Request $request)
    {
        $validator = Validator::make($request->all(), ['veg' => 'sometimes|boolean'] + self::LOCATION_RULES);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            return $this->success($this->aiService->getProactiveSuggestions($request->user(), $this->location($request), $request->boolean('veg')));
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function groceryPredictions(Request $request)
    {
        try {
            $suggestions = $this->aiService->getReplenishmentSuggestions($request->user());

            return $this->success($suggestions);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function monthlySuggestions(Request $request)
    {
        try {
            $suggestions = $this->aiService->getMonthlySuggestions($request->user());

            return $this->success($suggestions);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * C12: POST /ai/events {type, entity_type, entity_id, meta?}.
     */
    public function events(Request $request)
    {
        // The customer app sends searches as entity_type 'search' with
        // entity_id null and meta.query, and the vertical inside meta.
        if ($request->input('entity_type') === 'search') {
            $request->merge(['entity_type' => 'query']);
        }
        if (! $request->filled('vertical') && is_array($request->input('meta'))
            && in_array($request->input('meta.vertical'), ['food', 'grocery', 'rides'], true)) {
            $request->merge(['vertical' => $request->input('meta.vertical')]);
        }

        $validator = Validator::make($request->all(), [
            'type' => 'required|in:view,search,add_to_cart',
            'entity_type' => 'required|in:product,restaurant,store,category,query',
            'entity_id' => 'required_unless:entity_type,query|nullable|integer|min:1',
            'meta.query' => 'sometimes|nullable|string|max:200',
            'vertical' => 'sometimes|nullable|in:food,grocery,rides',
            'meta' => 'sometimes|nullable|array|max:10',
            'meta.*' => 'nullable',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $meta = $request->input('meta');
        if ($meta !== null && strlen((string) json_encode($meta)) > 2048) {
            return $this->error('Validation failed', ['meta' => ['The meta payload is too large.']], 422);
        }

        $event = $this->tracker->record(
            $request->user()->id,
            (string) $request->input('type'),
            (string) $request->input('entity_type'),
            $request->filled('entity_id') ? (int) $request->input('entity_id') : null,
            $request->input('vertical'),
            $meta,
        );

        if (! $event instanceof UserActivityEvent) {
            return $this->error('Could not record the event', null, 500);
        }

        return $this->success(['id' => $event->id], 'Event recorded', 201);
    }

    /**
     * §7.1 AI cart suggestions: GET /ai/cart-suggestions?cart_type=food|grocery
     * -> {items, reason, source}, built from "frequently bought together"
     * for what is in the customer's own cart.
     */
    public function cartSuggestions(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'cart_type' => 'required|in:food,grocery',
            'limit' => 'sometimes|integer|min:1|max:20',
        ] + self::LOCATION_RULES);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            return $this->success($this->aiService->cartSuggestions(
                $request->user(),
                (string) $request->input('cart_type'),
                (int) $request->input('limit', 10),
                $this->location($request),
            ));
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * §7.1 offer suggestions: GET /ai/offers?service=food|grocery|rides&cart_type=
     * -> {offers}. With cart_type the customer's cart is priced, and coupons
     * just out of reach come back as "add ₹X more" nudges.
     */
    public function offers(Request $request, OfferSuggestionService $offers)
    {
        $validator = Validator::make($request->all(), [
            'service' => 'sometimes|nullable|in:food,grocery,rides',
            'cart_type' => 'sometimes|nullable|in:food,grocery',
            'limit' => 'sometimes|integer|min:1|max:10',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if (! $this->aiService->isEnabled()) {
            return $this->success(['offers' => []]);
        }

        try {
            $cart = $request->filled('cart_type')
                ? Cart::query()->where('user_id', $request->user()->id)->where('cart_type', $request->input('cart_type'))->first()
                : null;

            return $this->success(['offers' => $offers->suggestionsFor(
                $request->user(),
                $request->input('service') ?: $request->input('cart_type'),
                $cart,
                (int) $request->input('limit', 5),
            )]);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * §7.1 personalised rides: GET /ai/ride-suggestions?latitude=&longitude=
     * -> {suggestions} learnt from the customer's own completed rides.
     */
    public function rideSuggestions(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'sometimes|integer|min:1|max:10',
        ] + self::LOCATION_RULES);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if (! $this->aiService->isEnabled()) {
            return $this->success(['suggestions' => []]);
        }

        try {
            return $this->success(['suggestions' => $this->aiService->ridePatterns()->rideSuggestions(
                $request->user(),
                $this->location($request),
                (int) $request->input('limit', 5),
            )]);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * §7.1 cross-vertical: GET /ai/delivery-timing?store_id= -> {timing}
     * where timing (or null) is the delivery window that suits the customer's
     * ride habits, with the store's matching bookable slot when one exists.
     */
    public function deliveryTiming(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'store_id' => 'sometimes|nullable|integer|exists:stores,id',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if (! $this->aiService->isEnabled()) {
            return $this->success(['timing' => null]);
        }

        try {
            $store = $request->filled('store_id') ? Store::find((int) $request->input('store_id')) : null;

            return $this->success(['timing' => $this->aiService->ridePatterns()->deliveryTiming($request->user(), $store)]);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    private function location(Request $request): ?array
    {
        if (! $request->filled('latitude') || ! $request->filled('longitude')) {
            return null;
        }

        return ['latitude' => (float) $request->input('latitude'), 'longitude' => (float) $request->input('longitude')];
    }

    /**
     * C12: POST /ai/assistant {message, context?} -> {reply, items, actions}.
     */
    public function assistant(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'message' => 'required|string|max:1000',
            'context' => 'sometimes|nullable|in:food,grocery,rides,general',
        ] + self::LOCATION_RULES);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if (! $this->aiService->isEnabled()) {
            return $this->success([
                'reply' => 'The assistant is currently unavailable.',
                'response' => 'The assistant is currently unavailable.',
                'items' => [],
                'actions' => [],
                'intent' => 'disabled',
                'source' => 'disabled',
            ]);
        }

        try {
            return $this->success($this->assistantService->respond(
                $request->user(),
                (string) $request->input('message'),
                $request->input('context'),
                $this->location($request),
            ));
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }
}
