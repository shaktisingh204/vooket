/**
 * AI surfaces for the customer homes (contract C12):
 *  - `AiRecommendedRail`   "Recommended for you" rail (Food + Grocery homes)
 *  - `AiBuyAgainRail`      "Buy again / running low" rail (Grocery home)
 *  - `AiSuggestionCards`   proactive suggestion cards (main home)
 *  - `AiAssistantEntry`    entry point to the AI assistant chat
 *
 * Every surface renders nothing for guests, while loading, on error, or when
 * the endpoint is missing/disabled — the homes look exactly as before then.
 */
import { useSyncExternalStore } from 'react';
import { Pressable, ScrollView, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { ChevronRight, Coffee, Mic, Moon, Sparkles, Sun, Sunrise } from 'lucide-react-native';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useAppStore } from '@/shared/stores/appStore';
import { FoodDishCard, FoodRecommendedCard, FoodSectionTitle } from '@/modules/food/components/food';
import { GroceryProductShelf } from '@/modules/grocery/components/grocery';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { colors } from '@/shared/theme';
import { repositories } from '@/shared/repositories';
import type { Product } from '@/shared/types/catalog';
import { useAddToCart } from '@/features/cart/hooks/useCart';
import { useCartConflictStore } from '@/features/cart/store/cartConflictStore';
import { isCrossStoreError } from '@/shared/utils/cartConflict';
import { needsOptionSelection } from '@/shared/utils/productOptions';
import { carryProduct } from '@/shared/utils/routeState';
import { toast } from '@/shared/stores/toastStore';
import {
  aiApi,
  isAiAvailable,
  subscribeAiAvailability,
  type AiAction,
  type AiEndpoint,
  type AiItem,
  type AiVertical,
} from '../api';
import { MEAL_NAMES, mealRailTitle, useMealClock, type MealPeriod } from '../mealPeriod';
import { fg, themedStyles } from '@/shared/theme/adapt';

const AI_QUERY = {
  staleTime: 5 * 60 * 1000,
  gcTime: 30 * 60 * 1000,
  retry: false,
  refetchOnWindowFocus: false,
} as const;

/** Re-renders when an AI endpoint is discovered to be unavailable. */
export function useAiAvailable(endpoint: AiEndpoint): boolean {
  return useSyncExternalStore(
    subscribeAiAvailability,
    () => isAiAvailable(endpoint),
    () => isAiAvailable(endpoint)
  );
}

export function useAiRecommendations(vertical: AiVertical, storeId?: number | null) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const available = useAiAvailable('recommendations');
  // Veg Mode only narrows food picks; keep grocery keyed independently of it.
  const veg = useAppStore((s) => s.vegMode) && vertical === 'food';
  // Food picks follow the meal of the day: keyed by it, they refetch when
  // breakfast turns into lunch, lunch into evening snacks, and so on.
  const meal = useMealClock();
  return useQuery({
    queryKey: ['ai', 'recommendations', vertical, storeId ?? null, veg, vertical === 'food' ? meal : 0],
    queryFn: () => aiApi.recommendations(vertical, { store_id: storeId, veg }),
    enabled: isAuthenticated && available,
    ...AI_QUERY,
  });
}

const productsOf = (items: AiItem[]): Product[] =>
  items.flatMap((i) => (i.kind === 'product' ? [i.product] : []));

const serviceOf = (p: Product): 'food' | 'grocery' => (p.type === 'food' ? 'food' : 'grocery');

/**
 * Run an AI action/CTA. Returns false when there is nothing to run, so the
 * caller can fall back (e.g. send the action's prompt to the assistant).
 *
 * `add_to_cart` actions (`productIds`) are resolved against `items`, the
 * products shown alongside the action (assistant reply items or suggestion
 * card items), and added straight to the cart. Products that need option
 * selection open their product screen with the product carried, since that
 * screen only renders a carried product. Other actions navigate to `route`.
 */
