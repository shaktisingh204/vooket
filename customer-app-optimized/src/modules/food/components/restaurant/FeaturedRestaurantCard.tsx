import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
  type NativeScrollEvent,
  type NativeSyntheticEvent,
  type StyleProp,
  type ViewStyle,
} from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';
import { useRouter } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { Bookmark, Leaf, Star, Zap } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import type { Product, Restaurant } from '@/shared/types/catalog';
import { formatDistanceKm } from '@/shared/utils/geo';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { Desaturate } from '@/shared/components/ui/Desaturate';
import { colors, featured } from '@/modules/food/styles/theme';
import { restaurantRating } from '@/modules/food/components/restaurant/restaurantCardParts';
import {
  freeDeliveryLabel,
  hasPhotoList,
  isPureVegRestaurant,
  restaurantDistanceKm,
  restaurantEtaRange,
  restaurantListingStatus,
  restaurantPhotos,
  restaurantRibbonLabel,
} from '@/modules/food/components/restaurant/restaurantStatus';
import { useFavouritesStore, useIsFavouriteRestaurant } from '@/shared/stores/favouritesStore';
import { toast } from '@/shared/stores/toastStore';
import { roundRupees } from '@/shared/utils/utils';
import { bg, bgStops, fg, themedStyles } from '@/shared/theme/adapt';

/** How many photos the header carousel shows at most. */
const MAX_SLIDES = 8;

/** How long each photo stays on screen before the carousel advances by itself. */
const AUTOPLAY_MS = 3000;

/** Grey used for the rating pill of a restaurant that is not delivering. */
const PILL_GREY = colors.neutral[400];

/**
 * "Chicken noodles · ₹240": the restaurant's signature dish (server pick:
 * most ordered, else bestseller / featured), shown over the photo's top-left.
 */
export function signatureDishLabel(restaurant: Restaurant): string | null {
  const dish = restaurant.signature_dish;
  if (!dish || !dish.name?.trim()) return null;
  if (dish.label?.trim()) return dish.label.trim();
  const price = typeof dish.price === 'string' ? parseFloat(dish.price) : dish.price;
  return Number.isFinite(price) ? `${dish.name.trim()} · ₹${roundRupees(price).toLocaleString('en-IN')}` : dish.name.trim();
}

/**
 * The large, full-width restaurant card of the Food home feed and the
 * Restaurants list:
 *
 *  - a rounded photo area that pages through the restaurant's `photos` (cover
 *    plus top dishes) with carousel dots, a bookmark (favourite) at the top
 *    right and the offer ribbon at the bottom left;
 *  - the name in bold with the rating pill on the right (green while
 *    delivering, grey otherwise);
 *  - line 2: lightning + "25–30 mins · 2.3 km" (+ free delivery) while
 *    delivering, red "Not delivering currently" or grey "Opens at 11:00 AM"
 *    when not;
 *  - a "Pure Veg restaurant" chip row for pure-veg kitchens.
 *
 * A restaurant that is not delivering is drawn in greyscale (see
 * `Desaturate`) rather than under a dark "Closed" overlay; the listing puts
 * those cards below the delivering ones.
 */
export interface FeaturedRestaurantCardProps {
  restaurant: Restaurant;
  /** Client-side distance, used only when the API returned no distance. */
  distanceKm?: number | null;
  /** Extra rows rendered at the bottom of the card body. */
  children?: React.ReactNode;
  style?: StyleProp<ViewStyle>;
}

