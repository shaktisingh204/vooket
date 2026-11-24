import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ChevronRight, ShieldCheck, Star } from 'lucide-react';
import { Image } from '@/shared/components/ui/image';
import { Skeleton } from '@/shared/components/ui/skeleton';
import { reviewsService, type OutletReview, type ReviewSummary } from '@/modules/food/services/engagement';
import { cn } from '@/shared/utils/utils';

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** "12 Nov 2026" — an absolute date, so an old review never reads as new. */
export function reviewDate(iso: string | null): string {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  return `${d.getDate()} ${MONTHS[d.getMonth()]} ${d.getFullYear()}`;
}

/** "PS" for "Priya S." when the server did not send initials. */
export function reviewerInitials(review: Pick<OutletReview, 'reviewer_name' | 'reviewer_initials'>): string {
  if (review.reviewer_initials) return review.reviewer_initials;
  const parts = (review.reviewer_name ?? '').replace(/\./g, '').trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return 'C';
  const first = parts[0][0] ?? '';
  const last = parts.length > 1 ? (parts[parts.length - 1][0] ?? '') : '';
  return `${first}${last}`.toUpperCase() || 'C';
}

function ratingTone(rating: number): string {
  if (rating >= 4) return 'bg-z-green';
  if (rating >= 3) return 'bg-[#59a72c]';
  if (rating >= 2) return 'bg-[#e8a10a]';
  return 'bg-danger';
}

export function ReviewCard({ review }: { review: OutletReview }) {
  const images = (review.images ?? []).filter((src) => typeof src === 'string' && src.length > 0);
  return (
    <article className="rounded-2xl border border-neutral-200 bg-white p-3.5" data-testid={`review-${review.id}`}>
      <div className="flex items-center gap-2.5">
        <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-food-50 text-[13px] font-bold text-food-700">
          {reviewerInitials(review)}
        </span>
        <div className="min-w-0 flex-1">
          <p className="truncate text-sm font-semibold text-neutral-900">{review.reviewer_name}</p>
          <p className="text-xs text-neutral-400">{reviewDate(review.created_at)}</p>
        </div>
        <span
          className={cn('inline-flex shrink-0 items-center gap-0.5 rounded-md px-1.5 py-0.5 text-xs font-bold text-white', ratingTone(review.rating))}
          aria-label={`${review.rating} out of 5 stars`}
        >
          {Number(review.rating).toFixed(0)}
          <Star className="h-2.5 w-2.5 fill-white" strokeWidth={0} />
        </span>
      </div>
      {review.comment && <p className="mt-2 text-sm leading-relaxed text-neutral-700">{review.comment}</p>}
      {images.length > 0 && (
        <div className="no-scrollbar mt-2.5 flex gap-2 overflow-x-auto">
          {images.map((src, i) => (
            <Image key={`${src}-${i}`} src={src} alt="Review photo" className="h-20 w-20 shrink-0 rounded-xl object-cover" />
          ))}
        </div>
      )}
    </article>
  );
}

/** Average, total and the 5★…1★ bars. */
export function RatingBreakdown({ summary }: { summary: ReviewSummary }) {
  const total = Math.max(1, summary.count);
  const avg = summary.average ?? 0;
  return (
    <div className="flex items-center gap-5 rounded-2xl border border-neutral-200 bg-white p-4">
      <div className="flex w-24 shrink-0 flex-col items-center gap-1">
        <span className="text-4xl font-extrabold text-neutral-900">{summary.average != null ? summary.average.toFixed(1) : '–'}</span>
        <span className="flex gap-0.5" aria-hidden>
          {[1, 2, 3, 4, 5].map((n) => (
            <Star
              key={n}
              className={cn('h-3 w-3', n <= Math.round(avg) ? 'fill-food-600 text-food-600' : 'text-neutral-300')}
            />
          ))}
        </span>
        <span className="text-xs font-medium text-neutral-500">
          {summary.count} review{summary.count === 1 ? '' : 's'}
        </span>
      </div>
      <div className="min-w-0 flex-1 space-y-1.5">
        {[5, 4, 3, 2, 1].map((star) => {
          const n = summary.distribution?.[String(star)] ?? 0;
          return (
            <div key={star} className="flex items-center gap-2" aria-label={`${star} star: ${n}`}>
              <span className="w-6 text-xs font-semibold text-neutral-700">{star}★</span>
              <span className="h-1.5 flex-1 overflow-hidden rounded-full bg-neutral-100">
                <span className={cn('block h-full rounded-full', ratingTone(star))} style={{ width: `${Math.round((n / total) * 100)}%` }} />
              </span>
              <span className="w-7 text-right text-xs text-neutral-500">{n}</span>
            </div>
          );
        })}
      </div>
    </div>
  );
}

export function ReviewsTrustNote() {
  return (
    <p className="flex items-start gap-1.5 text-xs leading-snug text-neutral-500">
      <ShieldCheck className="mt-px h-3.5 w-3.5 shrink-0" />
      All reviews are from customers who ordered here. Restaurants cannot edit or remove them.
    </p>
  );
}

/**
 * The restaurant page's "Ratings & reviews" block at the bottom of the menu:
 * the latest few customer reviews and a link to the full list. With no
 * reviews yet it says so rather than disappearing.
 */
export function RestaurantReviewsPreview({ restaurantId, limit = 3 }: { restaurantId: number; limit?: number }) {
  const query = useQuery({
    queryKey: ['restaurant-reviews-preview', restaurantId, limit],
    queryFn: () => reviewsService.forRestaurant(restaurantId, 1, limit),
    enabled: Number.isFinite(restaurantId) && restaurantId > 0,
    retry: false,
    staleTime: 60_000,
  });

  if (query.isError) return null;

  const reviews = query.data?.page.data ?? [];
  const summary = query.data?.summary ?? null;
  const total = summary?.count ?? query.data?.page.total ?? reviews.length;

  return (
    <section id="restaurant-reviews" aria-labelledby="restaurant-reviews-title" className="space-y-3">
      <div className="flex items-center justify-between gap-3">
        <h3 id="restaurant-reviews-title" className="text-[19px] font-extrabold tracking-tight text-neutral-900">
          Ratings &amp; reviews
        </h3>
        {summary?.average != null && (
          <span className="inline-flex items-center gap-1 rounded-full bg-z-green px-2.5 py-1 text-xs font-bold text-white">
            <Star className="h-3 w-3 fill-white" strokeWidth={0} />
            {summary.average.toFixed(1)} · {summary.count}
          </span>
        )}
      </div>

      {query.isLoading ? (
        <Skeleton className="h-28 w-full rounded-2xl" />
      ) : reviews.length === 0 ? (
        <p className="text-sm text-neutral-500">No reviews yet. Reviews from customers who order here will show up here.</p>
      ) : (
        <>
          {reviews.map((review) => (
            <ReviewCard key={review.id} review={review} />
          ))}
          <Link
            to={`/restaurant/${restaurantId}/reviews`}
            aria-label={`See all ${total} reviews`}
            className="flex items-center justify-center gap-1 rounded-xl border border-neutral-200 py-3 text-sm font-bold text-food-600 transition-colors hover:bg-food-50"
          >
            See all reviews <ChevronRight className="h-4 w-4" />
          </Link>
        </>
      )}

      <ReviewsTrustNote />
    </section>
  );
}
