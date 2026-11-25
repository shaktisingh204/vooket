import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { ActivityIndicator, Pressable, ScrollView, Text, View } from 'react-native';
import { ChevronRight, ShieldCheck, Star } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { colors } from '@/shared/theme';
import type { OutletReview, ReviewSummary } from '@/shared/types/models';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

interface OutletReviewsProps {
  kind: 'restaurant' | 'store';
  outletId: number;
  /** Accent for stars / links (food red, grocery green, …). */
  accent?: string;
  /**
   * Preview mode: show only the latest `limit` reviews with a "See all
   * reviews" link (`onSeeAll`). Without it the full list loads page by page.
   */
  limit?: number;
  onSeeAll?: () => void;
}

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
  const last = parts.length > 1 ? parts[parts.length - 1][0] ?? '' : '';
  return `${first}${last}`.toUpperCase() || 'C';
}

/** Green-to-red pill colour for a 1–5 rating, as on the restaurant header. */
function ratingTone(rating: number): string {
  if (rating >= 4) return colors.zGreen;
  if (rating >= 3) return '#59a72c';
  if (rating >= 2) return '#e8a10a';
  return colors.danger;
}

export function ReviewCard({ review }: { review: OutletReview }) {
  const images = (review.images ?? []).filter((src) => typeof src === 'string' && src.length > 0);
  return (
    <View style={styles.card} testID={`review-${review.id}`}>
      <View style={styles.cardHead}>
        <View style={styles.avatar}>
          <Text style={styles.avatarText}>{reviewerInitials(review)}</Text>
        </View>
        <View style={styles.flex}>
          <Text style={styles.name} numberOfLines={1}>
            {review.reviewer_name}
          </Text>
          <Text style={styles.date}>{reviewDate(review.created_at)}</Text>
        </View>
        <View
          style={[styles.ratingPill, { backgroundColor: bg(ratingTone(review.rating)) }]}
          accessibilityLabel={`${review.rating} out of 5 stars`}
        >
          <Text style={styles.ratingPillText}>{Number(review.rating).toFixed(0)}</Text>
          <Star size={10} color={fg('#fff')} fill="#fff" strokeWidth={0} />
        </View>
      </View>
      {review.comment ? <Text style={styles.comment}>{review.comment}</Text> : null}
      {images.length > 0 && (
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.photos}>
          {images.map((src, i) => (
            <ProductImage key={`${src}-${i}`} src={src} style={styles.photo} rounded={false} />
          ))}
        </ScrollView>
      )}
    </View>
  );
}

/** Average, total and the 5★…1★ bars. */
export function RatingBreakdown({ summary, accent = colors.zGreen }: { summary: ReviewSummary; accent?: string }) {
  const total = Math.max(1, summary.count);
  return (
    <View style={styles.breakdown}>
      <View style={styles.breakdownScore}>
        <Text style={styles.scoreValue}>{summary.average != null ? summary.average.toFixed(1) : '–'}</Text>
        <View style={styles.scoreStars}>
          {[1, 2, 3, 4, 5].map((n) => (
            <Star
              key={n}
              size={12}
              color={fg(n <= Math.round(summary.average ?? 0) ? accent : colors.neutral[200])}
              fill={n <= Math.round(summary.average ?? 0) ? accent : 'transparent'}
            />
          ))}
        </View>
        <Text style={styles.scoreCount}>
          {summary.count} review{summary.count === 1 ? '' : 's'}
        </Text>
      </View>
      <View style={styles.flex}>
        {[5, 4, 3, 2, 1].map((star) => {
          const n = summary.distribution?.[String(star)] ?? 0;
          return (
            <View key={star} style={styles.barRow} accessibilityLabel={`${star} star: ${n}`}>
              <Text style={styles.barLabel}>{star}★</Text>
              <View style={styles.barTrack}>
                <View style={[styles.barFill, { width: `${Math.round((n / total) * 100)}%`, backgroundColor: bg(ratingTone(star)) }]} />
              </View>
              <Text style={styles.barCount}>{n}</Text>
            </View>
          );
        })}
      </View>
    </View>
  );
}

