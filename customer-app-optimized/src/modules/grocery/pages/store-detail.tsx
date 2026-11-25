import { useEffect, useState } from 'react';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { useLocalSearchParams } from 'expo-router';
import { ActivityIndicator, Pressable, Text, TextInput, View } from 'react-native';
import { Search, X } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import { OutletReviews } from '@/shared/components/OutletReviews';
import { useAppStore } from '@/shared/stores/appStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import { coordsKey } from '@/shared/utils/geo';
import { GroceryServiceabilityNotice } from '@/shared/components/GroceryServiceabilityNotice';
import { ProductGridCard, ViewCartBar } from '@/shared/components/cards';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { EmptyState, Loader, RatingStars } from '@/shared/components/ui/primitives';
import { colors } from '@/modules/grocery/styles/theme';
import { useTrackAiView } from '@/features/ai';
import { fg, themedStyles } from '@/shared/theme/adapt';

const PRODUCTS_PER_PAGE = 20;

export default function StoreScreen() {
  const params = useLocalSearchParams<{ id: string }>();
  const storeId = Number(params.id);
  useTrackAiView('store', storeId, { vertical: 'grocery' });

  // The store and its catalogue are resolved against the current delivery
  // address: the key includes the coordinates, so changing the address
  // refetches instead of flashing the previous address's store.
  const location = useAppStore((st) => st.location);
  const openLocationSelector = useAppStore((st) => st.openLocationSelector);
  const origin = location ?? DEFAULT_LOCATION;
  const coords = { latitude: origin.latitude, longitude: origin.longitude };

  const store = useQuery({
    queryKey: ['store', storeId, coordsKey(origin)],
    queryFn: () => repositories.grocery.getStore(storeId, coords),
    enabled: Number.isFinite(storeId),
  });

  // In-store search: the typed text is debounced before it reaches the
  // store-scoped catalogue endpoint, which searches name + description.
  const [searchText, setSearchText] = useState('');
  const [search, setSearch] = useState('');
  useEffect(() => {
    const handle = setTimeout(() => setSearch(searchText.trim()), 300);
    return () => clearTimeout(handle);
  }, [searchText]);

  // The full catalogue, page by page: every product of the store is reachable
  // through "Load more", never only the first page.
  const products = useInfiniteQuery({
    queryKey: ['store-products', storeId, search, coordsKey(origin)],
    queryFn: ({ pageParam }) =>
      repositories.grocery.getProducts(storeId, {
        ...coords,
        search: search || undefined,
        page: pageParam,
        per_page: PRODUCTS_PER_PAGE,
      }),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.current_page < last.last_page ? last.current_page + 1 : undefined),
    enabled: Number.isFinite(storeId),
  });
  const productList = (products.data?.pages ?? []).flatMap((page) => page.data.filter((p) => p.store_id === storeId));
  const productTotal = products.data?.pages[0]?.total ?? 0;

  // `store` is null when the backend says this location cannot reach it — the
  // unavailable state takes over instead of a "Store not found" dead end.
  const serviceability = store.data?.serviceability ?? null;
  const unavailable = !store.isLoading && serviceability?.is_serviceable === false;
  const s = store.data?.store ?? null;

  return (
    <Screen
      header={<AppHeader variant="dark" title={s?.name ?? 'Store'} />}
      bottomBar={<ViewCartBar type="grocery" />}
    >
      <View style={styles.wrap}>
        {store.isLoading && (
          <View style={styles.loaderBox}>
            <Loader label="Loading store…" />
          </View>
        )}

        {store.isError && <EmptyState title="Store not found" message="This store may have been removed." />}

        {unavailable && <GroceryServiceabilityNotice serviceability={serviceability} />}

        {/* The endpoint answered with no store: this delivery address cannot
            reach it (same wording the backend returns). It is a location
            problem, so it offers the same way out as the unavailable state — an
            id that does not exist at all is a 404 and keeps the error branch. */}
        {!store.isLoading && !store.isError && !unavailable && !s && (
          <EmptyState
            title="Store not available at this location"
            message="This store doesn't deliver to your current delivery address. Try another delivery address to see stores available near you."
            actionLabel="Change location"
            onAction={openLocationSelector}
          />
        )}

        {s && (
          <>
            <View style={styles.card}>
              <View style={styles.coverWrap}>
                <ProductImage src={s.cover_image ?? s.logo} style={styles.cover} rounded={false} />
              </View>
              <View style={styles.body}>
                <Text style={styles.name}>{s.name}</Text>
                {s.address ? <Text style={styles.address}>{s.address}</Text> : null}
                <View style={styles.ratingRow}>
                  <RatingStars rating={s.rating} count={s.rating_count} color={fg(colors.success)} />
                </View>
              </View>
            </View>

            <View style={styles.products}>
              <View style={styles.productsHead}>
                <Text style={styles.productsTitle}>Products</Text>
                {products.data ? (
                  <Text style={styles.productsCount}>
                    {productTotal} item{productTotal === 1 ? '' : 's'}
                  </Text>
                ) : null}
              </View>

              <View style={styles.searchWrap}>
                <Search size={16} color={fg(colors.neutral[400])} />
                <TextInput
                  value={searchText}
                  onChangeText={setSearchText}
                  placeholder={`Search in ${s.name}…`}
                  placeholderTextColor={fg(colors.neutral[400])}
                  style={styles.searchInput}
                  autoCapitalize="none"
                  autoCorrect={false}
                  returnKeyType="search"
                  accessibilityLabel="Search products in this store"
                />
                {searchText.length > 0 && (
                  <Pressable onPress={() => setSearchText('')} hitSlop={8} accessibilityLabel="Clear search">
                    <X size={16} color={fg(colors.neutral[400])} />
                  </Pressable>
                )}
              </View>

              {products.isLoading && <Loader label="Loading products…" />}

              {products.isError && (
                <EmptyState
                  title="Couldn't load products"
                  message="Something went wrong while fetching this store's products."
                  actionLabel="Retry"
                  onAction={() => products.refetch()}
                />
              )}

              {!products.isLoading && !products.isError && productList.length === 0 && (
                <EmptyState
                  title={search ? 'No matching products' : 'No products yet'}
                  message={search ? `Nothing in this store matches “${search}”.` : 'This store has not listed any products yet.'}
                />
              )}

              {productList.length > 0 && (
                <View style={styles.grid}>
                  {productList.map((p) => (
                    <View key={p.id} style={styles.gridCell}>
                      <ProductGridCard product={p} type="grocery" />
                    </View>
                  ))}
                </View>
              )}

              {products.hasNextPage && (
                <Pressable
                  onPress={() => products.fetchNextPage()}
                  disabled={products.isFetchingNextPage}
                  style={({ pressed }) => [styles.moreBtn, pressed && { opacity: 0.8 }]}
                  accessibilityRole="button"
                >
                  {products.isFetchingNextPage ? (
                    <ActivityIndicator size="small" color={fg(colors.success)} />
                  ) : (
                    <Text style={styles.moreText}>
                      Load more products ({productList.length} of {productTotal})
                    </Text>
                  )}
                </Pressable>
              )}
            </View>

            <OutletReviews kind="store" outletId={storeId} accent={colors.success} />
          </>
        )}
      </View>
    </Screen>
  );
}