export function useRunAiAction() {
  const router = useRouter();
  const addToCart = useAddToCart();
  const openConflict = useCartConflictStore((s) => s.open);

  const addProducts = async (ids: number[], items: AiItem[]) => {
    const byId = new Map(productsOf(items).map((p) => [p.id, p] as const));
    const products = ids.map((id) => byId.get(id)).filter((p): p is Product => !!p && p.is_available !== false);
    if (products.length === 0) {
      toast('Those items are not available right now', 'error');
      return;
    }
    const needsOptions = (p: Product) => p.product_type === 'variable' || needsOptionSelection(p);
    const simple = products.filter((p) => !needsOptions(p));
    const configurable = products.filter(needsOptions);

    let added = 0;
    let failed = 0;
    for (const p of simple) {
      const payload = { product_id: p.id, quantity: 1, cart_type: serviceOf(p) };
      try {
        await addToCart.mutateAsync(payload);
        added += 1;
      } catch (error) {
        if (isCrossStoreError(error)) {
          // The replacement dialog takes over; stop adding the rest.
          openConflict({ payload, productName: p.name, onAdded: () => toast('Added to cart', 'success') });
          return;
        }
        failed += 1;
      }
    }

    if (added === 0 && configurable.length > 0) {
      const first = configurable[0];
      const service = serviceOf(first);
      carryProduct(first, service);
      router.push(`/product/${first.id}?service=${service}` as never);
      return;
    }
    if (added > 0) {
      const extra = configurable.length > 0 ? ` ${configurable.length} need options: tap them to choose.` : '';
      toast(`Added ${added} item${added === 1 ? '' : 's'} to cart.${extra}`, 'success');
    } else if (failed > 0) {
      toast('Could not add these items to your cart', 'error');
    }
  };

  return (action: AiAction | null | undefined, items: AiItem[] = []): boolean => {
    if (!action) return false;
    if (action.productIds && action.productIds.length > 0) {
      void addProducts(action.productIds, items);
      return true;
    }
    if (!action.route) return false;
    router.push(action.route as never);
    return true;
  };
}

/* ------------------------------------------------------------------ */
/* Meal of the day                                                     */
/* ------------------------------------------------------------------ */

const MEAL_ICONS = { breakfast: Sunrise, lunch: Sun, snacks: Coffee, dinner: Moon } as const;

/** Sunrise / sun / cup / moon for breakfast / lunch / evening snacks / dinner. */
export function MealIcon({ period, size = 16, color = colors.brand[600] }: { period: MealPeriod; size?: number; color?: string }) {
  const Icon = MEAL_ICONS[period];
  return (
    <View testID={`meal-icon-${period}`} accessibilityLabel={MEAL_NAMES[period]}>
      <Icon size={size} color={fg(color)} />
    </View>
  );
}

/* ------------------------------------------------------------------ */
/* Recommended for you                                                 */
/* ------------------------------------------------------------------ */

export function AiRecommendedRail({
  vertical,
  storeId,
  title = 'Recommended for you',
}: {
  vertical: AiVertical;
  /** Grocery: only products the active store stocks are shown. */
  storeId?: number | null;
  title?: string;
}) {
  const query = useAiRecommendations(vertical, storeId);
  const data = query.data;
  if (!data) return null;

  if (vertical === 'grocery') {
    const products = productsOf(data.items).filter(
      (p) => !storeId || !p.store_id || p.store_id === storeId
    );
    if (products.length === 0) return null;
    return (
      <GroceryProductShelf
        title={title}
        subtitle={data.reason ?? 'Picked for you by Vooket AI'}
        products={products.slice(0, 12)}
      />
    );
  }

  const items = data.items.filter((i) => i.kind === 'restaurant' || i.kind === 'product').slice(0, 12);
  if (items.length === 0) return null;
  // The time-of-day rail names the meal it is for ("Picked for lunch") with
  // its icon; when too few dishes fit, it says it is showing popular picks.
  const meal = data.mealPeriod;
  const railTitle = mealRailTitle(meal, data.matchedMeal, title);
  const subtitle = data.label ?? data.reason ?? 'Picked for you by Vooket AI';
  return (
    <View style={styles.section} testID="ai-food-rail">
      <View style={[styles.pad, meal && data.matchedMeal ? styles.mealHead : null]}>
        {meal && data.matchedMeal ? <MealIcon period={meal} size={20} /> : null}
        <View style={styles.mealHeadText}>
          <FoodSectionTitle title={railTitle.toUpperCase()} subtitle={subtitle} />
        </View>
      </View>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.rail}>
        {items.map((item) =>
          item.kind === 'restaurant' ? (
            <FoodRecommendedCard key={item.key} restaurant={item.restaurant} />
          ) : item.kind === 'product' ? (
            <FoodDishCard key={item.key} product={{ ...item.product, type: 'food' }} />
          ) : null
        )}
      </ScrollView>
    </View>
  );
}

