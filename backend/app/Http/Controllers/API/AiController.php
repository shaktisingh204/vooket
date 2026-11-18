<?php

namespace App\Http\Controllers\API;

use App\Models\UserActivityEvent;
use App\Services\Ai\ActivityTracker;
use App\Services\Ai\AiAssistantService;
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
        $validator = Validator::make($request->all(), self::LOCATION_RULES);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            return $this->success($this->aiService->getProactiveSuggestions($request->user(), $this->location($request)));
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