/** "Every review is from a customer who ordered here …" */
export function ReviewsTrustNote() {
  return (
    <View style={styles.trust}>
      <ShieldCheck size={14} color={fg(colors.neutral[500])} />
      <Text style={styles.trustText}>
        All reviews are from customers who ordered here. Restaurants cannot edit or remove them.
      </Text>
    </View>
  );
}

/**
 * Customer reviews for a restaurant or grocery store.
 *
 * Preview mode (`limit`) is the restaurant page's "Ratings & reviews" block:
 * the latest few reviews and a "See all reviews" link; with no reviews yet it
 * says so. The full mode lists every review page by page and renders nothing
 * when the outlet has none or the endpoint is unavailable.
 */
export function OutletReviews(props: OutletReviewsProps) {
  return props.limit ? <ReviewsPreview {...props} limit={props.limit} /> : <ReviewsFullList {...props} />;
}

function ReviewsPreview({ kind, outletId, accent = '#f59e0b', limit, onSeeAll }: OutletReviewsProps & { limit: number }) {
  const query = useQuery({
    queryKey: ['outlet-reviews-preview', kind, outletId, limit],
    queryFn: () => repositories.reviews.forOutlet(kind, outletId, 1, limit),
    enabled: Number.isFinite(outletId) && outletId > 0,
    retry: false,
    staleTime: 60 * 1000,
  });

  if (query.isError) return null;

  const reviews = query.data?.page.data ?? [];
  const summary = query.data?.summary ?? null;
  const total = summary?.count ?? query.data?.page.total ?? reviews.length;

  return (
    <View style={styles.section} testID="ratings-and-reviews">
      <View style={styles.headRow}>
        <Text style={styles.title} accessibilityRole="header">
          Ratings & reviews
        </Text>
        {summary?.average != null && (
          <View style={styles.avgPill}>
            <Star size={13} color={fg('#fff')} fill="#fff" />
            <Text style={styles.avgText}>
              {summary.average.toFixed(1)} · {summary.count}
            </Text>
          </View>
        )}
      </View>

      {query.isLoading ? (
        <ActivityIndicator color={fg(accent)} />
      ) : reviews.length === 0 ? (
        <Text style={styles.empty}>No reviews yet. Reviews from customers who order here will show up here.</Text>
      ) : (
        <>
          {reviews.map((r) => (
            <ReviewCard key={r.id} review={r} />
          ))}
          {onSeeAll && (
            <Pressable
              onPress={onSeeAll}
              style={styles.seeAll}
              accessibilityRole="button"
              accessibilityLabel={`See all ${total} reviews`}
            >
              <Text style={[styles.seeAllText, { color: fg(accent) }]}>See all reviews</Text>
              <ChevronRight size={16} color={fg(accent)} />
            </Pressable>
          )}
        </>
      )}

      <ReviewsTrustNote />
    </View>
  );
}

function ReviewsFullList({ kind, outletId, accent = '#f59e0b' }: OutletReviewsProps) {
  const query = useInfiniteQuery({
    queryKey: ['outlet-reviews', kind, outletId],
    queryFn: ({ pageParam }) => repositories.reviews.forOutlet(kind, outletId, pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) =>
      last.page.current_page < last.page.last_page ? last.page.current_page + 1 : undefined,
    enabled: Number.isFinite(outletId) && outletId > 0,
    retry: false,
    staleTime: 60 * 1000,
  });

  const first = query.data?.pages[0];
  const reviews = query.data?.pages.flatMap((p) => p.page.data ?? []) ?? [];
  const summary = first?.summary ?? null;

  if (query.isError || (!query.isLoading && reviews.length === 0)) return null;

  return (
    <View style={styles.section}>
      <View style={styles.headRow}>
        <Text style={styles.title}>Ratings & reviews</Text>
        {summary?.average != null && (
          <View style={styles.avgPill}>
            <Star size={13} color={fg('#fff')} fill="#fff" />
            <Text style={styles.avgText}>
              {summary.average.toFixed(1)} · {summary.count}
            </Text>
          </View>
        )}
      </View>

      {query.isLoading && <ActivityIndicator color={fg(accent)} />}

      {reviews.map((r) => (
        <ReviewCard key={r.id} review={r} />
      ))}

      {query.hasNextPage && (
        <Pressable onPress={() => void query.fetchNextPage()} disabled={query.isFetchingNextPage} style={styles.more}>
          <Text style={[styles.moreText, { color: fg(accent) }]}>
            {query.isFetchingNextPage ? 'Loading…' : 'Show more reviews'}
          </Text>
        </Pressable>
      )}
    </View>
  );
}