const styles = themedStyles({
  wrap: {
    padding: 16,
    gap: 20,
  },
  loaderBox: {
    height: 200,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.neutral[100],
    borderRadius: 24,
  },
  card: {
    backgroundColor: '#fff',
    borderRadius: 24,
    overflow: 'hidden',
    borderWidth: 1,
    borderColor: colors.neutral[200],
  },
  coverWrap: {
    height: 160,
  },
  cover: {
    width: '100%',
    height: '100%',
  },
  body: {
    padding: 16,
  },
  name: {
    fontSize: 20,
    fontWeight: '800',
    color: colors.ink[900],
  },
  address: {
    fontSize: 14,
    color: colors.neutral[500],
    marginTop: 4,
  },
  ratingRow: {
    marginTop: 8,
  },
  products: {
    gap: 12,
  },
  productsTitle: {
    fontSize: 16,
    fontWeight: '700',
    color: colors.ink[900],
  },
  productsHead: {
    flexDirection: 'row',
    alignItems: 'baseline',
    justifyContent: 'space-between',
  },
  productsCount: {
    fontSize: 12,
    color: colors.neutral[500],
  },
  searchWrap: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: '#fff',
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    paddingHorizontal: 12,
    height: 44,
  },
  searchInput: {
    flex: 1,
    fontSize: 14,
    color: colors.ink[900],
    paddingVertical: 0,
  },
  moreBtn: {
    alignItems: 'center',
    justifyContent: 'center',
    height: 44,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: colors.success,
    backgroundColor: '#fff',
  },
  moreText: {
    fontSize: 14,
    fontWeight: '700',
    color: colors.success,
  },
  grid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 12,
  },
  gridCell: {
    width: '48.5%',
  },
});