export function FeaturedRestaurantCard({ restaurant, distanceKm, children, style }: FeaturedRestaurantCardProps) {
  const router = useRouter();
  const status = restaurantListingStatus(restaurant);
  const inactive = !status.delivering;
  const rating = restaurantRating(restaurant);
  const ribbon = restaurantRibbonLabel(restaurant);
  const pureVeg = isPureVegRestaurant(restaurant);
  const dishChip = signatureDishLabel(restaurant);

  const saved = useIsFavouriteRestaurant(restaurant.id);
  const toggleFavourite = useFavouritesStore((s) => s.toggleRestaurant);
  const reconcileFavourite = useFavouritesStore((s) => s.reconcileFromFeed);
  // A signed-in feed row says whether the account saved this kitchen, so the
  // bookmark is right on a new device before "Saved restaurants" is opened.
  const serverFavourite = restaurant.is_favourite;
  useEffect(() => {
    if (typeof serverFavourite === 'boolean') reconcileFavourite(restaurant.id, serverFavourite);
  }, [restaurant.id, serverFavourite, reconcileFavourite]);

  // Older payloads have no `photos` list; for those the carousel falls back to
  // the kitchen's own dish photos from the (shared, cached) menu query.
  const needsMenu = !hasPhotoList(restaurant);
  const menu = useQuery({
    queryKey: ['restaurant-menu', restaurant.id],
    queryFn: () => repositories.food.getMenu(restaurant.id),
    staleTime: 5 * 60 * 1000,
    enabled: needsMenu,
  });

  const photos = useMemo(() => {
    const base = restaurantPhotos(restaurant);
    if (!needsMenu) return base.slice(0, MAX_SLIDES);
    const dishes = (menu.data ?? [])
      .flatMap((c) => c.products ?? [])
      .filter((p): p is Product => !!p.image)
      .sort((a, b) => Number(b.is_featured) - Number(a.is_featured))
      .map((p) => p.image as string);
    return Array.from(new Set([...base, ...dishes])).slice(0, MAX_SLIDES);
  }, [restaurant, needsMenu, menu.data]);

  const [mediaSize, setMediaSize] = useState({ width: 0, height: 0 });
  const [slideIndex, setSlideIndex] = useState(0);
  const canPage = photos.length > 1 && mediaSize.width > 0 && mediaSize.height > 0;
  const activeSlide = canPage ? Math.min(slideIndex, photos.length - 1) : 0;

  // Auto-play only for delivering restaurants; a greyed card stays still.
  const railRef = useRef<ScrollView>(null);
  const slideCountRef = useRef(0);
  const slideIndexRef = useRef(0);
  const draggingRef = useRef(false);
  const autoScrollingRef = useRef(false);
  const lastInteractionRef = useRef(0);

  useEffect(() => {
    slideCountRef.current = photos.length;
    if (inactive || photos.length < 2 || mediaSize.width <= 0) return;
    const width = mediaSize.width;
    const id = setInterval(() => {
      if (draggingRef.current) return;
      if (Date.now() - lastInteractionRef.current < AUTOPLAY_MS) return;
      const count = slideCountRef.current;
      if (count < 2) return;
      const current = Math.min(Math.max(slideIndexRef.current, 0), count - 1);
      const next = (current + 1) % count;
      autoScrollingRef.current = true;
      slideIndexRef.current = next;
      setSlideIndex(next);
      railRef.current?.scrollTo({ x: next * width, animated: true });
      setTimeout(() => {
        autoScrollingRef.current = false;
      }, 800);
    }, AUTOPLAY_MS);
    return () => clearInterval(id);
  }, [inactive, photos.length, mediaSize.width]);

  const settleSlides = (e: NativeSyntheticEvent<NativeScrollEvent>) => {
    draggingRef.current = false;
    const index = Math.round(e.nativeEvent.contentOffset.x / (mediaSize.width || 1));
    slideIndexRef.current = index;
    setSlideIndex(index);
    if (autoScrollingRef.current) {
      autoScrollingRef.current = false;
      return;
    }
    lastInteractionRef.current = Date.now();
  };

  // Line 2 while delivering: "25–30 mins · 2.3 km" plus the free-delivery rule
  // when the ribbon is already showing a different offer.
  const eta = restaurantEtaRange(restaurant);
  const distance = formatDistanceKm(restaurantDistanceKm(restaurant, distanceKm));
  const freeDelivery = freeDeliveryLabel(restaurant);
  // A "Closes in N mins" warning outranks the free-delivery rule, so it is
  // never the part of the single line that gets truncated away.
  const deliveringLine = [
    eta,
    distance,
    freeDelivery && freeDelivery !== ribbon && !status.closingSoonLabel ? freeDelivery : null,
  ]
    .filter(Boolean)
    .join(' · ');

  const onBookmark = () => {
    const nowSaved = toggleFavourite(restaurant.id);
    toast(nowSaved ? 'Added to favourites' : 'Removed from favourites', nowSaved ? 'success' : 'default');
  };

  return (
    <Pressable
      onPress={() => router.push(`/restaurant/${restaurant.id}` as never)}
      style={({ pressed }) => [style, pressed && { opacity: 0.97 }]}
      accessibilityRole="button"
      accessibilityLabel={`${restaurant.name}${status.label ? `, ${status.label}` : ''}`}
    >
      <View style={styles.card}>
        <View
          style={styles.media}
          onLayout={(e) => {
            const { width, height } = e.nativeEvent.layout;
            setMediaSize((prev) => (prev.width === width && prev.height === height ? prev : { width, height }));
          }}
        >
          <Desaturate active={inactive} style={StyleSheet.absoluteFill}>
            {canPage ? (
              <ScrollView
                ref={railRef}
                horizontal
                pagingEnabled
                showsHorizontalScrollIndicator={false}
                onMomentumScrollEnd={settleSlides}
                onScrollEndDrag={settleSlides}
                onScrollBeginDrag={() => {
                  draggingRef.current = true;
                  lastInteractionRef.current = Date.now();
                }}
                scrollEventThrottle={32}
                style={StyleSheet.absoluteFill}
                contentContainerStyle={{ width: mediaSize.width * photos.length, height: mediaSize.height }}
                accessibilityLabel={`${restaurant.name} photos`}
              >
                {photos.map((uri) => (
                  <View key={uri} style={{ width: mediaSize.width, height: mediaSize.height }}>
                    <ProductImage src={uri} style={styles.image} rounded={false} />
                  </View>
                ))}
              </ScrollView>
            ) : (
              <ProductImage src={photos[0] ?? null} style={styles.image} rounded={false} />
            )}
          </Desaturate>

          {canPage ? (
            <View style={styles.dots} pointerEvents="none">
              {photos.map((uri, index) => (
                <View key={uri} style={[styles.dot, index === activeSlide && styles.dotActive]} />
              ))}
            </View>
          ) : null}

          {dishChip ? (
            <View style={styles.dishChip} pointerEvents="none" testID={`signature-dish-${restaurant.id}`}>
              <Text style={styles.dishChipText} numberOfLines={1}>
                {dishChip}
              </Text>
            </View>
          ) : null}

          {ribbon ? (
            <View style={styles.ribbon} pointerEvents="none">
              <LinearGradient
                colors={bgStops([colors.zInfo, colors.zInfo, 'rgba(41,108,216,0)'])}
                locations={[0, 0.6, 1]}
                start={{ x: 0, y: 0.5 }}
                end={{ x: 1, y: 0.5 }}
                style={StyleSheet.absoluteFill}
              />
              <Text style={styles.ribbonText} numberOfLines={1}>
                {ribbon}
              </Text>
            </View>
          ) : null}

          <Pressable
            onPress={onBookmark}
            hitSlop={10}
            style={styles.bookmark}
            accessibilityRole="button"
            accessibilityState={{ selected: saved }}
            accessibilityLabel={saved ? `Remove ${restaurant.name} from favourites` : `Add ${restaurant.name} to favourites`}
            testID={`favourite-${restaurant.id}`}
          >
            <Bookmark size={26} color={fg('#fff')} fill={saved ? '#fff' : 'transparent'} strokeWidth={2} />
          </Pressable>
        </View>

        <View style={styles.body}>
          <View style={styles.nameRow}>
            <Text style={styles.name} numberOfLines={1}>
              {restaurant.name}
            </Text>
            {rating !== null ? (
              <View style={[styles.rating, { backgroundColor: bg(inactive ? PILL_GREY : colors.zGreen) }]}>
                <View style={styles.ratingStar}>
                  <Star size={9} color={fg(inactive ? PILL_GREY : colors.zGreen)} fill={inactive ? PILL_GREY : colors.zGreen} strokeWidth={0} />
                </View>
                <Text style={styles.ratingText}>{rating.toFixed(1)}</Text>
              </View>
            ) : null}
          </View>

          {status.delivering ? (
            deliveringLine || status.closingSoonLabel ? (
              <View style={styles.metaRow}>
                <Zap size={14} color={fg(colors.zGreen)} fill={colors.zGreen} strokeWidth={0} />
                <Text style={styles.meta} numberOfLines={1}>
                  {deliveringLine}
                  {status.closingSoonLabel ? (
                    <Text style={styles.closingSoon}>
                      {deliveringLine ? ' · ' : ''}
                      {status.closingSoonLabel}
                    </Text>
                  ) : null}
                </Text>
              </View>
            ) : null
          ) : (
            <Text
              style={[styles.statusText, status.tone === 'red' ? styles.statusRed : styles.statusGrey]}
              numberOfLines={1}
            >
              {status.label}
            </Text>
          )}

          {pureVeg ? (
            <>
              {/* Dashed rule: iOS only draws dashes on a uniform border, so a
                  fully bordered strip is clipped to its top edge. */}
              <View style={styles.divider}>
                <View style={styles.dividerDash} />
              </View>
              <View style={styles.vegChip}>
                <View style={styles.vegIcon}>
                  <Leaf size={10} color={fg('#fff')} strokeWidth={2.5} />
                </View>
                <Text style={styles.vegText}>Pure Veg restaurant</Text>
              </View>
            </>
          ) : null}

          {children}
        </View>
      </View>
    </Pressable>
  );
}

