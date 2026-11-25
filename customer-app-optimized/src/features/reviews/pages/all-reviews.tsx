import { useInfiniteQuery } from '@tanstack/react-query';
import { useLocalSearchParams } from 'expo-router';
import { FlatList, Pressable, RefreshControl, Text, View } from 'react-native';
import { MessageSquareText } from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { Loader } from '@/shared/components/ui/primitives';
import { RatingBreakdown, ReviewCard, ReviewsTrustNote } from '@/shared/components/OutletReviews';
import { repositories } from '@/shared/repositories';
import { colors } from '@/shared/theme';
import { fg, themedStyles } from '@/shared/theme/adapt';

/**
 * Every customer review of a restaurant (or store), newest first, with the
 * rating breakdown on top and the next page loading as the list scrolls.
 * Route: `/reviews/{restaurant|store}/{id}?name=…`.
 */
export default function AllReviewsScreen() {
  const params = useLocalSearchParams<{ kind: string; id: string; name?: string }>();
  const kind = params.kind === 'store' ? 'store' : 'restaurant';
  const outletId = Number(params.id);
  const title = params.name ? `${params.name} reviews` : 'Ratings & reviews';

  const query = useInfiniteQuery({
    queryKey: ['outlet-reviews', kind, outletId],
    queryFn: ({ pageParam }) => repositories.reviews.forOutlet(kind, outletId, pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) =>
      last.page.current_page < last.page.last_page ? last.page.current_page + 1 : undefined,
    enabled: Number.isFinite(outletId) && outletId > 0,
    staleTime: 60 * 1000,
  });

  const summary = query.data?.pages[0]?.summary ?? null;
  const reviews = query.data?.pages.flatMap((p) => p.page.data ?? []) ?? [];

  return (
    <Screen header={<AppHeader variant="dark" title={title} />} bottomNav={false} scroll={false}>
      {query.isLoading ? (
        <Loader label="Loading reviews…" />
      ) : query.isError ? (
        <View style={styles.empty}>
          <Text style={styles.emptyTitle}>Couldn&apos;t load the reviews</Text>
          <Pressable style={styles.retry} onPress={() => query.refetch()} accessibilityRole="button">
            <Text style={styles.retryText}>Try again</Text>
          </Pressable>
        </View>
      ) : (
        <FlatList
          data={reviews}
          keyExtractor={(r) => String(r.id)}
          renderItem={({ item }) => <ReviewCard review={item} />}
          contentContainerStyle={styles.list}
          ListHeaderComponent={
            <View style={styles.header}>
              {summary && summary.count > 0 && <RatingBreakdown summary={summary} accent={colors.food[600]} />}
              <ReviewsTrustNote />
            </View>
          }
          onEndReached={() => {
            if (query.hasNextPage && !query.isFetchingNextPage) void query.fetchNextPage();
          }}
          onEndReachedThreshold={0.4}
          refreshControl={<RefreshControl refreshing={query.isRefetching} onRefresh={() => query.refetch()} />}
          ListFooterComponent={query.isFetchingNextPage ? <Loader label="Loading…" /> : null}
          ListEmptyComponent={
            <View style={styles.empty}>
              <MessageSquareText size={36} color={fg(colors.neutral[300])} />
              <Text style={styles.emptyTitle}>No reviews yet</Text>
              <Text style={styles.emptyDesc}>Reviews from customers who order here will show up here.</Text>
            </View>
          }
        />
      )}
    </Screen>
  );
}

const styles = themedStyles({
  list: { padding: 16, paddingBottom: 40, gap: 12, flexGrow: 1 },
  header: { gap: 12, paddingBottom: 4 },
  empty: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 32, gap: 8 },
  emptyTitle: { fontSize: 16, fontWeight: '800', color: colors.ink[900] },
  emptyDesc: { fontSize: 13, textAlign: 'center', color: colors.neutral[500] },
  retry: { marginTop: 8, borderRadius: 999, backgroundColor: colors.ink[900], paddingHorizontal: 24, paddingVertical: 10 },
  retryText: { color: '#fff', fontWeight: '800' },
});
