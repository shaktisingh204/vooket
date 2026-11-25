/**
 * AI surfaces for the food and grocery carts (§7.1):
 *  - `AiCartSuggestionsRail`  "frequently bought together" for this cart
 *  - `AiOfferSuggestions`     coupons worth using now, or "add ₹X more" nudges
 *  - `AiDeliveryTimingHint`   a delivery slot that fits the customer's day,
 *                             learnt from their ride habits (cross-vertical)
 *
 * Like the home surfaces they render nothing for guests, while loading or
 * when the endpoint is switched off; the rail then shows its `fallback`.
 */
import type { ReactNode } from 'react';
import { ActivityIndicator, Pressable, ScrollView, Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { Clock, Sparkles, TicketPercent } from 'lucide-react-native';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useApplyCoupon } from '@/features/cart/hooks/useCart';
import { AddToCartControl } from '@/shared/components/product/AddToCart';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { toast } from '@/shared/stores/toastStore';
import type { DeliverySlot } from '@/shared/types/slots';
import { colors, withAlpha } from '@/shared/theme';
import { formatCurrency } from '@/shared/utils/utils';
import { aiApi, type AiVertical } from '../api';
import { useAiAvailable } from './AiSurfaces';
import { bd, bg, fg, themedStyles } from '@/shared/theme/adapt';

const AI_QUERY = {
  staleTime: 60 * 1000,
  retry: false,
  refetchOnWindowFocus: false,
} as const;

type Tone = 'food' | 'grocery';

const accentOf = (tone: Tone) => (tone === 'grocery' ? colors.grocery[700] : colors.food[600]);

/* ------------------------------------------------------------------ */
/* Frequently bought together                                          */
/* ------------------------------------------------------------------ */

/**
 * `cartKey` identifies the cart contents (e.g. the sorted product ids) so the
 * suggestions refresh whenever an item is added or removed.
 */
export function AiCartSuggestionsRail({
  cartType,
  cartKey,
  location,
  fallback = null,
}: {
  cartType: AiVertical;
  cartKey: string;
  location?: { latitude: number; longitude: number } | null;
  fallback?: ReactNode;
}) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const available = useAiAvailable('cartSuggestions');
  const query = useQuery({
    queryKey: ['ai', 'cart-suggestions', cartType, cartKey, location?.latitude ?? null, location?.longitude ?? null],
    queryFn: () => aiApi.cartSuggestions(cartType, location),
    enabled: isAuthenticated && available && cartKey.length > 0,
    placeholderData: (previous) => previous,
    ...AI_QUERY,
  });

  const products = (query.data?.items ?? []).flatMap((i) => (i.kind === 'product' ? [{ product: i.product, reason: i.reason }] : []));
  if (!isAuthenticated || !available || query.isError || (!query.isLoading && products.length === 0)) {
    return <>{fallback}</>;
  }
  if (products.length === 0) return null;

  const tone: Tone = cartType;
  const accent = accentOf(tone);

  return (
    <View style={styles.section}>
      <View style={styles.head}>
        <Sparkles size={15} color={fg(accent)} />
        <View style={styles.headText}>
          <Text style={styles.title}>{cartType === 'food' ? 'Complete your meal' : 'Frequently bought together'}</Text>
          {query.data?.reason ? (
            <Text style={styles.subtitle} numberOfLines={1}>
              {query.data.reason}
            </Text>
          ) : null}
        </View>
      </View>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.rail}>
        {products.slice(0, 10).map(({ product, reason }) => (
          <View key={product.id} style={styles.card}>
            <ProductImage src={product.image} size={116} />
            <Text style={styles.name} numberOfLines={2}>
              {product.name}
            </Text>
            {reason ? (
              <Text style={[styles.reason, { color: fg(accent) }]} numberOfLines={2}>
                {reason}
              </Text>
            ) : null}
            <View style={styles.footer}>
              <Text style={styles.price}>{formatCurrency(Number(product.price))}</Text>
              <AddToCartControl productId={product.id} type={cartType} size={cartType === 'food' ? 'add' : 'sm'} product={product} />
            </View>
          </View>
        ))}
      </ScrollView>
    </View>
  );
}

/* ------------------------------------------------------------------ */
/* Offer and coupon suggestions                                        */
/* ------------------------------------------------------------------ */