/* ------------------------------------------------------------------ */
/* Buy again / running low                                             */
/* ------------------------------------------------------------------ */

export function AiBuyAgainRail({ storeId }: { storeId?: number | null }) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const recs = useAiRecommendations('grocery', storeId);
  const available = useAiAvailable('replenishment');
  const inline = recs.data?.buyAgain ?? [];
  // The recommendations envelope may carry buy-again rows inline; otherwise the
  // replenishment predictions endpoint supplies the "running low" list.
  const replenishment = useQuery({
    queryKey: ['ai', 'replenishment'],
    queryFn: () => repositories.grocery.getMonthlySuggestions(),
    enabled: isAuthenticated && available && !recs.isLoading && inline.length === 0,
    ...AI_QUERY,
  });

  const source = inline.length > 0 ? inline : (replenishment.data ?? []);
  const products = productsOf(source).filter((p) => !storeId || !p.store_id || p.store_id === storeId);
  if (products.length === 0) return null;
  const firstReason = source.find((i) => i.reason)?.reason;

  return (
    <GroceryProductShelf
      title="Buy again"
      subtitle={firstReason ? `Running low? ${firstReason}` : 'Running low? Restock in one tap'}
      products={products.slice(0, 12)}
    />
  );
}

/* ------------------------------------------------------------------ */
/* Proactive suggestion cards                                          */
/* ------------------------------------------------------------------ */

export function AiSuggestionCards({ context = 'food' }: { context?: string }) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const available = useAiAvailable('suggestions');
  const runAction = useRunAiAction();
  const router = useRouter();
  const veg = useAppStore((s) => s.vegMode);
  const meal = useMealClock();
  const query = useQuery({
    queryKey: ['ai', 'suggestions', veg, meal],
    queryFn: () => aiApi.suggestions({ veg }),
    enabled: isAuthenticated && available,
    ...AI_QUERY,
  });
  const cards = query.data ?? [];
  if (cards.length === 0) return null;

  return (
    <View style={styles.section}>
      <View style={[styles.pad, styles.headRow]}>
        <View style={styles.headTitle}>
          <Sparkles size={16} color={fg(colors.brand[600])} />
          <Text style={styles.headText}>Suggested for you</Text>
        </View>
        <AiAssistantEntry context={context} variant="chip" />
      </View>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.rail}>
        {cards.map((card) => {
          const onPress = () => {
            if (runAction(card.action, card.items)) return;
            const prompt = card.action?.query ?? card.title;
            router.push(`/assistant?context=${encodeURIComponent(context)}&q=${encodeURIComponent(prompt)}` as never);
          };
          return (
            <Pressable
              key={card.key}
              onPress={onPress}
              style={({ pressed }) => [styles.card, pressed && { opacity: 0.92 }]}
              accessibilityRole="button"
              accessibilityLabel={card.title}
            >
              {card.image ? <ProductImage src={card.image} style={styles.cardImg} rounded={false} /> : null}
              <View style={styles.cardBody}>
                <View style={styles.cardTitleRow}>
                  {card.mealPeriod ? <MealIcon period={card.mealPeriod} /> : null}
                  <Text style={[styles.cardTitle, styles.cardTitleText]} numberOfLines={2}>
                    {card.title}
                  </Text>
                </View>
                {card.body ? (
                  <Text style={styles.cardText} numberOfLines={3}>
                    {card.body}
                  </Text>
                ) : null}
                <View style={styles.cardCta}>
                  <Text style={styles.cardCtaText} numberOfLines={1}>
                    {card.action?.label ?? 'Ask AI'}
                  </Text>
                  <ChevronRight size={14} color={fg(colors.brand[600])} />
                </View>
              </View>
            </Pressable>
          );
        })}
      </ScrollView>
    </View>
  );
}

/* ------------------------------------------------------------------ */
/* Assistant entry                                                     */
/* ------------------------------------------------------------------ */