const styles = themedStyles({
  flex: { flex: 1, minWidth: 0 },
  section: { gap: 10 },
  headRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  title: { fontFamily: 'Outfit_800ExtraBold', fontSize: 18, color: colors.ink[900] },
  avgPill: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    backgroundColor: '#0a9e74',
    borderRadius: 999,
    paddingHorizontal: 10,
    paddingVertical: 4,
  },
  avgText: { color: '#fff', fontSize: 12, fontWeight: '800' },
  empty: { fontSize: 13, color: colors.neutral[500], lineHeight: 18 },
  card: {
    backgroundColor: '#fff',
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    padding: 12,
    gap: 8,
  },
  cardHead: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  avatar: {
    width: 36,
    height: 36,
    borderRadius: 18,
    backgroundColor: colors.food[50],
    alignItems: 'center',
    justifyContent: 'center',
  },
  avatarText: { fontFamily: 'Outfit_700Bold', fontSize: 13, color: colors.food[700] },
  name: { fontFamily: 'Outfit_600SemiBold', fontSize: 14, color: colors.ink[900] },
  date: { fontFamily: 'Outfit_400Regular', fontSize: 12, color: colors.neutral[400] },
  ratingPill: { flexDirection: 'row', alignItems: 'center', gap: 3, borderRadius: 6, paddingHorizontal: 7, paddingVertical: 3 },
  ratingPillText: { fontFamily: 'Outfit_700Bold', fontSize: 12, color: '#fff' },
  comment: { fontFamily: 'Outfit_400Regular', fontSize: 14, color: colors.neutral[700], lineHeight: 20 },
  photos: { gap: 8 },
  photo: { width: 84, height: 84, borderRadius: 12 },
  seeAll: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 4,
    paddingVertical: 12,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.neutral[200],
  },
  seeAllText: { fontFamily: 'Outfit_700Bold', fontSize: 14 },
  trust: { flexDirection: 'row', alignItems: 'flex-start', gap: 6, paddingTop: 2 },
  trustText: { flex: 1, fontFamily: 'Outfit_400Regular', fontSize: 12, lineHeight: 16, color: colors.neutral[500] },
  more: { alignItems: 'center', paddingVertical: 8 },
  moreText: { fontSize: 13, fontWeight: '700' },
  breakdown: { flexDirection: 'row', gap: 16, alignItems: 'center' },
  breakdownScore: { alignItems: 'center', width: 92, gap: 4 },
  scoreValue: { fontFamily: 'Outfit_800ExtraBold', fontSize: 34, color: colors.ink[900] },
  scoreStars: { flexDirection: 'row', gap: 2 },
  scoreCount: { fontFamily: 'Outfit_500Medium', fontSize: 12, color: colors.neutral[500] },
  barRow: { flexDirection: 'row', alignItems: 'center', gap: 8, paddingVertical: 2 },
  barLabel: { width: 24, fontFamily: 'Outfit_600SemiBold', fontSize: 12, color: colors.ink[700] },
  barTrack: { flex: 1, height: 6, borderRadius: 3, backgroundColor: colors.ink[100], overflow: 'hidden' },
  barFill: { height: '100%', borderRadius: 3 },
  barCount: { width: 28, textAlign: 'right', fontFamily: 'Outfit_500Medium', fontSize: 12, color: colors.neutral[500] },
});
