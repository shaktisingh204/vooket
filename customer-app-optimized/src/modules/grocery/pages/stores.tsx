import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useRouter } from 'expo-router';
import { Pressable, Text, TextInput, View } from 'react-native';
import { Check, Search, Store as StoreIcon, X } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import { useAppStore } from '@/shared/stores/appStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { EmptyState, Loader, RatingStars } from '@/shared/components/ui/primitives';
import { GroceryServiceabilityNotice } from '@/shared/components/GroceryServiceabilityNotice';
import { TimeBandBanner, type TimeBandBannerPayload } from '@/shared/components/TimeBandBanner';
import { formatCurrency, ratingLabel } from '@/shared/utils/utils';
import { canDeliverToCustomer, formatDistanceKm, serverOutletDistanceKm } from '@/shared/utils/geo';
import { toast } from '@/shared/stores/toastStore';
import { colors, withAlpha } from '@/modules/grocery/styles/theme';
import { useActiveGroceryStore } from '@/modules/grocery/hooks/useActiveGroceryStore';
import { usePreferredGroceryStore } from '@/modules/grocery/store/preferredStore';
import type { Store } from '@/shared/types/catalog';
import { fg, themedStyles } from '@/shared/theme/adapt';

export default function StoresScreen() {
  const [search, setSearch] = useState('');
  const router = useRouter();
  // Same effective location as the grocery home (saved address, else the app
  // default), so the list always contains the store the home is shopping from.
  const location = useAppStore((s) => s.location) ?? DEFAULT_LOCATION;

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['stores', search, location.latitude, location.longitude],
    queryFn: () =>
      repositories.grocery.getStores({
        search: search || undefined,
        latitude: location.latitude,
        longitude: location.longitude,
        // Same page size as the active-store resolver, so every store counted
        // in the home's "Switch (N)" is listed here.
        per_page: 50,
      }),
  });

  const list = data?.data ?? [];

  // "Switch store": the grocery home shops from one store at a time. Any open,
  // deliverable store listed here can become that store; "Use nearest" clears
  // the choice and goes back to automatic nearest-store selection.
  const { activeStoreId, isPreferredStore } = useActiveGroceryStore();
  const setPreferredStore = usePreferredGroceryStore((st) => st.setStoreId);
  const canShopAt = (store: Store) => store.is_open && canDeliverToCustomer(store);
  const shopHere = (store: Store) => {
    setPreferredStore(store.id);
    toast(`Now shopping from ${store.name}`);
    // Back to the grocery home already in the stack (pushed only if absent).
    router.dismissTo('/grocery' as never);
  };
  const resetToNearest = () => {
    setPreferredStore(null);
    toast('Shopping from the nearest store');
    router.dismissTo('/grocery' as never);
  };

  // Backend verdict for this address: an unserviceable location renders the
  // unavailable state instead of an empty (or worse, unfiltered) store grid.
  const serviceability = data?.serviceability ?? null;
  const notServiceable = serviceability?.is_serviceable === false;

  return (
    <Screen header={<AppHeader variant="dark" title="Stores" />}>
      <View style={styles.wrap}>
        <View style={styles.titleRow}>
          <View style={{ flex: 1 }}>
            <Text style={styles.title}>Stores</Text>
            <Text style={styles.subtitle}>Pick the store you want to shop from.</Text>
          </View>
          {isPreferredStore && (
            <Pressable onPress={resetToNearest} style={styles.nearestBtn} accessibilityRole="button">
              <Text style={styles.nearestText}>Use nearest</Text>
            </Pressable>
          )}
        </View>

        <View style={styles.searchWrap}>
          <Search size={16} color={fg(colors.neutral[400])} />
          <TextInput
            value={search}
            onChangeText={setSearch}
            placeholder="Search stores…"
            placeholderTextColor={fg(colors.neutral[400])}
            style={styles.searchInput}
            autoCapitalize="none"
            autoCorrect={false}
          />
          {search.length > 0 && (
            <Pressable onPress={() => setSearch('')} hitSlop={8}>
              <X size={16} color={fg(colors.neutral[400])} />
            </Pressable>
          )}
        </View>

        {isLoading && <Loader label="Loading stores…" />}

        {isError && (
          <EmptyState
            title="Couldn't load stores"
            message="Something went wrong while fetching stores."
            actionLabel="Retry"
            onAction={() => refetch()}
          />
        )}

        {!isLoading && !isError && notServiceable && <GroceryServiceabilityNotice serviceability={serviceability} />}

        {!isLoading && !isError && !notServiceable && (
          <TimeBandBanner
            timeBand={(serviceability as { time_band?: TimeBandBannerPayload | null } | null)?.time_band ?? null}
          />
        )}

        {!isLoading && !isError && !notServiceable && list.length === 0 && (
          <EmptyState
            title="No stores found"
            message={search ? `No matches for “${search}”.` : 'No grocery stores in this area yet.'}
          />
        )}

        {!isLoading && !isError && !notServiceable && list.length > 0 && (
          <View style={styles.grid}>
            {list.map((store) => {
              const current = store.id === activeStoreId;
              // §7.3: server-computed distance for the requested location.
              const distance = formatDistanceKm(serverOutletDistanceKm(store));
              return (
                <Pressable
                  key={store.id}
                  onPress={() => router.push(`/store/${store.id}` as never)}
                  style={({ pressed }) => [styles.storeCard, pressed && { opacity: 0.94 }]}
                >
                  <View style={styles.coverWrap}>
                    <ProductImage src={store.cover_image ?? store.logo} style={styles.cover} rounded={false} />
                  </View>
                  <View style={styles.storeBody}>
                    <View style={styles.storeNameRow}>
                      <StoreIcon size={16} color={fg(colors.success)} />
                      <Text style={styles.storeName} numberOfLines={1}>
                        {store.name}
                      </Text>
                    </View>
                    <View style={styles.ratingRow}>
                      <RatingStars rating={store.rating} count={store.rating_count} />
                      <Text style={styles.ratingCount}>
                        {ratingLabel(store.rating)}
                        {store.rating_count ? ` (${store.rating_count})` : ''}
                      </Text>
                    </View>
                    <Text style={styles.storeMeta}>
                      {distance ? `${distance} away · ` : ''}
                      {store.supports_instant_delivery ? 'Instant delivery · ' : ''}
                      {store.delivery_fee ? `Delivery ${formatCurrency(store.delivery_fee)}` : 'Free delivery'}
                    </Text>
                    <View style={styles.shopRow}>
                      {current ? (
                        <View style={styles.currentBadge}>
                          <Check size={13} color={fg(colors.success)} />
                          <Text style={styles.currentText}>Shopping here</Text>
                        </View>
                      ) : canShopAt(store) ? (
                        <Pressable
                          onPress={() => shopHere(store)}
                          style={({ pressed }) => [styles.shopBtn, pressed && { opacity: 0.85 }]}
                          accessibilityRole="button"
                          accessibilityLabel={`Shop from ${store.name}`}
                        >
                          <Text style={styles.shopBtnText}>Shop here</Text>
                        </Pressable>
                      ) : (
                        <Text style={styles.unavailableText}>{store.is_open ? 'Pickup only' : 'Closed now'}</Text>
                      )}
                    </View>
                  </View>
                </Pressable>
              );
            })}
          </View>
        )}
      </View>
    </Screen>
  );
}