const styles = themedStyles({
  card: {
    width: '100%',
    overflow: 'hidden',
    backgroundColor: colors.white,
    borderRadius: featured.radius,
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: 'rgba(16,14,10,0.12)',
    ...featured.shadow,
  },
  media: {
    width: '100%',
    aspectRatio: featured.aspect,
    position: 'relative',
    backgroundColor: colors.neutral[100],
  },
  image: {
    position: 'absolute',
    top: 0,
    left: 0,
    right: 0,
    bottom: 0,
    width: '100%',
    height: '100%',
  },
  dots: {
    position: 'absolute',
    right: 12,
    bottom: 10,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
  },
  dot: {
    width: 6,
    height: 6,
    borderRadius: 3,
    backgroundColor: 'rgba(255,255,255,0.6)',
  },
  dotActive: {
    width: 14,
    backgroundColor: '#fff',
  },
  dishChip: {
    position: 'absolute',
    top: 12,
    left: 12,
    maxWidth: '70%',
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 6,
    backgroundColor: 'rgba(12,10,9,0.72)',
  },
  dishChipText: {
    fontFamily: 'Outfit_600SemiBold',
    color: '#fff',
    fontSize: 12.5,
    lineHeight: 16,
  },
  ribbon: {
    position: 'absolute',
    left: 0,
    bottom: 0,
    maxWidth: '78%',
    paddingLeft: 12,
    paddingRight: 44,
    paddingVertical: 4,
    overflow: 'hidden',
  },
  ribbonText: {
    fontFamily: 'Outfit_600SemiBold',
    color: '#fff',
    fontSize: 13,
    lineHeight: 17,
  },
  bookmark: {
    position: 'absolute',
    top: 12,
    right: 12,
    shadowColor: '#000',
    shadowOpacity: 0.35,
    shadowRadius: 3,
    shadowOffset: { width: 0, height: 1 },
  },
  body: {
    width: '100%',
    paddingHorizontal: featured.padX,
    paddingTop: 12,
    paddingBottom: 14,
  },
  nameRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 12,
  },
  name: {
    fontFamily: 'Outfit_800ExtraBold',
    flexShrink: 1,
    fontSize: 19,
    color: colors.ink[900],
    letterSpacing: -0.3,
  },
  rating: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    paddingLeft: 5,
    paddingRight: 8,
    paddingVertical: 2,
    borderRadius: 999,
  },
  ratingStar: {
    width: 15,
    height: 15,
    borderRadius: 8,
    backgroundColor: '#fff',
    alignItems: 'center',
    justifyContent: 'center',
  },
  ratingText: {
    fontFamily: 'Outfit_700Bold',
    color: '#fff',
    fontSize: 13,
  },
  metaRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    marginTop: 4,
  },
  meta: {
    fontFamily: 'Outfit_500Medium',
    flexShrink: 1,
    fontSize: 13.5,
    color: colors.neutral[700],
  },
  closingSoon: {
    fontFamily: 'Outfit_600SemiBold',
    color: colors.amber[700],
  },
  statusText: {
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 13.5,
    marginTop: 4,
  },
  statusRed: {
    color: colors.zRed,
  },
  statusGrey: {
    color: colors.neutral[500],
  },
  divider: {
    height: 1,
    overflow: 'hidden',
    marginTop: 12,
    marginBottom: 10,
  },
  dividerDash: {
    height: 2,
    borderWidth: 1,
    borderStyle: 'dashed',
    borderColor: colors.neutral[300],
  },
  vegChip: {
    alignSelf: 'flex-start',
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    paddingLeft: 6,
    paddingRight: 10,
    paddingVertical: 4,
    borderRadius: 999,
    backgroundColor: colors.ink[50],
  },
  vegIcon: {
    width: 16,
    height: 16,
    borderRadius: 8,
    backgroundColor: colors.zGreen,
    alignItems: 'center',
    justifyContent: 'center',
  },
  vegText: {
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 13,
    color: colors.neutral[700],
  },
});
