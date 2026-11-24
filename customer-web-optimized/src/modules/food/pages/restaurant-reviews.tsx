import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { Link, useParams } from 'react-router-dom';
import { ArrowLeft, MessageSquareText } from 'lucide-react';
import { foodService } from '@/modules/food/services';
import { reviewsService } from '@/modules/food/services/engagement';
import { RatingBreakdown, ReviewCard, ReviewsTrustNote } from '@/modules/food/components/restaurant/restaurant-reviews';
import { Button } from '@/shared/components/ui/button';
import { Skeleton } from '@/shared/components/ui/skeleton';
import { EmptyState, ErrorState } from '@/shared/components/ui/state';

/**
 * Every customer review of a restaurant, newest first, with the rating
 * breakdown on top and a "Load more reviews" button for the next page.
 * Route: `/restaurant/:id/reviews`.
 */
export function RestaurantReviewsPage() {
  const { id } = useParams();
  const restaurantId = Number(id);

  const restaurant = useQuery({
    queryKey: ['restaurant', restaurantId],
    queryFn: () => foodService.getRestaurant(restaurantId),
    enabled: Number.isFinite(restaurantId),
  });

  const query = useInfiniteQuery({
    queryKey: ['restaurant-reviews', restaurantId],
    queryFn: ({ pageParam }) => reviewsService.forRestaurant(restaurantId, pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) =>
      last.page.current_page < last.page.last_page ? last.page.current_page + 1 : undefined,
    enabled: Number.isFinite(restaurantId),
    staleTime: 60_000,
  });

  const summary = query.data?.pages[0]?.summary ?? null;
  const reviews = query.data?.pages.flatMap((p) => p.page.data ?? []) ?? [];

  return (
    <div className="mx-auto w-full max-w-3xl px-[var(--page-gutter)] pb-[calc(var(--bottom-dock-h)+2rem)]">
      <div className="sticky top-0 z-30 -mx-[var(--page-gutter)] flex h-14 items-center gap-2 bg-white px-[var(--page-gutter)]">
        <Link
          to={`/restaurant/${restaurantId}`}
          aria-label="Back to the restaurant"
          className="tap -ml-2 flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-neutral-700 transition-colors hover:bg-neutral-100"
        >
          <ArrowLeft className="h-5 w-5" />
        </Link>
        <h1 className="min-w-0 flex-1 truncate text-lg font-bold tracking-tight text-neutral-900">
          {restaurant.data?.name ? `${restaurant.data.name} reviews` : 'Ratings & reviews'}
        </h1>
      </div>

      <div className="space-y-3 pt-2">
        {query.isLoading && <Skeleton className="h-40 w-full rounded-2xl" />}

        {query.isError && (
          <ErrorState title="Couldn't load the reviews" action={{ label: 'Try again', onClick: () => query.refetch() }} />
        )}

        {query.data && (
          <>
            {summary && summary.count > 0 && <RatingBreakdown summary={summary} />}
            <ReviewsTrustNote />

            {reviews.length === 0 ? (
              <EmptyState
                icon={MessageSquareText}
                title="No reviews yet"
                description="Reviews from customers who order here will show up here."
              />
            ) : (
              reviews.map((review) => <ReviewCard key={review.id} review={review} />)
            )}

            {query.hasNextPage && (
              <div className="flex justify-center pt-2">
                <Button variant="outline" onClick={() => void query.fetchNextPage()} disabled={query.isFetchingNextPage}>
                  {query.isFetchingNextPage ? 'Loading…' : 'Load more reviews'}
                </Button>
              </div>
            )}
          </>
        )}
      </div>
    </div>
  );
}
