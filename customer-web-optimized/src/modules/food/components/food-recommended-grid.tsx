import type { Restaurant } from '@/shared/types/catalog';
import { FoodRecommendedCard } from './food-recommended-card';
import { Skeleton } from '@/shared/components/ui/skeleton';

/** The grid shows at most three rows of three on phones. */
export const RECOMMENDED_LIMIT = 9;

/**
 * The Food home's "Recommended for you" suggestions, laid out like the
 * reference: a compact 3-across grid that wraps into rows (up to nine
 * restaurants), each card a photo with the offer ribbon and rating badge,
 * then the name and delivery time. The backend ranks the list (order
 * history, favourites, cuisine, time of day, then popular/near kitchens), so
 * the order is kept as received. Geometry lives in `.rec-grid`
 * (food-layout.css), including the single scrollable row on very narrow
 * phones.
 */
export function FoodRecommendedGrid({
  restaurants,
  distanceFor,
}: {
  restaurants: Restaurant[];
  distanceFor: (restaurant: Restaurant) => number | null;
}) {
  return (
    <div className="rec-grid no-scrollbar">
      {restaurants.slice(0, RECOMMENDED_LIMIT).map((restaurant) => (
        <FoodRecommendedCard key={restaurant.id} restaurant={restaurant} distanceKm={distanceFor(restaurant)} />
      ))}
    </div>
  );
}

export function FoodRecommendedGridSkeleton() {
  return (
    <div className="rec-grid no-scrollbar" aria-hidden>
      {Array.from({ length: 6 }).map((_, index) => (
        <div key={index} className="min-w-0">
          <Skeleton className="aspect-[1.5/1.2] w-full rounded-2xl" />
          <div className="space-y-1.5 pt-3">
            <Skeleton className="h-3.5 w-4/5 rounded-md" />
            <Skeleton className="h-3 w-1/2 rounded-md" />
          </div>
        </div>
      ))}
    </div>
  );
}
