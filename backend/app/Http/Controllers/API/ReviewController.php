<?php

namespace App\Http\Controllers\API;

use App\Models\Restaurant;
use App\Models\Review;
use App\Models\Store;
use App\Models\Vendor;
use App\Services\Food\RestaurantInsightsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public, read-only customer reviews for restaurants and grocery stores.
 *
 * Only published/approved reviews are listed, and reviewer identity is
 * reduced to a display name ("Priya S.") — no ids, phone or email leak.
 */
class ReviewController extends BaseController
{
    /** Statuses that are visible to the public. */
    private const VISIBLE_STATUSES = RestaurantInsightsService::VISIBLE_REVIEW_STATUSES;

    public function restaurantReviews(Request $request, $id): JsonResponse
    {
        if (! Restaurant::whereKey($id)->exists()) {
            return $this->error('Restaurant not found', null, 404);
        }

        return $this->listFor($request, [[Restaurant::class, [(int) $id]]]);
    }

    public function storeReviews(Request $request, $id): JsonResponse
    {
        if (! Store::whereKey($id)->exists()) {
            return $this->error('Store not found', null, 404);
        }

        return $this->listFor($request, [[Store::class, [(int) $id]]]);
    }

    /**
     * Reviews across every outlet (restaurants and stores) owned by a vendor.
     */
    public function vendorReviews(Request $request, $id): JsonResponse
    {
        $vendor = Vendor::find($id);

        if (! $vendor) {
            return $this->error('Vendor not found', null, 404);
        }

        return $this->listFor($request, [
            [Restaurant::class, Restaurant::where('vendor_id', $vendor->id)->pluck('id')->all()],
            [Store::class, Store::where('vendor_id', $vendor->id)->pluck('id')->all()],
        ]);
    }

    /**
     * @param  array<int, array{0: class-string, 1: array<int, int>}>  $targets
     */
    private function listFor(Request $request, array $targets): JsonResponse
    {
        $perPage = max(1, min(50, (int) $request->query('per_page', 10)));

        $scope = function (Builder $query) use ($targets): void {
            $query->whereIn('status', self::VISIBLE_STATUSES)
                ->where(function (Builder $q) use ($targets): void {
                    $matched = false;
                    foreach ($targets as [$type, $ids]) {
                        if ($ids === []) {
                            continue;
                        }
                        $matched = true;
                        $q->orWhere(fn (Builder $inner) => $inner
                            ->where('reviewable_type', $type)
                            ->whereIn('reviewable_id', $ids));
                    }
                    if (! $matched) {
                        $q->whereRaw('1 = 0');
                    }
                });
        };

        $summaryRows = Review::query()->tap($scope)
            ->selectRaw('ROUND(rating) as stars, COUNT(*) as total, SUM(rating) as rating_sum')
            ->groupByRaw('ROUND(rating)')
            ->get();

        $count = (int) $summaryRows->sum('total');
        $distribution = [];
        for ($star = 5; $star >= 1; $star--) {
            $distribution[(string) $star] = (int) ($summaryRows->firstWhere('stars', $star)?->total ?? 0);
        }

        $page = Review::query()->tap($scope)
            ->with('user:id,name')
            ->latest('id')
            ->paginate($perPage);

        $page->getCollection()->transform(fn (Review $review) => [
            'id' => $review->id,
            'rating' => (float) $review->rating,
            'comment' => $review->comment,
            'images' => array_values(array_filter((array) ($review->images ?? []), fn ($image) => is_string($image) && $image !== '')),
            'reviewer_name' => $this->displayName($review->user?->name),
            'reviewer_initials' => $this->initials($review->user?->name),
            'created_at' => $review->created_at?->toISOString(),
        ]);

        return $this->success($page, '', 200, [
            'summary' => [
                'average' => $count > 0 ? round((float) $summaryRows->sum('rating_sum') / $count, 1) : null,
                'count' => $count,
                'distribution' => $distribution,
            ],
        ]);
    }

    /**
     * "PS" for "Priya Sharma", "P" for "Priya", "C" when no name is known.
     */
    private function initials(?string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim((string) $name)) ?: [], fn ($part) => $part !== ''));

        if ($parts === []) {
            return 'C';
        }

        $first = mb_strtoupper(mb_substr($parts[0], 0, 1));
        $last = count($parts) > 1 ? mb_strtoupper(mb_substr(end($parts), 0, 1)) : '';

        return $first.$last;
    }

    private function displayName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
        $first = $parts[0] ?? '';
        if ($first === '') {
            return 'Customer';
        }
        $last = count($parts) > 1 ? end($parts) : '';

        return $last !== '' ? $first.' '.mb_strtoupper(mb_substr($last, 0, 1)).'.' : $first;
    }
}
