import { useMemo } from 'react';
import { useInfiniteQuery } from '@tanstack/react-query';
import { useRouter } from 'expo-router';
import { FlatList, Pressable, RefreshControl, Text, View } from 'react-native';
import { Bookmark } from 'lucide-react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { Loader } from '@/shared/components/ui/primitives';
import { FeaturedRestaurantCard } from '@/modules/food/components/restaurant/FeaturedRestaurantCard';
import { repositories } from '@/shared/repositories';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useFavouritesStore } from '@/shared/stores/favouritesStore';
import { colors } from '@/shared/theme';
import type { Paginated } from '@/shared/types/api';
import type { Restaurant } from '@/shared/types/catalog';
import { fg, themedStyles } from '@/shared/theme/adapt';

const GUEST_PAGE = 10;

/**
 * Profile → Saved restaurants: every restaurant the customer bookmarked on a
 * listing card or a restaurant page, most recently saved first.
 *
 * Signed in, the list comes from the account (after this device's bookmarks
 * are merged into it); as a guest the device's own bookmarks are loaded one by
 * one. Un-bookmarking a card removes it from the list straight away.
 */
export default function SavedRestaurantsScreen() {
  const router = useRouter();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const savedIds = useFavouritesStore((s) => s.restaurantIds);
  const syncFromServer = useFavouritesStore((s) => s.syncFromServer);

  const query = useInfiniteQuery({
    queryKey: ['favourite-restaurants', isAuthenticated],
    initialPageParam: 1,
    queryFn: async ({ pageParam }): Promise<Paginated<Restaurant>> => {
      if (isAuthenticated) {
        if (pageParam === 1) await syncFromServer().catch(() => undefined);
        return repositories.favourites.listRestaurants(pageParam);
      }
      // Guest: the bookmarks only live on this device.
      const ids = useFavouritesStore.getState().restaurantIds;
      const slice = ids.slice((pageParam - 1) * GUEST_PAGE, pageParam * GUEST_PAGE);
      const loaded = await Promise.allSettled(slice.map((id) => repositories.food.getRestaurant(id)));
      const data = loaded.flatMap((r) => (r.status === 'fulfilled' && r.value ? [r.value] : []));
      return {
        data,
        current_page: pageParam,
        last_page: Math.max(1, Math.ceil(ids.length / GUEST_PAGE)),
        per_page: GUEST_PAGE,
        total: ids.length,
      } as Paginated<Restaurant>;
    },
    getNextPageParam: (last) => (last && last.current_page < last.last_page ? last.current_page + 1 : undefined),
  });

  const restaurants = useMemo(() => {
    const seen = new Set<number>();
    return (query.data?.pages ?? [])
      .flatMap((p) => p?.data ?? [])
      .filter((r) => savedIds.includes(r.id) && !seen.has(r.id) && seen.add(r.id));
  }, [query.data, savedIds]);

  return (
    <Screen header={<AppHeader variant="dark" title="Saved restaurants" />} bottomNav={false} scroll={false}>
      {query.isLoading ? (
        <Loader label="Loading saved restaurants…" />
      ) : query.isError ? (
        <View style={styles.empty}>
          <Text style={styles.emptyTitle}>Couldn&apos;t load your saved restaurants</Text>
          <Pressable style={styles.action} onPress={() => query.refetch()} accessibilityRole="button">
            <Text style={styles.actionText}>Try again</Text>
          </Pressable>
        </View>
      ) : (
        <FlatList
          data={restaurants}
          keyExtractor={(r) => String(r.id)}
          renderItem={({ item }) => <FeaturedRestaurantCard restaurant={item} />}
          contentContainerStyle={styles.list}
          onEndReached={() => {
            if (query.hasNextPage && !query.isFetchingNextPage) void query.fetchNextPage();
          }}
          onEndReachedThreshold={0.4}
          refreshControl={<RefreshControl refreshing={query.isRefetching} onRefresh={() => query.refetch()} />}
          ListFooterComponent={query.isFetchingNextPage ? <Loader label="Loading…" /> : null}
          ListEmptyComponent={
            <View style={styles.empty}>
              <Bookmark size={36} color={fg(colors.neutral[300])} />
              <Text style={styles.emptyTitle}>No saved restaurants yet</Text>
              <Text style={styles.emptyDesc}>
                Tap the bookmark on a restaurant to save it. Your saved restaurants will show up here.
              </Text>
              <Pressable style={styles.action} onPress={() => router.push('/food' as never)} accessibilityRole="button">
                <Text style={styles.actionText}>Browse restaurants</Text>
              </Pressable>
            </View>
          }
        />
      )}
    </Screen>
  );
}

const styles = themedStyles({
  list: { padding: 16, paddingBottom: 40, gap: 16, flexGrow: 1 },
  empty: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 32, gap: 8 },
  emptyTitle: { fontSize: 16, fontWeight: '800', color: colors.ink[900], textAlign: 'center' },
  emptyDesc: { fontSize: 13, textAlign: 'center', color: colors.neutral[500] },
  action: { marginTop: 8, borderRadius: 999, backgroundColor: colors.ink[900], paddingHorizontal: 24, paddingVertical: 10 },
  actionText: { color: '#fff', fontWeight: '800' },
});