export function AiOfferSuggestions({
  cartType,
  cartKey,
  couponCode,
}: {
  cartType: AiVertical;
  /** Changes with the cart contents and subtotal, so savings stay current. */
  cartKey: string;
  couponCode: string | null;
}) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const available = useAiAvailable('offers');
  const applyCoupon = useApplyCoupon(cartType);
  const query = useQuery({
    queryKey: ['ai', 'offers', cartType, cartKey, couponCode ?? null],
    queryFn: () => aiApi.offers({ cartType }),
    enabled: isAuthenticated && available && cartKey.length > 0,
    placeholderData: (previous) => previous,
    ...AI_QUERY,
  });

  const offers = (query.data ?? []).filter((o) => !o.isApplied).slice(0, 3);
  if (offers.length === 0) return null;

  const accent = accentOf(cartType);

  return (
    <View style={styles.offerBlock}>
      <View style={styles.head}>
        <TicketPercent size={15} color={fg(accent)} />
        <Text style={styles.title}>Offers picked for this cart</Text>
      </View>
      {offers.map((offer) => {
        return (
          <View key={offer.code} style={[styles.offerCard, { borderColor: bd(withAlpha(accent, 0.25)) }]}>
            <View style={styles.offerText}>
              <Text style={styles.offerMessage}>{offer.message}</Text>
              <Text style={styles.offerReason} numberOfLines={1}>
                {[offer.reason, offer.description].filter(Boolean).join(' · ')}
              </Text>
              {!offer.eligibleNow && offer.amountToUnlock > 0 ? (
                <Text style={[styles.offerNudge, { color: fg(accent) }]}>
                  {formatCurrency(offer.amountToUnlock)} to go
                </Text>
              ) : null}
            </View>
            {offer.eligibleNow ? (
              <Pressable
                onPress={() =>
                  applyCoupon.mutate(offer.code, {
                    onSuccess: () => toast(`${offer.code} applied`, 'success'),
                    onError: (error) =>
                      toast(error instanceof Error && error.message ? error.message : 'This coupon can’t be applied', 'error'),
                  })
                }
                disabled={applyCoupon.isPending}
                style={[styles.applyBtn, { backgroundColor: bg(accent) }]}
                accessibilityRole="button"
                accessibilityLabel={`Apply ${offer.code}`}
              >
                {applyCoupon.isPending && applyCoupon.variables === offer.code ? (
                  <ActivityIndicator size="small" color={fg('#fff')} />
                ) : (
                  <Text style={styles.applyText}>Apply</Text>
                )}
              </Pressable>
            ) : null}
          </View>
        );
      })}
    </View>
  );
}

/* ------------------------------------------------------------------ */
/* Delivery timing from ride habits                                    */
/* ------------------------------------------------------------------ */

export function AiDeliveryTimingHint({
  storeId,
  slots,
  selectedSlotId,
  onUseSlot,
}: {
  storeId: number | null;
  slots: DeliverySlot[];
  selectedSlotId?: number;
  onUseSlot: (slot: DeliverySlot) => void;
}) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const available = useAiAvailable('deliveryTiming');
  const query = useQuery({
    queryKey: ['ai', 'delivery-timing', storeId],
    queryFn: () => aiApi.deliveryTiming(storeId),
    enabled: isAuthenticated && available,
    staleTime: 10 * 60 * 1000,
    retry: false,
    refetchOnWindowFocus: false,
  });

  const timing = query.data;
  if (!timing) return null;

  const slot = timing.recommendedSlot ? slots.find((s) => s.id === timing.recommendedSlot?.id) ?? null : null;
  const chosen = slot !== null && slot.id === selectedSlotId;

  return (
    <View style={styles.timingCard}>
      <Clock size={16} color={fg(colors.grocery[800])} />
      <View style={styles.offerText}>
        <Text style={styles.timingText}>{timing.message}</Text>
        {slot ? (
          <Text style={styles.offerReason}>
            Suggested slot: {slot.label}
            {timing.recommendedSlot?.slotDate ? ` · ${shortDate(timing.recommendedSlot.slotDate)}` : ''}
          </Text>
        ) : null}
      </View>
      {slot && !chosen ? (
        <Pressable
          onPress={() => onUseSlot(slot)}
          style={[styles.applyBtn, { backgroundColor: bg(colors.ink[900]) }]}
          accessibilityRole="button"
          accessibilityLabel={`Use the ${slot.label} slot`}
        >
          <Text style={styles.applyText}>Use slot</Text>
        </Pressable>
      ) : null}
    </View>
  );
}

function shortDate(iso: string): string {
  const d = new Date(`${iso}T00:00:00`);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short' });
}

const styles = themedStyles({
  section: { gap: 10 },
  head: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  headText: { flex: 1, minWidth: 0 },
  title: { fontFamily: 'Outfit_800ExtraBold', fontSize: 15, color: colors.ink[900] },
  subtitle: { fontFamily: 'Outfit_400Regular', fontSize: 12, color: colors.neutral[500] },
  rail: { gap: 12, paddingRight: 4 },
  card: {
    width: 140,
    gap: 4,
    padding: 8,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    backgroundColor: '#fff',
  },
  name: { fontFamily: 'Outfit_700Bold', fontSize: 13, color: colors.ink[900], minHeight: 34 },
  reason: { fontFamily: 'Outfit_600SemiBold', fontSize: 11 },
  footer: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 6, marginTop: 'auto' },
  price: { fontFamily: 'Outfit_700Bold', fontSize: 13, color: colors.ink[900] },
  offerBlock: { gap: 8 },
  offerCard: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    padding: 12,
    borderRadius: 14,
    borderWidth: 1,
    borderStyle: 'dashed',
    backgroundColor: '#fff',
  },
  offerText: { flex: 1, minWidth: 0, gap: 2 },
  offerMessage: { fontFamily: 'Outfit_700Bold', fontSize: 13, color: colors.ink[900] },
  offerReason: { fontFamily: 'Outfit_400Regular', fontSize: 12, color: colors.neutral[500] },
  offerNudge: { fontFamily: 'Outfit_700Bold', fontSize: 12 },
  applyBtn: { minWidth: 72, height: 34, paddingHorizontal: 12, borderRadius: 10, alignItems: 'center', justifyContent: 'center' },
  applyText: { fontFamily: 'Outfit_700Bold', fontSize: 12, color: '#fff' },
  timingCard: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    padding: 12,
    marginTop: 10,
    borderRadius: 14,
    backgroundColor: colors.grocery[50],
    borderWidth: 1,
    borderColor: colors.grocery[200],
  },
  timingText: { fontFamily: 'Outfit_600SemiBold', fontSize: 13, color: colors.ink[900] },
});