export function AiAssistantEntry({
  context,
  variant = 'banner',
  query,
  inset = true,
}: {
  context?: string;
  variant?: 'banner' | 'chip';
  /** Banner only: false when the parent already pads horizontally. */
  inset?: boolean;
  /** Pre-filled prompt (e.g. the current search term). */
  query?: string;
}) {
  const router = useRouter();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const available = useAiAvailable('assistant');
  if (!isAuthenticated || !available) return null;

  const qs = new URLSearchParams();
  if (context) qs.set('context', context);
  if (query) qs.set('q', query);
  const open = () => router.push(`/assistant${qs.toString() ? `?${qs.toString()}` : ''}` as never);
  // Voice assistant (§7.1): opens the chat already listening.
  const openVoice = () => {
    const voiceQs = new URLSearchParams({ voice: '1' });
    if (context) voiceQs.set('context', context);
    router.push(`/assistant?${voiceQs.toString()}` as never);
  };

  if (variant === 'chip') {
    return (
      <Pressable onPress={open} style={styles.chip} accessibilityRole="button" accessibilityLabel="Ask Vooket AI">
        <Sparkles size={13} color={fg('#fff')} />
        <Text style={styles.chipText}>Ask AI</Text>
      </Pressable>
    );
  }

  return (
    <Pressable
      onPress={open}
      style={({ pressed }) => [styles.banner, !inset && { marginHorizontal: 0 }, pressed && { opacity: 0.94 }]}
      accessibilityRole="button"
      accessibilityLabel="Ask Vooket AI"
    >
      <View style={styles.bannerIcon}>
        <Sparkles size={18} color={fg('#fff')} />
      </View>
      <View style={styles.bannerTextCol}>
        <Text style={styles.bannerTitle} numberOfLines={1}>
          {query ? `Ask AI about “${query}”` : 'Ask Vooket AI'}
        </Text>
        <Text style={styles.bannerSub} numberOfLines={1}>
          {context === 'grocery'
            ? 'Turn a recipe into a grocery list'
            : 'Get dish ideas, recipes and quick reorders'}
        </Text>
      </View>
      {query ? (
        <ChevronRight size={18} color={fg(colors.neutral[500])} />
      ) : (
        <Pressable
          onPress={(e) => {
            e.stopPropagation();
            openVoice();
          }}
          hitSlop={8}
          style={styles.bannerMic}
          accessibilityRole="button"
          accessibilityLabel="Talk to Vooket AI"
        >
          <Mic size={16} color={fg(colors.brand[700])} />
        </Pressable>
      )}
    </Pressable>
  );
}

const styles = themedStyles({
  section: { gap: 12 },
  pad: { paddingHorizontal: 16 },
  rail: { paddingHorizontal: 16, gap: 12 },
  headRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  headTitle: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  headText: { fontFamily: 'Outfit_800ExtraBold', fontSize: 16, color: colors.ink[900] },
  card: {
    width: 240,
    borderRadius: 16,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: colors.brand[100],
    overflow: 'hidden',
  },
  cardImg: { width: '100%', height: 96 },
  cardBody: { padding: 12, gap: 6 },
  cardTitle: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: colors.ink[900] },
  cardTitleRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  cardTitleText: { flex: 1 },
  mealHead: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  mealHeadText: { flex: 1, minWidth: 0 },
  cardText: { fontFamily: 'Outfit_400Regular', fontSize: 12, color: colors.neutral[500] },
  cardCta: { flexDirection: 'row', alignItems: 'center', gap: 2, marginTop: 2 },
  cardCtaText: { fontFamily: 'Outfit_700Bold', fontSize: 12, color: colors.brand[600] },
  chip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 999,
    backgroundColor: colors.brand[600],
  },
  chipText: { fontFamily: 'Outfit_700Bold', fontSize: 12, color: '#fff' },
  banner: {
    marginHorizontal: 16,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    padding: 12,
    borderRadius: 16,
    backgroundColor: colors.brand[50],
    borderWidth: 1,
    borderColor: colors.brand[100],
  },
  bannerIcon: {
    width: 36,
    height: 36,
    borderRadius: 18,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.brand[600],
  },
  bannerTextCol: { flex: 1, minWidth: 0 },
  bannerMic: {
    width: 34,
    height: 34,
    borderRadius: 17,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: colors.brand[100],
  },
  bannerTitle: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: colors.ink[900] },
  bannerSub: { fontFamily: 'Outfit_400Regular', fontSize: 12, color: colors.neutral[500] },
});