const styles = themedStyles({
  wrap: {
    padding: 16,
    gap: 14,
  },
  titleRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
  },
  nearestBtn: {
    paddingHorizontal: 12,
    height: 34,
    borderRadius: 999,
    borderWidth: 1,
    borderColor: colors.success,
    alignItems: 'center',
    justifyContent: 'center',
  },
  nearestText: {
    fontSize: 13,
    fontWeight: '700',
    color: colors.success,
  },
  shopRow: {
    marginTop: 10,
    flexDirection: 'row',
    alignItems: 'center',
  },
  shopBtn: {
    paddingHorizontal: 16,
    height: 34,
    borderRadius: 999,
    backgroundColor: colors.success,
    alignItems: 'center',
    justifyContent: 'center',
  },
  shopBtnText: {
    fontSize: 13,
    fontWeight: '800',
    color: '#fff',
  },
  currentBadge: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    paddingHorizontal: 10,
    height: 28,
    borderRadius: 999,
    backgroundColor: withAlpha(colors.success, 0.1),
  },
  currentText: {
    fontSize: 12,
    fontWeight: '700',
    color: colors.success,
  },
  unavailableText: {
    fontSize: 12,
    fontWeight: '600',
    color: colors.neutral[500],
  },
  title: {
    fontSize: 20,
    fontWeight: '800',
    color: colors.ink[900],
  },
  subtitle: {
    fontSize: 14,
    color: colors.neutral[500],
    marginTop: 2,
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
  grid: {
    gap: 12,
  },
  storeCard: {
    backgroundColor: '#fff',
    borderRadius: 14,
    overflow: 'hidden',
    borderWidth: 1,
    borderColor: colors.neutral[200],
  },
  coverWrap: {
    height: 128,
  },
  cover: {
    width: '100%',
    height: '100%',
  },
  storeBody: {
    padding: 12,
  },
  storeNameRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
  },
  storeName: {
    flex: 1,
    fontSize: 14,
    fontWeight: '700',
    color: colors.ink[900],
  },
  ratingRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    marginTop: 4,
  },
  ratingCount: {
    fontSize: 12,
    color: colors.neutral[500],
  },
  storeMeta: {
    marginTop: 4,
    fontSize: 11,
    color: colors.neutral[500],
  },
});
