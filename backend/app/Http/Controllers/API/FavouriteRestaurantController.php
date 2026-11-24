<?php

namespace App\Http\Controllers\API;

use App\Models\FavouriteRestaurant;
use App\Models\Restaurant;
use App\Services\Food\RestaurantInsightsService;
use App\Services\OrderRulesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's saved (bookmarked) restaurants: the bookmark on the food
 * listing card and on the restaurant page, and "Saved restaurants" in the
 * profile. Saving and removing are idempotent.
 */
class FavouriteRestaurantController extends BaseController
{
    public function __construct(private RestaurantInsightsService $insights) {}

    /**
     * Saved restaurants, most recently saved first, decorated like the food
     * listing so the same restaurant card can render them.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->query('per_page', 20)));
        $userId = (int) $request->user()->id;

        $page = Restaurant::query()
            ->select('restaurants.*')
            ->join('favourite_restaurants', 'favourite_restaurants.restaurant_id', '=', 'restaurants.id')
            ->where('favourite_restaurants.user_id', $userId)
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->with(['vendor:id,business_name,logo,cover_image,zone_id'])
            ->withAvg(['reviews as avg_rating' => fn ($q) => $q->whereIn('status', RestaurantInsightsService::VISIBLE_REVIEW_STATUSES)], 'rating')
            ->withCount(['reviews as review_count' => fn ($q) => $q->whereIn('status', RestaurantInsightsService::VISIBLE_REVIEW_STATUSES)])
            ->orderByDesc('favourite_restaurants.created_at')
            ->orderByDesc('favourite_restaurants.id')
            ->paginate($perPage);

        $this->insights->decorateRestaurants($page->getCollection(), ['user' => $request->user()]);

        return $this->success($page);
    }

    /**
     * Ids of every saved restaurant, so the apps can mark bookmarks without
     * loading the full cards.
     */
    public function ids(Request $request): JsonResponse
    {
        $ids = FavouriteRestaurant::where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->pluck('restaurant_id')
            ->map(fn ($id) => (int) $id)
            ->values();

        return $this->success(['restaurant_ids' => $ids]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $restaurant = Restaurant::whereHas('vendor', OrderRulesService::approvedVendor())->find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        FavouriteRestaurant::firstOrCreate([
            'user_id' => $request->user()->id,
            'restaurant_id' => $restaurant->id,
        ]);

        return $this->success([
            'restaurant_id' => $restaurant->id,
            'is_favourite' => true,
        ], 'Restaurant saved', 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        FavouriteRestaurant::where('user_id', $request->user()->id)
            ->where('restaurant_id', $id)
            ->delete();

        return $this->success([
            'restaurant_id' => $id,
            'is_favourite' => false,
        ], 'Restaurant removed from saved');
    }
}
