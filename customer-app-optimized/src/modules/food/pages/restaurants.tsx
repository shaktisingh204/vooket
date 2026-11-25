import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useLocalSearchParams } from 'expo-router';
import { Pressable, ScrollView, Text, TextInput, View } from 'react-native';
import { Search, X } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import { useAppStore } from '@/shared/stores/appStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import { imageUrl } from '@/shared/utils/images';
import { FeaturedRestaurantCard } from '@/modules/food/components/restaurant/FeaturedRestaurantCard';
import { partitionByDelivering } from '@/modules/food/components/restaurant/restaurantStatus';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { ServiceabilityNotice } from '@/shared/components/ServiceabilityNotice';
import { EmptyState, Loader } from '@/shared/components/ui/primitives';
import { colors } from '@/modules/food/styles/theme';
import { fg, themedStyles } from '@/shared/theme/adapt';

export default function RestaurantsScreen() {
  const params = useLocalSearchParams<{ cuisine?: string }>();
  const [search, setSearch] = useState('');
  const [cuisine, setCuisine] = useState<string | null>(params.cuisine ?? null);
  // Same effective location as the Food home: the saved address when there is
  // one, otherwise the shared default the header shows. Every listing surface
  // resolves the same coordinates so they can never disagree.
  const location = useAppStore((s) => s.location) ?? DEFAULT_LOCATION;

  // The selected cuisine is a real server-side filter: the backend matches it
  // against each restaurant's comma-separated cuisine list, so the page only
  // ever lists restaurants that serve it (and paginates over that set).
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['restaurants', cuisine, search, location.latitude, location.longitude],
    queryFn: () =>
      repositories.food.getRestaurants({
        cuisine: cuisine ?? undefined,
        search: search || undefined,
        latitude: location.latitude,
        longitude: location.longitude,
      }),
  });

  // Cuisines offered by restaurants that deliver to this address.
  const cuisines = useQuery({
    queryKey: ['food-cuisines', location.latitude, location.longitude],
    queryFn: () => repositories.food.getCuisines({ latitude: location.latitude, longitude: location.longitude }),
    staleTime: 10 * 60 * 1000,
  });
  const cuisineOptions = (() => {
    const list = cuisines.data ?? [];
    // Keep a cuisine arriving from a link selectable even if it is not listed.
    if (cuisine && !list.some((c) => c.toLowerCase() === cuisine.toLowerCase())) return [cuisine, ...list];
    return list;
  })();

  const list = data?.data ?? [];
  // Delivering restaurants first; closed / not delivering ones are greyed out
  // and listed below their own header.
  const { delivering, notDelivering } = partitionByDelivering(list);
  const serviceability = data?.serviceability ?? null;
  const notServiceable = serviceability?.is_serviceable === false;

  if (__DEV__ && list.length > 0) {
    console.log('[RESTAURANTS]', {
      cuisine,
      count: list.length,
      firstImage: imageUrl((list[0].cover_image ?? list[0].logo) as string),
    });
  }

  return (
    <Screen header={<AppHeader variant="dark" title="Restaurants" />}>
      <View style={styles.wrap}>
        <View>
          <Text style={styles.title}>Restaurants</Text>
          <Text style={styles.subtitle}>Find something delicious near you.</Text>
        </View>

        <View style={styles.searchWrap}>
          <Search size={16} color={fg(colors.neutral[400])} />
          <TextInput
            value={search}
            onChangeText={setSearch}
            placeholder="Search restaurants…"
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

        {cuisineOptions.length > 0 && (
          <ScrollView
            horizontal
            showsHorizontalScrollIndicator={false}
            contentContainerStyle={styles.cuisineRow}
            accessibilityLabel="Filter by cuisine"
          >
            <Pressable
              style={[styles.cuisineOption, !cuisine && styles.cuisineOptionActive]}
              onPress={() => setCuisine(null)}
              accessibilityRole="button"
              accessibilityState={{ selected: !cuisine }}
            >
              <Text style={[styles.cuisineOptionText, !cuisine && styles.cuisineOptionTextActive]}>All</Text>
            </Pressable>
            {cuisineOptions.map((c) => {
              const active = cuisine?.toLowerCase() === c.toLowerCase();
              return (
                <Pressable
                  key={c}
                  style={[styles.cuisineOption, active && styles.cuisineOptionActive]}
                  onPress={() => setCuisine(active ? null : c)}
                  accessibilityRole="button"
                  accessibilityState={{ selected: active }}
                >
                  <Text style={[styles.cuisineOptionText, active && styles.cuisineOptionTextActive]}>{c}</Text>
                  {active ? <X size={12} color={fg('#fff')} /> : null}
                </Pressable>
              );
            })}
          </ScrollView>
        )}

        {isLoading && <Loader label="Loading restaurants…" />}

        {isError && (
          <EmptyState
            title="Couldn't load restaurants"
            message="Something went wrong while fetching restaurants."
            actionLabel="Retry"
            onAction={() => refetch()}
          />
        )}

        {!isLoading && !isError && notServiceable && (
          <ServiceabilityNotice serviceability={serviceability} />
        )}

        {!isLoading && !isError && !notServiceable && list.length === 0 && (
          <EmptyState
            title="No restaurants found"
            message={
              search
                ? `No matches for “${search}”.`
                : cuisine
                  ? `No ${cuisine} restaurants deliver here yet.`
                  : 'No restaurants in this area yet.'
            }
            actionLabel={cuisine ? 'Show all cuisines' : undefined}
            onAction={cuisine ? () => setCuisine(null) : undefined}
          />
        )}

        {!isLoading && !isError && !notServiceable && list.length > 0 && (
          <View style={styles.list}>
            {delivering.map((r) => (
              <FeaturedRestaurantCard key={r.id} restaurant={r} />
            ))}

            {notDelivering.length > 0 && (
              <Text style={[styles.sectionHead, delivering.length > 0 && styles.sectionHeadSpaced]}>
                NOT DELIVERING RIGHT NOW
              </Text>
            )}

            {notDelivering.map((r) => (
              <FeaturedRestaurantCard key={r.id} restaurant={r} />
            ))}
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
  list: {
    gap: 16,
  },
  sectionHead: {
    fontFamily: 'Outfit_500Medium',
    fontSize: 13,
    letterSpacing: 3,
    color: colors.neutral[500],
  },
  sectionHeadSpaced: {
    marginTop: 12,
  },
  title: {
    fontFamily: 'Outfit_800ExtraBold',
    fontSize: 20,
    color: colors.ink[900],
  },
  subtitle: {
    fontFamily: 'Outfit_400Regular',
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
    fontFamily: 'Outfit_400Regular',
    flex: 1,
    fontSize: 14,
    color: colors.ink[900],
    paddingVertical: 0,
  },
  cuisineRow: {
    gap: 8,
    paddingRight: 8,
  },
  cuisineOption: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: colors.neutral[200],
    borderRadius: 999,
    paddingHorizontal: 12,
    paddingVertical: 6,
  },
  cuisineOptionActive: {
    backgroundColor: colors.food[600],
    borderColor: colors.food[600],
  },
  cuisineOptionText: {
    fontFamily: 'Outfit_700Bold',
    fontSize: 12,
    color: colors.ink[800],
  },
  cuisineOptionTextActive: {
    color: '#fff',
  },
});