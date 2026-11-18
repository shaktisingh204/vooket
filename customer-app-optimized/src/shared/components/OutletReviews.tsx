import { useInfiniteQuery } from '@tanstack/react-query';
import { ActivityIndicator, Pressable, StyleSheet, Text, View } from 'react-native';
import { Star } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import { colors } from '@/shared/theme';

interface OutletReviewsProps {
  kind: 'restaurant' | 'store';
  outletId: number;
  /** Accent for stars / links (food red, grocery green, …). */
  accent?: string;
}

function timeAgo(iso: string | null): string {
  if (!iso) return '';
  const diff = Date.now() - new Date(iso).getTime();
  const days = Math.floor(diff / 86_400_000);
  if (days < 1) return 'Today';
  if (days < 30) return `${days}d ago`;
  const months = Math.floor(days / 30);
  return months < 12 ? `${months}mo ago` : `${Math.floor(months / 12)}y ago`;
}

/**
 * Customer reviews for a restaurant or grocery store. Renders nothing when the
 * outlet has no reviews or the reviews endpoint is unavailable, so the detail
 * screen never shows a broken section.
 */
export function OutletReviews({ kind, outletId, accent = '#f59e0b' }: OutletReviewsProps) {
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
            <Star size={13} color="#fff" fill="#fff" />
            <Text style={styles.avgText}>
              {summary.average.toFixed(1)} · {summary.count}
            </Text>
          </View>
        )}
      </View>

      {query.isLoading && <ActivityIndicator color={accent} />}

      {reviews.map((r) => (
        <View key={r.id} style={styles.card}>
          <View style={styles.cardHead}>
            <Text style={styles.name}>{r.reviewer_name}</Text>
            <Text style={styles.date}>{timeAgo(r.created_at)}</Text>
          </View>
          <View style={styles.stars} accessibilityLabel={`${r.rating} out of 5 stars`}>
            {[1, 2, 3, 4, 5].map((n) => (
              <Star
                key={n}
                size={13}
                color={n <= Math.round(r.rating) ? accent : colors.neutral[200]}
                fill={n <= Math.round(r.rating) ? accent : 'transparent'}
              />
            ))}
          </View>
          {r.comment ? <Text style={styles.comment}>{r.comment}</Text> : null}
        </View>
      ))}

      {query.hasNextPage && (
        <Pressable onPress={() => void query.fetchNextPage()} disabled={query.isFetchingNextPage} style={styles.more}>
          <Text style={[styles.moreText, { color: accent }]}>
            {query.isFetchingNextPage ? 'Loading…' : 'Show more reviews'}
          </Text>
        </Pressable>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  section: { gap: 10 },
  headRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  title: { fontSize: 16, fontWeight: '800', color: colors.ink[900] },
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
  card: {
    backgroundColor: '#fff',
    borderRadius: 16,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    padding: 12,
    gap: 6,
  },
  cardHead: { flexDirection: 'row', justifyContent: 'space-between' },
  name: { fontSize: 13, fontWeight: '700', color: colors.ink[900] },
  date: { fontSize: 11, color: colors.neutral[400] },
  stars: { flexDirection: 'row', gap: 2 },
  comment: { fontSize: 13, color: colors.neutral[700], lineHeight: 18 },
  more: { alignItems: 'center', paddingVertical: 8 },
  moreText: { fontSize: 13, fontWeight: '700' },
});
