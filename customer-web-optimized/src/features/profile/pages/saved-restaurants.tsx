import { useMemo } from 'react';
import { useInfiniteQuery } from '@tanstack/react-query';
import { Link, useNavigate } from 'react-router-dom';
import { ArrowLeft, Bookmark } from 'lucide-react';
import { FeaturedRestaurantCard } from '@/modules/food/components/restaurant/featured-restaurant-card';
import { favouritesService } from '@/modules/food/services/engagement';
import { useFavouritesStore } from '@/modules/food/stores/favouritesStore';
import { Button } from '@/shared/components/ui/button';
import { Skeleton } from '@/shared/components/ui/skeleton';
import { EmptyState, ErrorState } from '@/shared/components/ui/state';

/**
 * Profile → Saved restaurants: every restaurant the customer bookmarked on a
 * listing card or a restaurant page, most recently saved first. The browser's
 * own bookmarks are merged into the account first, and un-bookmarking a card
 * removes it from the list straight away.
 */
export function SavedRestaurantsPage() {
  const navigate = useNavigate();
  const savedIds = useFavouritesStore((s) => s.restaurantIds);
  const syncFromServer = useFavouritesStore((s) => s.syncFromServer);

  const query = useInfiniteQuery({
    queryKey: ['favourite-restaurants'],
    initialPageParam: 1,
    queryFn: async ({ pageParam }) => {
      if (pageParam === 1) await syncFromServer().catch(() => undefined);
      return favouritesService.listRestaurants(pageParam);
    },
    getNextPageParam: (last) => (last && last.current_page < last.last_page ? last.current_page + 1 : undefined),
  });

  const restaurants = useMemo(() => {
    const seen = new Set<number>();
    return (query.data?.pages ?? [])
      .flatMap((p) => p?.data ?? [])
      .filter((r) => {
        if (!savedIds.includes(r.id) || seen.has(r.id)) return false;
        seen.add(r.id);
        return true;
      });
  }, [query.data, savedIds]);

  return (
    <div className="mx-auto max-w-2xl space-y-5">
      <div>
        <Link to="/profile" className="mb-1 inline-flex items-center gap-1 text-sm font-semibold text-brand-600">
          <ArrowLeft className="h-4 w-4" /> Profile
        </Link>
        <h1 className="text-xl font-extrabold text-neutral-900">Saved restaurants</h1>
      </div>

      {query.isLoading && <Skeleton className="h-64 w-full rounded-3xl" />}
      {query.isError && (
        <ErrorState title="Couldn't load your saved restaurants" action={{ label: 'Retry', onClick: () => query.refetch() }} />
      )}

      {query.data && restaurants.length === 0 && (
        <EmptyState
          icon={Bookmark}
          title="No saved restaurants yet"
          description="Tap the bookmark on a restaurant to save it. Your saved restaurants will show up here."
          action={{ label: 'Browse restaurants', onClick: () => navigate('/food') }}
        />
      )}

      <div className="space-y-4">
        {restaurants.map((restaurant) => (
          <FeaturedRestaurantCard key={restaurant.id} restaurant={restaurant} eager={false} />
        ))}
      </div>

      {query.hasNextPage && (
        <div className="flex justify-center">
          <Button variant="outline" onClick={() => void query.fetchNextPage()} disabled={query.isFetchingNextPage}>
            {query.isFetchingNextPage ? 'Loading…' : 'Load more'}
          </Button>
        </div>
      )}
    </div>
  );
}
