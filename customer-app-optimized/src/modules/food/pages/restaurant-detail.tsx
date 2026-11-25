import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { Dimensions, Pressable, ScrollView, Text, TextInput, View, useWindowDimensions, type NativeScrollEvent, type NativeSyntheticEvent } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { LinearGradient } from 'expo-linear-gradient';
import { StatusBar } from 'expo-status-bar';
import {
  ArrowLeft,
  BellRing,
  Bookmark,
  CalendarClock,
  Check,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  EllipsisVertical,
  Info,
  Leaf,
  MapPin,
  Repeat,
  Search,
  SlidersHorizontal,
  Star,
  UserPlus,
  Utensils,
  X,
  Zap,
} from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import { withHaptic } from '@/shared/utils/haptics';
import { OutletReviews } from '@/shared/components/OutletReviews';
import { ViewCartBar } from '@/shared/components/cards';
import { Screen } from '@/shared/components/Screen';
import { LocationSelector } from '@/shared/components/LocationSelector';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { EmptyState, Loader } from '@/shared/components/ui/primitives';
import { useAppStore } from '@/shared/stores/appStore';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useCart } from '@/features/cart/hooks/useCart';
import { useCartStore } from '@/features/cart/store/cartStore';
import { toast } from '@/shared/stores/toastStore';
import { useFavouritesStore, useIsFavouriteRestaurant } from '@/shared/stores/favouritesStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import { imageUrl } from '@/shared/utils/images';
import { discountPercent, formatINR } from '@/shared/utils/utils';
import { colors } from '@/modules/food/styles/theme';
import type { Product } from '@/shared/types/catalog';
import type { OrderItem } from '@/shared/types/models';
import { useTrackAiView } from '@/features/ai';
import { DishRow, GuardedAdd } from '@/modules/food/components/restaurant-detail/DishRow';
import {
  AlarmClockArt,
  Caret,
  ChilliIcon,
  DashedLine,
  FoodMark,
  NonVegIcon,
  OfferBadge,
  VegIcon,
} from '@/modules/food/components/restaurant-detail/glyphs';
import {
  activeFilterCount,
  closedBannerText,
  closingSoonMinutes,
  distanceLocalityLabel,
  EMPTY_FILTERS,
  etaRangeLabel,
  isBestseller,
  isHighlyReordered,
  isPureVeg,
  isSpicy,
  matchesFilters,
  normalizeScheduleSlots,
  productDiscountPercent,
  ratingCountLabel,
  ratingValue,
  restaurantFssai,
  restaurantIsOpen,
  restaurantOffers,
  restaurantPhotos,
  scheduleLabel,
  sortProducts,
  type DetailProduct,
  type DetailRestaurant,
  type MenuFilters,
  type ScheduleSlot,
} from '@/modules/food/components/restaurant-detail/model';
import {
  FiltersSheet,
  InviteSheet,
  MenuIndexSheet,
  MoreSheet,
  OffersSheet,
  RestaurantInfoSheet,
  ScheduleSheet,
} from '@/modules/food/components/restaurant-detail/sheets';
import { bg, bgStops, fg, themedStyles } from '@/shared/theme/adapt';
import { getColorScheme } from '@/shared/theme/appearance';

/** Relative age of a past order: "1 month ago", "3 days ago", "today". */
function timeAgo(iso: string | null | undefined): string {
  if (!iso) return '';
  const then = new Date(iso).getTime();
  if (!Number.isFinite(then)) return '';
  const days = Math.floor((Date.now() - then) / 86_400_000);
  if (days <= 0) return 'today';
  if (days === 1) return 'yesterday';
  if (days < 31) return `${days} days ago`;
  const months = Math.max(1, Math.floor(days / 30.44));
  if (months < 12) return `${months} month${months === 1 ? '' : 's'} ago`;
  const years = Math.max(1, Math.floor(days / 365.25));
  return `${years} year${years === 1 ? '' : 's'} ago`;
}

const SCREEN_HEIGHT = Dimensions.get('window').height;
/** Full-bleed photo header: ~46% of the viewport, clamped for phones/tablets. */
const HERO_HEIGHT = Math.round(Math.min(Math.max(SCREEN_HEIGHT * 0.46, 300), 440));
/** How far the white info sheet slides up over the photo. */
const SHEET_OVERLAP = 22;
/** Top bar row (back / search / overflow), below the status-bar inset. */
const TOP_ROW_H = 60;
/** The shared BottomNav is hidden on the restaurant page (like other food apps), so nothing extra is reserved. */
const BOTTOM_NAV_SPACE = 0;

/** How long each header photo stays before the carousel moves on by itself. */
export const HERO_AUTOPLAY_MS = 3500;
/** How long a tapped menu tab owns the highlight while the page scrolls to it. */
const TAB_SCROLL_GUARD_MS = 800;

/** Key of the pinned "Items at X% off" section above the menu categories. */
const DEALS_SECTION_KEY = 'deals';

type FilterKey = 'veg' | 'nonveg' | 'reordered' | 'spicy' | 'discounted';

interface MenuSection {
  key: string;
  title: string;
  products: DetailProduct[];
}

export default function RestaurantScreen() {
  const params = useLocalSearchParams<{ id: string }>();
  const restaurantId = Number(params.id);
  useTrackAiView('restaurant', restaurantId, { vertical: 'food' });
  const router = useRouter();
  const insets = useSafeAreaInsets();
  const scrollRef = useRef<ScrollView>(null);

  // Scroll geometry. Head, filter row, menu and reviews are direct children of
  // the ScrollView, so each measured `y` is already in content coordinates.
  const filterY = useRef(0);
  const filterH = useRef(0);
  const menuY = useRef(0);
  const reviewsY = useRef(0);
  const sectionY = useRef<Record<string, number>>({});

  // The delivery location travels with the read so the backend attaches its
  // ETA and distance for this address (§7.3) instead of the app computing one.
  const origin = useAppStore((s) => s.location) ?? DEFAULT_LOCATION;
  const restaurant = useQuery({
    queryKey: ['restaurant', restaurantId, origin.latitude, origin.longitude],
    queryFn: () =>
      repositories.food.getRestaurant(restaurantId, { latitude: origin.latitude, longitude: origin.longitude }),
    enabled: Number.isFinite(restaurantId),
  });
  const menu = useQuery({
    queryKey: ['menu', restaurantId],
    queryFn: () => repositories.food.getMenu(restaurantId),
    enabled: Number.isFinite(restaurantId),
  });

  const r = restaurant.data as DetailRestaurant | undefined;
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const { data: foodCart } = useCart('food');
  const cartCount = (foodCart?.items ?? []).reduce((n, i) => n + i.quantity, 0);

  const openLocationSelector = useAppStore((s) => s.openLocationSelector);
  const closeLocationSelector = useAppStore((s) => s.closeLocationSelector);
  const locOpen = useAppStore((s) => s.locationSelectorOpen);

  const queryClient = useQueryClient();
  const foodSchedule = useCartStore((s) => s.foodSchedule);
  const setFoodSchedule = useCartStore((s) => s.setFoodSchedule);
  // The food cart already holds this restaurant's dishes: a chosen slot is
  // saved on the server cart too, and the cart's own slot is shown here.
  const cartHasThis = (foodCart?.items ?? []).some((i) => i.product?.restaurant_id === restaurantId);
  const serverSlot = cartHasThis ? foodCart?.scheduled_for ?? null : null;
  // The server words the cart's slot in the restaurant's timezone.
  const serverSlotLabel = cartHasThis ? foodCart?.scheduled_for_label ?? null : null;
  const scheduled =
    foodSchedule && foodSchedule.restaurantId === restaurantId
      ? foodSchedule
      : serverSlot
        ? { restaurantId, scheduledFor: serverSlot, label: serverSlotLabel || scheduleLabel(serverSlot) }
        : null;

  /* -------------------------------- state -------------------------------- */
  const [query, setQuery] = useState('');
  const [searchOpen, setSearchOpen] = useState(false);
  const [filters, setFilters] = useState<MenuFilters>(EMPTY_FILTERS);
  const [toggled, setToggled] = useState<Set<string>>(new Set());
  const [sheet, setSheet] = useState<null | 'info' | 'schedule' | 'filters' | 'menu' | 'more' | 'offers' | 'invite'>(null);
  const [scrolledPastHero, setScrolledPastHero] = useState(false);
  const [showName, setShowName] = useState(false);
  const [docked, setDocked] = useState(false);
  const [notifyOverride, setNotifyOverride] = useState<boolean | null>(null);
  // Scroll-spy: the menu section under the sticky tabs. A tapped tab owns the
  // highlight until its scroll settles, so the spy never flickers through the
  // sections the page passes on the way.
  const [activeSection, setActiveSection] = useState<string | null>(null);
  const tabScrollUntil = useRef(0);

  // Bookmark: device list, mirrored to the account for a signed-in customer.
  const saved = useIsFavouriteRestaurant(restaurantId);
  const toggleFavourite = useFavouritesStore((s) => s.toggleRestaurant);
  const setFavourite = useFavouritesStore((s) => s.setRestaurant);
  const serverFavourite = r?.is_favourite;
  useEffect(() => {
    if (isAuthenticated && typeof serverFavourite === 'boolean') setFavourite(restaurantId, serverFavourite);
  }, [isAuthenticated, serverFavourite, restaurantId, setFavourite]);

  /* ------------------------------ derived -------------------------------- */
  const open = r ? restaurantIsOpen(r) : true;
  const pureVeg = !!r && isPureVeg(r);
  const photos = useMemo(() => (r ? restaurantPhotos(r) : []), [r]);
  const heroMode = !!r && open && photos.length > 0;
  const solidTop = !heroMode || scrolledPastHero || searchOpen;
  const headerBlockH = insets.top + TOP_ROW_H;

  const slots = useMemo<ScheduleSlot[]>(() => (r ? normalizeScheduleSlots(r.schedule_slots) : []), [r]);
  // The cart echoes its slot in another ISO form ("…000000Z"); match the
  // picker's own slot by instant so the booked one shows as selected.
  const scheduledFor = scheduled?.scheduledFor ?? null;
  const selectedSlotValue = useMemo(() => {
    if (!scheduledFor) return null;
    const at = new Date(scheduledFor).getTime();
    return slots.find((sl) => new Date(sl.value).getTime() === at)?.value ?? scheduledFor;
  }, [scheduledFor, slots]);
  const canSchedule = !!r && (r.supports_scheduling === true || (r.supports_scheduling == null && slots.length > 0));
  const notifyOn = notifyOverride ?? r?.notify_subscribed === true;

  const allProducts = useMemo(
    () => (menu.data ?? []).flatMap((cat) => cat.products as DetailProduct[]),
    [menu.data]
  );
  const available = useMemo(
    () => ({
      reordered: allProducts.some(isHighlyReordered),
      spicy: allProducts.some(isSpicy),
      bestseller: allProducts.some(isBestseller),
      discounted: allProducts.some((p) => productDiscountPercent(p) !== null),
    }),
    [allProducts]
  );
  const maxOff = useMemo(
    () => allProducts.reduce((m, p) => Math.max(m, productDiscountPercent(p) ?? 0), 0),
    [allProducts]
  );

  const filterCount = activeFilterCount(filters);
  const narrowing = query.trim().length > 0 || filterCount > 0;

  const sections = useMemo<MenuSection[]>(
    () =>
      (menu.data ?? [])
        .map((cat) => ({
          key: `cat-${cat.id}`,
          title: cat.name,
          products: sortProducts(
            (cat.products as DetailProduct[]).filter((p) => matchesFilters(p, filters, query)),
            filters.sort
          ),
        }))
        .filter((sec) => sec.products.length > 0),
    [menu.data, filters, query]
  );

  // The pinned deals section (reference layout: "Items at 40% off" above the
  // menu): every discounted dish, biggest saving first. It repeats dishes from
  // their own categories, so it is left out while the list is being narrowed
  // (the "Items @ X% OFF" filter already does that job then).
  const dealsSection = useMemo<MenuSection | null>(() => {
    if (narrowing) return null;
    const deals = allProducts
      .filter((p) => p.is_available !== false && productDiscountPercent(p) !== null)
      .sort((a, b) => (productDiscountPercent(b) ?? 0) - (productDiscountPercent(a) ?? 0));
    if (deals.length === 0) return null;
    const pcts = new Set(deals.map((p) => productDiscountPercent(p)));
    const top = productDiscountPercent(deals[0]) ?? 0;
    return {
      key: DEALS_SECTION_KEY,
      title: pcts.size === 1 ? `Items at ${top}% off` : `Items at up to ${top}% off`,
      products: deals,
    };
  }, [allProducts, narrowing]);
  const menuSections = useMemo(() => (dealsSection ? [dealsSection, ...sections] : sections), [dealsSection, sections]);
  const hasCouponDetails = !!r && restaurantOffers(r).list.length > 0;

  // Sections start expanded while the restaurant takes orders (and whenever
  // the list is being narrowed), collapsed when it is closed; a tap flips one.
  const defaultExpanded = open || narrowing;
  const isExpanded = (key: string) => (toggled.has(key) ? !defaultExpanded : defaultExpanded);
  const toggleSection = (key: string) =>
    setToggled((prev) => {
      const next = new Set(prev);
      if (next.has(key)) next.delete(key);
      else next.add(key);
      return next;
    });
  const expandSection = (key: string) => {
    if (!isExpanded(key)) toggleSection(key);
  };

  const photoCaptions = useMemo(() => {
    // The server's own carousel captions win (dish name per photo).
    const items = Array.isArray(r?.photo_items) ? r.photo_items : [];
    const byServer = new Map<string, string>();
    for (const it of items) {
      if (it && typeof it.url === 'string' && typeof it.caption === 'string' && it.caption) byServer.set(it.url, it.caption);
    }
    const byImage = new Map<string, string>();
    for (const p of allProducts) {
      if (!p.image) continue;
      byImage.set(p.image, p.name);
      const resolved = imageUrl(p.image);
      if (resolved) byImage.set(resolved, p.name);
    }
    return photos.map((url) => byServer.get(url) ?? byImage.get(url) ?? byImage.get(imageUrl(url) ?? '') ?? null);
  }, [photos, allProducts, r]);

  /* ---------------------------- past orders ------------------------------ */
  const menuById = useMemo(() => {
    const map = new Map<number, Product>();
    for (const p of allProducts) map.set(p.id, p);
    return map;
  }, [allProducts]);

  /**
   * "Your Orders and Collections": this customer's most recent food order from
   * this restaurant, resolved to real menu products. Nothing is fabricated when
   * there is no order history.
   */
  const pastOrder = useQuery({
    queryKey: ['restaurant-past-order', restaurantId],
    queryFn: async () => {
      const page = await repositories.orders.getOrders({ order_type: 'food', page: 1 });
      const list = page?.data ?? [];
      const match = list.find((o) => o.restaurant_id === restaurantId && o.status !== 'CANCELLED');
      if (!match) return null;
      if (match.items && match.items.length > 0) return match;
      try {
        return await repositories.orders.getOrder(match.id);
      } catch {
        return null;
      }
    },
    enabled: Number.isFinite(restaurantId) && !!r && !menu.isLoading && isAuthenticated,
    staleTime: 60_000,
  });

  const pastItems = useMemo(() => {
    const items = pastOrder.data?.items ?? [];
    const seen = new Set<number>();
    const out: { item: OrderItem; product: Product }[] = [];
    for (const it of items) {
      if (seen.has(it.product_id)) continue;
      const product = menuById.get(it.product_id);
      if (!product || !product.is_available) continue;
      seen.add(it.product_id);
      out.push({ item: it, product });
      if (out.length >= 3) break;
    }
    return out;
  }, [pastOrder.data, menuById]);
  const showPast = pastItems.length > 0 && !narrowing;

  /* ------------------------------ actions -------------------------------- */
  const scrollToSection = (key: string) => {
    expandSection(key);
    setActiveSection(key);
    tabScrollUntil.current = Date.now() + TAB_SCROLL_GUARD_MS;
    const y = menuY.current + (sectionY.current[key] ?? 0) - headerBlockH - filterH.current;
    scrollRef.current?.scrollTo({ y: Math.max(0, y), animated: true });
  };

  // "View coupon details": open the restaurant's "Offers" sheet.
  const showCouponDetails = () => setSheet('offers');

  const scrollToMenuTop = () => {
    scrollRef.current?.scrollTo({ y: Math.max(0, filterY.current - headerBlockH), animated: false });
  };

  const onScroll = (e: NativeSyntheticEvent<NativeScrollEvent>) => {
    const y = e.nativeEvent.contentOffset.y;
    const past = y > HERO_HEIGHT - headerBlockH - SHEET_OVERLAP;
    setScrolledPastHero((cur) => (cur === past ? cur : past));
    const nameGone = y > (heroMode ? HERO_HEIGHT - headerBlockH + 40 : 70);
    setShowName((cur) => (cur === nameGone ? cur : nameGone));
    const dock = filterY.current > 0 && y >= filterY.current - headerBlockH;
    setDocked((cur) => (cur === dock ? cur : dock));

    if (Date.now() < tabScrollUntil.current || menuSections.length === 0) return;
    // The section whose heading has passed under the docked header + tabs.
    const line = y + headerBlockH + filterH.current + 1;
    let current: string | null = null;
    for (const sec of menuSections) {
      const top = sectionY.current[sec.key];
      if (top !== undefined && menuY.current + top <= line) current = sec.key;
    }
    const next = current ?? menuSections[0].key;
    setActiveSection((cur) => (cur === next ? cur : next));
  };

  const toggleFilter = (key: FilterKey) => setFilters((f) => ({ ...f, [key]: !f[key] }));

  // Slots go stale (each must stay a lead time ahead): re-read them whenever
  // the picker opens.
  const refetchRestaurant = restaurant.refetch;
  const openSchedule = useCallback(() => {
    setSheet('schedule');
    void refetchRestaurant();
  }, [refetchRestaurant]);

  // A closed restaurant only takes dishes into a scheduled cart: until a slot
  // is chosen, ADD opens the slot picker instead of a request the server
  // would refuse.
  const cartProductIds = useMemo(
    () => new Set((foodCart?.items ?? []).map((i) => i.product_id)),
    [foodCart?.items]
  );
  const addBlocked = !!r && !open && !scheduled;
  const restaurantName = r?.name;
  const onAddBlocked = useCallback(() => {
    if (canSchedule) {
      toast(`${restaurantName ?? 'This restaurant'} is closed right now. Pick a delivery slot to order.`);
      openSchedule();
    } else {
      toast(`${restaurantName ?? 'This restaurant'} is closed right now.`, 'error');
    }
  }, [canSchedule, restaurantName, openSchedule]);
  const blockedFor = (productId: number) => (addBlocked && !cartProductIds.has(productId) ? onAddBlocked : undefined);

  const notify = useMutation({
    mutationFn: (on: boolean) =>
      on ? repositories.food.notifyWhenOpen(restaurantId) : repositories.food.cancelNotifyWhenOpen(restaurantId),
    onMutate: (on) => setNotifyOverride(on),
    onSuccess: (_data, on) =>
      toast(on ? `We'll notify you when ${r?.name ?? 'the restaurant'} opens` : 'Open alert turned off'),
    onError: (err, on) => {
      setNotifyOverride(!on);
      toast(err instanceof Error ? err.message : 'Could not update the alert', 'error');
    },
  });

  const onNotify = () => {
    if (!isAuthenticated) {
      router.push({ pathname: '/auth/login', params: { redirect: `/restaurant/${restaurantId}` } } as never);
      return;
    }
    if (notify.isPending) return;
    notify.mutate(!notifyOn);
  };

  const chooseSlot = async (slot: ScheduleSlot) => {
    const previous = foodSchedule;
    setFoodSchedule({ restaurantId, scheduledFor: slot.value, label: slot.label });
    setSheet(null);
    if (cartHasThis) {
      try {
        await repositories.cart.setFoodSchedule(slot.value);
        void queryClient.invalidateQueries({ queryKey: ['cart'] });
      } catch (err) {
        setFoodSchedule(previous);
        toast(err instanceof Error ? err.message : 'Could not book that slot', 'error');
        return;
      }
    }
    toast(`Delivery scheduled for ${slot.label}`);
  };

  const clearSlot = async () => {
    setFoodSchedule(null);
    setSheet(null);
    if (serverSlot) {
      try {
        await repositories.cart.setFoodSchedule(null);
      } catch {
        toast('Could not switch the cart back to deliver now', 'error');
      }
      void queryClient.invalidateQueries({ queryKey: ['cart'] });
    }
  };

  // "Invite friends": the restaurant's web link over WhatsApp, the clipboard
  // or any other app.
  const shareRestaurant = () => setSheet('invite');

  const closeSearch = () => {
    setSearchOpen(false);
    setQuery('');
  };

  /* ------------------------------- pieces -------------------------------- */
  const tabs = menuSections.map((sec) => ({ key: sec.key, title: sec.title }));
  const currentTab = activeSection && tabs.some((t) => t.key === activeSection) ? activeSection : (tabs[0]?.key ?? null);
  const filterRow = r ? (
    <View style={styles.stickyBlock}>
      <FilterRow
        filters={filters}
        count={filterCount}
        available={available}
        maxOff={maxOff}
        pureVeg={pureVeg}
        onToggle={toggleFilter}
        onOpenSheet={() => setSheet('filters')}
      />
      {tabs.length > 0 && <SectionTabs tabs={tabs} active={currentTab} onPick={scrollToSection} />}
    </View>
  ) : null;

  const onBookmark = () => {
    const nowSaved = toggleFavourite(restaurantId);
    // Keep the cached detail in step, so a cached read never flips it back.
    queryClient.setQueriesData<DetailRestaurant>({ queryKey: ['restaurant', restaurantId] }, (old) =>
      old ? { ...old, is_favourite: nowSaved } : old
    );
    toast(nowSaved ? 'Saved to your restaurants' : 'Removed from saved restaurants', nowSaved ? 'success' : 'default');
  };

  const topBar = (
    <View pointerEvents="box-none">
      <View style={[styles.topBar, { paddingTop: insets.top }, solidTop && styles.topBarSolid, solidTop && docked && styles.topBarDocked]}>
        <View style={styles.topRow}>
          {searchOpen && r ? (
            <>
              <CircleButton onPress={closeSearch} label="Close search" dark={false}>
                <ArrowLeft size={20} color={fg(colors.ink[900])} />
              </CircleButton>
              <View style={styles.searchField}>
                <Search size={18} color={fg(colors.food[600])} />
                <TextInput
                  value={query}
                  onChangeText={setQuery}
                  autoFocus
                  placeholder={`Search in ${r.name}`}
                  placeholderTextColor={fg(colors.neutral[400])}
                  style={styles.searchInput}
                  autoCapitalize="none"
                  autoCorrect={false}
                  returnKeyType="search"
                />
                {query.length > 0 && (
                  <Pressable onPress={() => setQuery('')} hitSlop={8} accessibilityLabel="Clear search">
                    <X size={16} color={fg(colors.neutral[500])} />
                  </Pressable>
                )}
              </View>
            </>
          ) : (
            <>
              <CircleButton onPress={() => router.back()} label="Go back" dark={!solidTop}>
                <ChevronLeft size={24} color={fg(solidTop ? colors.ink[900] : '#fff')} strokeWidth={2.4} />
              </CircleButton>
              <Text numberOfLines={1} style={[styles.topName, !(showName && solidTop) && { opacity: 0 }]}>
                {r?.name ?? ''}
              </Text>
              {r && (
                <>
                  <Pressable
                    onPress={() => {
                      setSearchOpen(true);
                      scrollToMenuTop();
                    }}
                    style={[styles.searchPill, !solidTop && styles.glass]}
                    accessibilityRole="button"
                    accessibilityLabel={`Search in ${r.name}`}
                  >
                    <Search size={20} color={fg(solidTop ? colors.ink[900] : '#fff')} strokeWidth={2.2} />
                    <Text style={[styles.searchPillText, !solidTop && { color: fg('#fff') }]}>Search</Text>
                  </Pressable>
                  <CircleButton onPress={shareRestaurant} label={`Invite friends to ${r.name}`} dark={!solidTop}>
                    <UserPlus size={19} color={fg(solidTop ? colors.ink[900] : '#fff')} strokeWidth={2.2} />
                  </CircleButton>
                  <CircleButton
                    onPress={onBookmark}
                    label={saved ? `Remove ${r.name} from saved restaurants` : `Save ${r.name}`}
                    dark={!solidTop}
                    selected={saved}
                  >
                    <Bookmark
                      size={19}
                      color={fg(solidTop ? (saved ? colors.food[600] : colors.ink[900]) : '#fff')}
                      fill={saved ? (solidTop ? colors.food[600] : '#fff') : 'transparent'}
                      strokeWidth={2.2}
                    />
                  </CircleButton>
                  <CircleButton onPress={() => setSheet('more')} label="More options" dark={!solidTop}>
                    <EllipsisVertical size={20} color={fg(solidTop ? colors.ink[900] : '#fff')} />
                  </CircleButton>
                </>
              )}
            </>
          )}
        </View>
      </View>
      {docked && filterRow}
    </View>
  );

  const showClosedBar = !!r && !open;
  const bottomBar =
    r && (showClosedBar || cartCount > 0) ? (
      <View>
        {showClosedBar && (
          <View style={styles.closedBar}>
            <Pressable
              onPress={onNotify}
              style={styles.notifyBtn}
              accessibilityRole="button"
              accessibilityState={{ selected: notifyOn, busy: notify.isPending }}
              accessibilityLabel={notifyOn ? 'You will be notified. Tap to turn off' : 'Notify me when it opens'}
            >
              {notifyOn && <BellRing size={16} color={fg(colors.zGreen)} />}
              <Text style={[styles.notifyText, notifyOn && { color: fg(colors.zGreen), fontSize: 15 }]} numberOfLines={1}>
                {notifyOn ? 'You will be notified' : 'Notify me'}
              </Text>
            </Pressable>
            {canSchedule && (
              <Pressable onPress={openSchedule} style={styles.scheduleBtn} accessibilityRole="button">
                <Text style={styles.scheduleBtnText} numberOfLines={1}>
                  {scheduled ? 'Change slot' : 'Schedule for later'}
                </Text>
              </Pressable>
            )}
          </View>
        )}
        {cartCount > 0 && (
          <View style={showClosedBar ? { marginTop: 8 } : undefined}>
            <ViewCartBar type="food" />
          </View>
        )}
      </View>
    ) : undefined;

  /* -------------------------------- render ------------------------------- */
  return (
    <Screen header={null} scroll={false} overlay={topBar} bottomBar={bottomBar} bottomNav={false}>
      <StatusBar style={solidTop && getColorScheme() !== 'dark' ? 'dark' : 'light'} />
      <View style={styles.flex}>
        <ScrollView
          ref={scrollRef}
          style={styles.flex}
          showsVerticalScrollIndicator={false}
          onScroll={onScroll}
          scrollEventThrottle={16}
          keyboardShouldPersistTaps="handled"
          contentContainerStyle={[styles.scrollContent, !bottomBar && { paddingBottom: 96 + BOTTOM_NAV_SPACE }]}
        >
          <View key="head">
            {heroMode ? (
              <HeroCarousel photos={photos} captions={photoCaptions} />
            ) : (
              <View style={{ height: headerBlockH, backgroundColor: bg('#fff') }} />
            )}

            {restaurant.isLoading && (
              <View style={styles.loading}>
                <Loader />
              </View>
            )}

            {restaurant.isError && (
              <View style={styles.errorWrap}>
                <EmptyState
                  title="Restaurant not found"
                  message="This restaurant may have been removed."
                  actionLabel="Go back"
                  onAction={() => router.back()}
                />
              </View>
            )}

            {r && (
              <RestaurantHeader
                r={r}
                open={open}
                sheetStyle={heroMode}
                canSchedule={canSchedule}
                scheduledLabel={scheduled?.label ?? null}
                onOpenOffers={() => setSheet('offers')}
                onInfo={() => setSheet('info')}
                onSchedule={openSchedule}
                onLocation={() => openLocationSelector()}
              />
            )}
          </View>

          {r && (
            <View
              key="filter"
              onLayout={(e) => {
                filterY.current = e.nativeEvent.layout.y;
                filterH.current = e.nativeEvent.layout.height;
              }}
            >
              {filterRow}
            </View>
          )}

          {r && (
            <View
              key="menu"
              style={styles.menuWrap}
              onLayout={(e) => {
                menuY.current = e.nativeEvent.layout.y;
              }}
            >
              {menu.isLoading && (
                <View style={styles.menuLoading}>
                  <Loader label="Loading menu…" />
                </View>
              )}

              {showPast && (
                <View style={styles.section}>
                  <SectionHeader
                    title="Your Orders and Collections"
                    subtitle="Past customisations are pre-selected"
                    expanded={isExpanded('past')}
                    onPress={() => toggleSection('past')}
                  />
                  {isExpanded('past') &&
                    pastItems.map(({ item, product }) => (
                      <PastOrderRow
                        key={item.id}
                        item={item}
                        product={product}
                        caption={pastOrder.data?.created_at ? `You ordered ${timeAgo(pastOrder.data.created_at)}` : undefined}
                        onAddBlocked={blockedFor(product.id)}
                      />
                    ))}
                </View>
              )}

              {menuSections.map((sec) => {
                const expanded = isExpanded(sec.key);
                const isDeals = sec.key === DEALS_SECTION_KEY;
                return (
                  <View
                    key={sec.key}
                    style={styles.section}
                    onLayout={(e) => {
                      sectionY.current[sec.key] = e.nativeEvent.layout.y;
                    }}
                  >
                    <SectionHeader
                      title={sec.title}
                      count={narrowing ? sec.products.length : undefined}
                      expanded={expanded}
                      onPress={() => toggleSection(sec.key)}
                      action={isDeals && hasCouponDetails ? { label: 'View coupon details', onPress: showCouponDetails } : undefined}
                    />
                    {expanded &&
                      sec.products.map((p, i) => (
                        <DishRow
                          key={`${sec.key}-${p.id}`}
                          product={p}
                          last={i === sec.products.length - 1}
                          onAddBlocked={blockedFor(p.id)}
                        />
                      ))}
                  </View>
                );
              })}

              {!menu.isLoading && sections.length === 0 && (
                <View style={styles.noMatch}>
                  <Text style={styles.noMatchText}>
                    {narrowing ? 'No dishes match your search or filters.' : 'This restaurant has not added its menu yet.'}
                  </Text>
                  {narrowing && (
                    <Pressable
                      onPress={() => {
                        setFilters(EMPTY_FILTERS);
                        setQuery('');
                      }}
                      accessibilityRole="button"
                    >
                      <Text style={styles.noMatchReset}>Clear filters</Text>
                    </Pressable>
                  )}
                </View>
              )}

              {!menu.isLoading && <MenuFooter fssai={restaurantFssai(r)} />}
            </View>
          )}

          {r && (
            <View
              key="reviews"
              style={styles.reviews}
              onLayout={(e) => {
                reviewsY.current = e.nativeEvent.layout.y;
              }}
            >
              <OutletReviews
                kind="restaurant"
                outletId={restaurantId}
                accent={colors.food[600]}
                limit={3}
                onSeeAll={() =>
                  router.push({
                    pathname: '/reviews/[kind]/[id]',
                    params: { kind: 'restaurant', id: String(restaurantId), name: r.name },
                  } as never)
                }
              />
            </View>
          )}
        </ScrollView>

        {r && sections.length > 0 && (
          <Pressable onPress={withHaptic(() => setSheet('menu'))} style={[styles.menuFab, !bottomBar && { bottom: 16 + BOTTOM_NAV_SPACE }]} accessibilityRole="button" accessibilityLabel="Browse menu sections">
            <Utensils size={18} color={fg('#fff')} strokeWidth={2.2} />
            <Text style={styles.menuFabText}>Menu</Text>
          </Pressable>
        )}
      </View>

      {r && (
        <>
          <RestaurantInfoSheet restaurant={r} visible={sheet === 'info'} onClose={() => setSheet(null)} />
          <OffersSheet visible={sheet === 'offers'} onClose={() => setSheet(null)} offers={restaurantOffers(r).list} />
          <InviteSheet restaurant={r} visible={sheet === 'invite'} onClose={() => setSheet(null)} />
          <ScheduleSheet
            visible={sheet === 'schedule'}
            onClose={() => setSheet(null)}
            slots={slots}
            selected={selectedSlotValue}
            canDeliverNow={open}
            onConfirm={(slot) => void chooseSlot(slot)}
            onClear={() => void clearSlot()}
          />
          <FiltersSheet
            visible={sheet === 'filters'}
            onClose={() => setSheet(null)}
            value={filters}
            available={available}
            pureVeg={pureVeg}
            onApply={(f) => {
              setFilters(f);
              setSheet(null);
            }}
          />
          <MenuIndexSheet
            visible={sheet === 'menu'}
            onClose={() => setSheet(null)}
            sections={menuSections.map((sec) => ({ key: sec.key, title: sec.title, count: sec.products.length }))}
            onPick={(key) => {
              setSheet(null);
              scrollToSection(key);
            }}
          />
          <MoreSheet
            visible={sheet === 'more'}
            onClose={() => setSheet(null)}
            onInfo={() => setSheet('info')}
            onShare={shareRestaurant}
            onReviews={() => {
              setSheet(null);
              scrollRef.current?.scrollTo({ y: Math.max(0, reviewsY.current - headerBlockH), animated: true });
            }}
          />
        </>
      )}

      {/* The distance row's location picker. */}
      <LocationSelector open={locOpen} onOpenChange={(o) => (o ? openLocationSelector() : closeLocationSelector())} />
    </Screen>
  );
}

/* ================================================================== */
/* Top bar                                                             */
/* ================================================================== */

function CircleButton({
  onPress,
  label,
  dark,
  selected,
  children,
}: {
  onPress: () => void;
  label: string;
  dark: boolean;
  selected?: boolean;
  children: ReactNode;
}) {
  return (
    <Pressable
      onPress={onPress}
      style={[styles.circleBtn, dark && styles.glass]}
      hitSlop={6}
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityState={selected === undefined ? undefined : { selected }}
    >
      {children}
    </Pressable>
  );
}

/* ================================================================== */
/* Photo header                                                        */
/* ================================================================== */

/**
 * The photo header: pages through the cover and dish photos and, like the
 * home banner, moves on to the next photo by itself every few seconds. A
 * finger on the photos pauses it; it resumes a full interval after release.
 */
function HeroCarousel({ photos, captions }: { photos: string[]; captions: (string | null)[] }) {
  const { width } = useWindowDimensions();
  const [index, setIndex] = useState(0);
  const caption = captions[index] ?? null;
  const railRef = useRef<ScrollView>(null);
  const indexRef = useRef(0);
  const touchingRef = useRef(false);
  const lastTouchRef = useRef(0);

  useEffect(() => {
    if (photos.length < 2 || width <= 0) return;
    const id = setInterval(() => {
      if (touchingRef.current || Date.now() - lastTouchRef.current < HERO_AUTOPLAY_MS) return;
      const next = (indexRef.current + 1) % photos.length;
      indexRef.current = next;
      setIndex(next);
      railRef.current?.scrollTo({ x: next * width, animated: true });
    }, HERO_AUTOPLAY_MS);
    return () => clearInterval(id);
  }, [photos.length, width]);

  const onSettle = useCallback(
    (e: NativeSyntheticEvent<NativeScrollEvent>) => {
      const i = Math.min(Math.max(0, Math.round(e.nativeEvent.contentOffset.x / Math.max(1, width))), photos.length - 1);
      indexRef.current = i;
      setIndex(i);
    },
    [width, photos.length]
  );

  const pause = () => {
    touchingRef.current = true;
    lastTouchRef.current = Date.now();
  };
  const resume = () => {
    touchingRef.current = false;
    lastTouchRef.current = Date.now();
  };

  return (
    <View style={[styles.hero, { height: HERO_HEIGHT }]} testID="restaurant-photo-header">
      <ScrollView
        ref={railRef}
        horizontal
        pagingEnabled
        showsHorizontalScrollIndicator={false}
        onMomentumScrollEnd={onSettle}
        onScrollBeginDrag={pause}
        onScrollEndDrag={resume}
        onTouchStart={pause}
        onTouchEnd={resume}
        onTouchCancel={resume}
        testID="restaurant-photo-rail"
      >
        {photos.map((src, i) => (
          <ProductImage key={`${src}-${i}`} src={src} style={{ width, height: HERO_HEIGHT }} rounded={false} />
        ))}
      </ScrollView>
      <LinearGradient pointerEvents="none" colors={bgStops(['rgba(0,0,0,0.45)', 'rgba(0,0,0,0)'])} style={styles.heroTopScrim} />
      <LinearGradient pointerEvents="none" colors={bgStops(['rgba(0,0,0,0)', 'rgba(0,0,0,0.55)'])} style={styles.heroBottomScrim} />
      <View pointerEvents="none" style={styles.heroFoot}>
        {caption ? (
          <View style={styles.heroCaptionRow}>
            <Text style={styles.heroCaption} numberOfLines={1}>
              {caption}
            </Text>
            <ChevronRight size={14} color={fg('rgba(255,255,255,0.9)')} />
          </View>
        ) : null}
        {photos.length > 1 && (
          <View style={styles.dots} accessibilityLabel={`Photo ${index + 1} of ${photos.length}`} testID="restaurant-photo-dots">
            {photos.map((src, i) => (
              <View key={`${src}-dot-${i}`} style={[styles.dot, i === index && styles.dotOn]} />
            ))}
          </View>
        )}
      </View>
    </View>
  );
}

/* ================================================================== */
/* Header block                                                        */
/* ================================================================== */

function RestaurantHeader({
  r,
  open,
  sheetStyle,
  canSchedule,
  scheduledLabel,
  onOpenOffers,
  onInfo,
  onSchedule,
  onLocation,
}: {
  r: DetailRestaurant;
  open: boolean;
  sheetStyle: boolean;
  canSchedule: boolean;
  scheduledLabel: string | null;
  onOpenOffers: () => void;
  onInfo: () => void;
  onSchedule: () => void;
  onLocation: () => void;
}) {
  const rating = ratingValue(r);
  const countLabel = ratingCountLabel(r);
  const place = distanceLocalityLabel(r) || r.address || '';
  const eta = etaRangeLabel(r);
  const chips = (r.feature_chips ?? []).filter((c) => typeof c === 'string' && c.trim().length > 0);
  const soon = open ? closingSoonMinutes(r) : null;
  const notDelivering = open && r.delivering === false;
  const offers = restaurantOffers(r);
  const fssai = restaurantFssai(r);

  return (
    <View style={[styles.panel, sheetStyle && styles.panelSheet]}>
      {sheetStyle && <View style={styles.grabber} />}

      {isPureVeg(r) && (
        <View style={styles.vegBadge}>
          <View style={styles.vegLeaf}>
            <Leaf size={10} color={fg('#fff')} fill="#fff" />
          </View>
          <Text style={styles.vegBadgeText}>Pure Veg</Text>
        </View>
      )}

      <View style={styles.nameRow}>
        <Text style={styles.name} accessibilityRole="header">
          {/* Non-breaking space: the info icon wraps together with the last word. */}
          {r.name}{'\u00A0'}
          <View style={styles.infoInline}>
            <Pressable onPress={onInfo} hitSlop={10} accessibilityRole="button" accessibilityLabel="Restaurant info">
              <Info size={22} color={fg(colors.ink[800])} strokeWidth={2} />
            </Pressable>
          </View>
        </Text>
        <View style={styles.ratingBlock}>
          <View style={[styles.ratingPill, (!open || !rating) && styles.ratingPillMuted]}>
            <View style={styles.ratingStar}>
              <Star size={10} color={fg(open && rating ? colors.zGreen : colors.neutral[400])} fill={open && rating ? colors.zGreen : colors.neutral[400]} />
            </View>
            <Text style={styles.ratingPillText}>{rating ?? 'New'}</Text>
          </View>
          {countLabel && (
            <View style={styles.ratingCount}>
              <Text style={styles.ratingCountText}>{countLabel}</Text>
              <DashedLine color={fg(colors.neutral[400])} />
            </View>
          )}
        </View>
      </View>

      {fssai ? (
        <Text style={styles.fssaiLine} testID="restaurant-fssai">
          FSSAI Lic. No. {fssai}
        </Text>
      ) : null}

      {place ? (
        <Pressable onPress={onLocation} style={styles.metaRow} accessibilityRole="button" accessibilityLabel="Change delivery location">
          <MapPin size={17} color={fg(colors.ink[700])} />
          <Text style={styles.metaText} numberOfLines={1}>
            {place}
          </Text>
        </Pressable>
      ) : null}

      {open ? (
        <Pressable onPress={canSchedule ? onSchedule : undefined} disabled={!canSchedule} style={styles.metaRow} accessibilityRole={canSchedule ? 'button' : undefined}>
          <Zap size={17} color={fg(colors.zGreen)} fill={colors.zGreen} />
          <Text style={styles.metaText} numberOfLines={1}>
            {eta ? <Text style={styles.etaGreen}>{eta}</Text> : null}
            {canSchedule ? `${eta ? ' · ' : ''}${scheduledLabel ? `Scheduled for ${scheduledLabel}` : 'Schedule for later'}` : eta ? '' : 'Delivery time unavailable'}
          </Text>
          {canSchedule && <ChevronDown size={18} color={fg(colors.neutral[500])} />}
        </Pressable>
      ) : canSchedule ? (
        <Pressable onPress={onSchedule} style={styles.metaRow} accessibilityRole="button">
          <CalendarClock size={17} color={fg(colors.ink[700])} />
          <Text style={styles.metaText} numberOfLines={1}>
            {scheduledLabel ? `Scheduled for ${scheduledLabel}` : 'Schedule your order'}
          </Text>
          <ChevronDown size={18} color={fg(colors.neutral[500])} />
        </Pressable>
      ) : null}

      {chips.length > 0 && (
        <ScrollView horizontal showsHorizontalScrollIndicator={false} style={styles.featureScroll} contentContainerStyle={styles.featureChips}>
          {chips.map((chip) => (
            <View key={chip} style={styles.featureChip}>
              <Check size={15} color={fg(colors.zGreen)} strokeWidth={2.6} />
              <Text style={styles.featureChipText}>{chip}</Text>
            </View>
          ))}
        </ScrollView>
      )}

      {!open ? (
        <StatusBanner tone="closed" tag="CLOSED RIGHT NOW" text={closedBannerText(r)} />
      ) : soon !== null ? (
        <StatusBanner tone="soon" tag="CLOSING SOON" text={`Hurry up! Restaurant closes in ${soon} minute${soon === 1 ? '' : 's'}`} />
      ) : notDelivering ? (
        <StatusBanner tone="off" tag="NOT DELIVERING" text="This restaurant is not delivering to your location right now." />
      ) : null}

      {offers.best && (
        <View style={styles.offersBlock}>
          <View style={styles.hairline} />
          <Pressable
            onPress={offers.list.length > 0 ? onOpenOffers : undefined}
            disabled={offers.list.length === 0}
            style={styles.offerRow}
            accessibilityRole="button"
            accessibilityLabel={offers.list.length > 0 ? `${offers.best}. View ${offers.list.length} offers` : undefined}
          >
            <OfferBadge size={20} />
            <Text style={styles.offerText} numberOfLines={1}>
              {offers.best}
            </Text>
            {offers.list.length > 0 && offers.count > 0 && (
              <View style={styles.offerCount}>
                <Text style={styles.offerCountText}>
                  {offers.count} offer{offers.count === 1 ? '' : 's'}
                </Text>
                <ChevronDown size={16} color={fg(colors.neutral[500])} />
              </View>
            )}
          </Pressable>
        </View>
      )}
    </View>
  );
}

/** Standard menu disclaimers shown under every restaurant menu. */
const MENU_DISCLAIMERS = [
  'Menu items, nutritional information and prices are set directly by the restaurant.',
  'Nutritional information values are indicative, per serving, and may vary with ingredients, portion size and customisations.',
  'Additional taxes and charges, including platform fee, delivery and packaging charges, may apply on the cart.',
  'Packaging charges are decided and charged by the restaurant.',
];

/**
 * End of the menu: the standard disclaimers and, when the restaurant has one
 * on file, its FSSAI licence ("fssai" set as text, not the official logo).
 */
function MenuFooter({ fssai }: { fssai: string | null }) {
  return (
    <View style={styles.footer} testID="menu-footer">
      {MENU_DISCLAIMERS.map((line) => (
        <View key={line} style={styles.footerItem}>
          <Text style={styles.footerBullet}>•</Text>
          <Text style={styles.footerText}>{line}</Text>
        </View>
      ))}
      {fssai ? (
        <View style={styles.fssaiBlock} accessibilityLabel={`FSSAI licence number ${fssai}`}>
          <Text style={styles.fssaiMark}>fssai</Text>
          <Text style={styles.fssaiNo}>Lic. No. {fssai}</Text>
        </View>
      ) : null}
    </View>
  );
}

const BANNER_TONES = {
  closed: { bg: '#fdf0e6', tag: '#c8561c', string: '#e8b28c' },
  soon: { bg: '#fdf6d6', tag: '#d49b07', string: '#e9d27e' },
  off: { bg: colors.ink[50], tag: colors.neutral[500], string: colors.neutral[300] },
} as const;

function StatusBanner({ tone, tag, text }: { tone: keyof typeof BANNER_TONES; tag: string; text: string }) {
  const t = BANNER_TONES[tone];
  return (
    <View style={[styles.banner, { backgroundColor: bg(t.bg) }]} accessibilityRole="summary">
      <View style={styles.flex}>
        <View style={styles.tagWrap}>
          <View style={[styles.tagString, { left: 10, backgroundColor: bg(t.string) }]} />
          <View style={[styles.tagString, { right: 10, backgroundColor: bg(t.string) }]} />
          <View style={[styles.tag, { backgroundColor: bg(t.tag) }]}>
            <Text style={styles.tagText}>{tag}</Text>
          </View>
        </View>
        <Text style={styles.bannerText}>{text}</Text>
      </View>
      <AlarmClockArt size={52} />
    </View>
  );
}

/* ================================================================== */
/* Filter chips                                                        */
/* ================================================================== */

function FilterRow({
  filters,
  count,
  available,
  maxOff,
  pureVeg,
  onToggle,
  onOpenSheet,
}: {
  filters: MenuFilters;
  count: number;
  available: { reordered: boolean; spicy: boolean; discounted: boolean };
  maxOff: number;
  /** Pure-veg kitchen: only the Veg indicator, there is nothing non-veg to filter. */
  pureVeg: boolean;
  onToggle: (key: FilterKey) => void;
  onOpenSheet: () => void;
}) {
  return (
    <View style={styles.filterBar}>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} keyboardShouldPersistTaps="always" contentContainerStyle={styles.filterChips}>
        <Chip active={count > 0} onPress={onOpenSheet} label={count > 0 ? `Filters (${count})` : 'Filters'} a11y="Filters">
          <SlidersHorizontal size={15} color={fg(colors.ink[800])} />
        </Chip>
        <Chip active={filters.veg} onPress={() => onToggle('veg')} label="Veg" removable>
          <VegIcon size={16} />
        </Chip>
        {!pureVeg && (
          <Chip active={filters.nonveg} onPress={() => onToggle('nonveg')} label="Non-veg" removable>
            <NonVegIcon size={16} />
          </Chip>
        )}
        {available.reordered && (
          <Chip active={filters.reordered} onPress={() => onToggle('reordered')} label="Highly reordered" removable>
            <Repeat size={15} color={fg(colors.food[600])} strokeWidth={2.6} />
          </Chip>
        )}
        {available.spicy && (
          <Chip active={filters.spicy} onPress={() => onToggle('spicy')} label="Spicy" removable>
            <ChilliIcon size={17} />
          </Chip>
        )}
        {available.discounted && maxOff > 0 && (
          <Chip active={filters.discounted} onPress={() => onToggle('discounted')} label={`Items @ ${maxOff}% OFF`} removable>
            <OfferBadge size={17} />
          </Chip>
        )}
      </ScrollView>
    </View>
  );
}

/**
 * The menu's section tabs, docked with the filter chips under the top bar.
 * The active tab follows the section in view (scroll-spy) and is scrolled into
 * sight in this strip; tapping a tab jumps the menu to that section.
 */
function SectionTabs({
  tabs,
  active,
  onPick,
}: {
  tabs: { key: string; title: string }[];
  active: string | null;
  onPick: (key: string) => void;
}) {
  const stripRef = useRef<ScrollView>(null);
  const tabX = useRef<Record<string, number>>({});

  useEffect(() => {
    if (!active) return;
    const x = tabX.current[active];
    if (x !== undefined) stripRef.current?.scrollTo({ x: Math.max(0, x - 24), animated: true });
  }, [active]);

  return (
    <ScrollView
      ref={stripRef}
      horizontal
      showsHorizontalScrollIndicator={false}
      keyboardShouldPersistTaps="always"
      contentContainerStyle={styles.tabs}
      accessibilityRole="tablist"
      testID="menu-section-tabs"
    >
      {tabs.map((tab) => {
        const on = tab.key === active;
        return (
          <Pressable
            key={tab.key}
            onPress={() => onPick(tab.key)}
            onLayout={(e) => {
              tabX.current[tab.key] = e.nativeEvent.layout.x;
            }}
            style={[styles.tab, on && styles.tabOn]}
            accessibilityRole="tab"
            accessibilityLabel={`Jump to ${tab.title}`}
            accessibilityState={{ selected: on }}
          >
            <Text style={[styles.tabText, on && styles.tabTextOn]} numberOfLines={1}>
              {tab.title}
            </Text>
          </Pressable>
        );
      })}
    </ScrollView>
  );
}

function Chip({
  active,
  onPress,
  label,
  a11y,
  removable = false,
  children,
}: {
  active: boolean;
  onPress: () => void;
  label: string;
  a11y?: string;
  removable?: boolean;
  children: ReactNode;
}) {
  const isFilters = a11y === 'Filters';
  return (
    <Pressable
      // Filters, Veg and Non-veg (and the other menu chips) tap-vibrate like
      // the Menu button and the home Filters / Veg mode.
      onPress={withHaptic(onPress)}
      style={[styles.chip, active && styles.chipOn]}
      accessibilityRole="button"
      accessibilityLabel={a11y ?? label}
      accessibilityState={{ selected: active }}
    >
      {children}
      <Text style={styles.chipText}>{label}</Text>
      {isFilters ? <Caret size={11} color={fg(colors.ink[800])} /> : null}
      {removable && active ? <X size={14} color={fg(colors.ink[700])} /> : null}
    </Pressable>
  );
}

/* ================================================================== */
/* Menu                                                                */
/* ================================================================== */

function SectionHeader({
  title,
  subtitle,
  count,
  expanded,
  onPress,
  action,
}: {
  title: string;
  subtitle?: string;
  count?: number;
  expanded: boolean;
  onPress: () => void;
  /** A link under the title, e.g. the deals section's "View coupon details". */
  action?: { label: string; onPress: () => void };
}) {
  return (
    <Pressable onPress={onPress} style={styles.sectionHead} accessibilityRole="button" accessibilityState={{ expanded }} accessibilityLabel={title}>
      <View style={styles.flex}>
        <Text style={styles.sectionTitle}>
          {title}
          {count !== undefined ? <Text style={styles.sectionCount}>{`  (${count})`}</Text> : null}
        </Text>
        {subtitle ? <Text style={styles.sectionSub}>{subtitle}</Text> : null}
        {action ? (
          <Pressable onPress={action.onPress} hitSlop={8} accessibilityRole="link" accessibilityLabel={action.label} style={styles.sectionAction}>
            <Text style={styles.sectionActionText}>{action.label}</Text>
          </Pressable>
        ) : null}
      </View>
      <Caret up={expanded} size={14} color={fg(colors.ink[800])} />
    </Pressable>
  );
}

/**
 * One row of "Your Orders and Collections": the dish photo with its food mark,
 * the live price with the struck original and off-label, the relative order
 * caption, and the ADD pill for the same product.
 */
function PastOrderRow({
  item,
  product,
  caption,
  onAddBlocked,
}: {
  item: OrderItem;
  product: Product;
  caption?: string;
  onAddBlocked?: () => void;
}) {
  const off = discountPercent(product);
  const compare =
    product.compare_at_price && parseFloat(product.compare_at_price) > parseFloat(product.price)
      ? formatINR(product.compare_at_price)
      : null;

  return (
    <View style={styles.pastRow}>
      <View style={styles.pastThumb}>
        <ProductImage src={item.product_image ?? product.image} style={styles.pastThumbImg} rounded={false} />
        <View style={styles.pastMark}>
          <FoodMark isVeg={product.is_veg} size={14} />
        </View>
      </View>
      <View style={styles.flex}>
        <Text numberOfLines={1} style={styles.pastName}>
          {product.name}
        </Text>
        <View style={styles.pastPriceRow}>
          <Text style={styles.pastPrice}>{formatINR(product.price)}</Text>
          {compare ? <Text style={styles.pastCompare}>{compare}</Text> : null}
        </View>
        {off !== null && product.is_available ? <Text style={styles.pastOff}>{off}% OFF</Text> : null}
        {caption ? <Text style={styles.pastCaption}>{caption}</Text> : null}
      </View>
      <GuardedAdd product={product} size="add" onBlocked={onAddBlocked} />
    </View>
  );
}

/* ================================================================== */
/* Styles                                                              */
/* ================================================================== */

const styles = themedStyles({
  flex: { flex: 1 },
  scrollContent: { paddingBottom: 96, backgroundColor: colors.ink[50] },
  loading: { paddingVertical: 80, alignItems: 'center', backgroundColor: '#fff' },
  errorWrap: { padding: 16, backgroundColor: '#fff' },

  /* top bar */
  topBar: { backgroundColor: 'transparent' },
  topBarSolid: { backgroundColor: '#fff' },
  topBarDocked: { borderBottomWidth: 0 },
  topRow: { height: TOP_ROW_H, flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 16 },
  circleBtn: {
    width: 40,
    height: 40,
    borderRadius: 20,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: colors.ink[100],
  },
  glass: { backgroundColor: 'rgba(16,14,10,0.42)', borderColor: 'transparent' },
  topName: { flex: 1, minWidth: 0, fontFamily: 'Outfit_700Bold', fontSize: 16, color: colors.ink[900] },
  searchPill: {
    height: 40,
    borderRadius: 20,
    paddingHorizontal: 14,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: colors.ink[100],
  },
  searchPillText: { fontFamily: 'Outfit_600SemiBold', fontSize: 15, color: colors.ink[900] },
  searchField: {
    flex: 1,
    height: 44,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: colors.ink[100],
    backgroundColor: '#fff',
    paddingHorizontal: 12,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
  },
  searchInput: { flex: 1, fontFamily: 'Outfit_500Medium', fontSize: 15, color: colors.ink[900], paddingVertical: 8 },

  /* hero */
  hero: { backgroundColor: colors.ink[900], overflow: 'hidden' },
  heroTopScrim: { position: 'absolute', top: 0, left: 0, right: 0, height: 150 },
  heroBottomScrim: { position: 'absolute', bottom: 0, left: 0, right: 0, height: 150 },
  heroFoot: { position: 'absolute', left: 16, right: 16, bottom: SHEET_OVERLAP + 14, alignItems: 'center', gap: 10 },
  heroCaptionRow: { flexDirection: 'row', alignItems: 'center', gap: 4, maxWidth: '90%' },
  heroCaption: { fontFamily: 'Outfit_500Medium', fontSize: 15, color: 'rgba(255,255,255,0.92)' },
  dots: { flexDirection: 'row', gap: 4, alignItems: 'center' },
  dot: { width: 6, height: 6, borderRadius: 3, backgroundColor: 'rgba(255,255,255,0.45)' },
  dotOn: { backgroundColor: '#fff', width: 7, height: 7, borderRadius: 3.5 },

  /* header block */
  panel: { backgroundColor: '#fff', paddingHorizontal: 16, paddingTop: 6, paddingBottom: 6, marginBottom: 8 },
  panelSheet: { marginTop: -SHEET_OVERLAP, borderTopLeftRadius: 24, borderTopRightRadius: 24, paddingTop: 10 },
  grabber: { alignSelf: 'center', width: 40, height: 4, borderRadius: 2, backgroundColor: colors.ink[100], marginBottom: 14 },
  vegBadge: {
    alignSelf: 'flex-start',
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    backgroundColor: colors.zGreenSoft,
    borderRadius: 6,
    paddingLeft: 5,
    paddingRight: 8,
    paddingVertical: 3,
    marginBottom: 8,
  },
  vegLeaf: { width: 14, height: 14, borderRadius: 7, backgroundColor: colors.zGreen, alignItems: 'center', justifyContent: 'center' },
  vegBadgeText: { fontFamily: 'Outfit_600SemiBold', fontSize: 12, color: colors.zGreen },
  nameRow: { flexDirection: 'row', alignItems: 'flex-start', gap: 12 },
  name: { flex: 1, fontFamily: 'Outfit_800ExtraBold', fontSize: 24, lineHeight: 30, letterSpacing: -0.4, color: colors.ink[900] },
  infoInline: { transform: [{ translateY: 3 }] },
  ratingBlock: { alignItems: 'center', paddingTop: 4 },
  ratingPill: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
    backgroundColor: colors.zGreen,
    borderRadius: 8,
    paddingLeft: 4,
    paddingRight: 8,
    paddingVertical: 3,
  },
  ratingPillMuted: { backgroundColor: '#8f939b' },
  ratingStar: { width: 15, height: 15, borderRadius: 7.5, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center' },
  ratingPillText: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: '#fff' },
  ratingCount: { marginTop: 4, alignItems: 'stretch' },
  ratingCountText: { fontFamily: 'Outfit_500Medium', fontSize: 12, color: colors.neutral[500], marginBottom: 1 },
  metaRow: { marginTop: 7, flexDirection: 'row', alignItems: 'center', gap: 8 },
  metaText: { flexShrink: 1, fontFamily: 'Outfit_400Regular', fontSize: 14, color: colors.ink[800] },
  etaGreen: { fontFamily: 'Outfit_600SemiBold', color: colors.zGreen },
  featureScroll: { marginTop: 12, marginHorizontal: -16 },
  featureChips: { paddingHorizontal: 16, gap: 10 },
  featureChip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    backgroundColor: '#f3f4f6',
    borderRadius: 999,
    paddingHorizontal: 12,
    paddingVertical: 6,
  },
  featureChipText: { fontFamily: 'Outfit_400Regular', fontSize: 14, color: colors.ink[700] },

  banner: { marginTop: 14, borderRadius: 14, paddingLeft: 14, paddingRight: 12, paddingBottom: 13, flexDirection: 'row', alignItems: 'center', gap: 10 },
  tagWrap: { alignSelf: 'flex-start', marginTop: 11 },
  tagString: { position: 'absolute', top: -11, width: 1.5, height: 11 },
  tag: { borderRadius: 4, paddingHorizontal: 6, paddingVertical: 3 },
  tagText: { fontFamily: 'Outfit_700Bold', fontSize: 10.5, letterSpacing: 0.3, color: '#fff' },
  bannerText: { marginTop: 11, fontFamily: 'Outfit_400Regular', fontSize: 14, lineHeight: 19, color: colors.ink[800] },

  offersBlock: { marginTop: 16 },
  hairline: { height: 1, backgroundColor: colors.ink[100] },
  offerRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 14 },
  offerText: { flex: 1, fontFamily: 'Outfit_500Medium', fontSize: 15, color: colors.ink[800] },
  offerCount: { flexDirection: 'row', alignItems: 'center', gap: 3 },
  offerCountText: { fontFamily: 'Outfit_500Medium', fontSize: 14, color: colors.neutral[500] },
  fssaiLine: { marginTop: 4, fontFamily: 'Outfit_500Medium', fontSize: 12.5, color: colors.neutral[500] },

  /* menu footer: disclaimers + FSSAI licence */
  footer: { backgroundColor: colors.ink[50], paddingHorizontal: 16, paddingTop: 18, paddingBottom: 24, gap: 8 },
  footerItem: { flexDirection: 'row', gap: 8 },
  footerBullet: { fontFamily: 'Outfit_700Bold', fontSize: 13, lineHeight: 19, color: colors.neutral[500] },
  footerText: { flex: 1, fontFamily: 'Outfit_400Regular', fontSize: 13, lineHeight: 19, color: colors.neutral[700] },
  fssaiBlock: { marginTop: 14 },
  fssaiMark: { fontFamily: 'Outfit_700Bold', fontStyle: 'italic', fontSize: 22, letterSpacing: 0.5, color: colors.neutral[500] },
  fssaiNo: { marginTop: 2, fontFamily: 'Outfit_500Medium', fontSize: 13, color: colors.neutral[500] },

  /* filters + section tabs (docked together under the top bar) */
  stickyBlock: {
    backgroundColor: '#fff',
    borderBottomWidth: 1,
    borderBottomColor: colors.ink[100],
  },
  filterBar: {
    backgroundColor: '#fff',
    paddingVertical: 10,
  },
  tabs: { paddingHorizontal: 12, gap: 4, alignItems: 'flex-end' },
  tab: { paddingHorizontal: 10, paddingTop: 4, paddingBottom: 9, borderBottomWidth: 2.5, borderBottomColor: 'transparent' },
  tabOn: { borderBottomColor: colors.food[600] },
  tabText: { fontFamily: 'Outfit_600SemiBold', fontSize: 14, color: colors.neutral[500] },
  tabTextOn: { color: colors.food[600] },
  filterChips: { paddingHorizontal: 16, gap: 10, alignItems: 'center' },
  chip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    height: 36,
    paddingHorizontal: 11,
    borderRadius: 10,
    borderWidth: 1,
    borderColor: colors.ink[100],
    backgroundColor: '#fff',
  },
  chipOn: { backgroundColor: colors.food[50], borderColor: colors.food[300] },
  chipText: { fontFamily: 'Outfit_600SemiBold', fontSize: 14, color: colors.ink[800] },

  /* menu */
  menuWrap: { paddingTop: 8 },
  menuLoading: { backgroundColor: '#fff', paddingVertical: 24 },
  section: { backgroundColor: '#fff', marginBottom: 8 },
  sectionHead: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 16, paddingVertical: 17 },
  sectionTitle: { fontFamily: 'Outfit_800ExtraBold', fontSize: 18, color: colors.ink[900] },
  sectionCount: { fontFamily: 'Outfit_500Medium', fontSize: 14, color: colors.neutral[500] },
  sectionSub: { marginTop: 2, fontFamily: 'Outfit_400Regular', fontSize: 13, color: colors.neutral[500] },
  sectionAction: { marginTop: 4, alignSelf: 'flex-start' },
  sectionActionText: {
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 13,
    color: colors.food[600],
    textDecorationLine: 'underline',
    textDecorationStyle: 'dashed',
  },
  noMatch: { backgroundColor: '#fff', paddingVertical: 48, alignItems: 'center', gap: 10 },
  noMatchText: { fontFamily: 'Outfit_400Regular', fontSize: 14, color: colors.neutral[500] },
  noMatchReset: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: colors.food[600] },
  /* A clear grey gap after the last dishes, then the reviews block. */
  reviews: { backgroundColor: '#fff', marginTop: 16, paddingHorizontal: 16, paddingTop: 20, paddingBottom: 24 },

  menuFab: {
    position: 'absolute',
    right: 16,
    bottom: 16,
    height: 48,
    paddingHorizontal: 16,
    borderRadius: 14,
    backgroundColor: colors.zDark,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    shadowColor: '#000',
    shadowOpacity: 0.25,
    shadowRadius: 10,
    shadowOffset: { width: 0, height: 4 },
    elevation: 6,
  },
  menuFabText: { fontFamily: 'Outfit_700Bold', fontSize: 16, color: '#fff' },

  /* closed action bar */
  closedBar: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  notifyBtn: { flex: 1, height: 52, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6 },
  notifyText: { fontFamily: 'Outfit_700Bold', fontSize: 17, color: colors.food[600] },
  scheduleBtn: { flex: 1.25, height: 52, borderRadius: 14, backgroundColor: colors.food[600], alignItems: 'center', justifyContent: 'center', paddingHorizontal: 12 },
  scheduleBtnText: { fontFamily: 'Outfit_700Bold', fontSize: 17, color: '#fff' },

  /* past orders */
  pastRow: { flexDirection: 'row', gap: 14, paddingHorizontal: 16, paddingVertical: 12, alignItems: 'center' },
  pastThumb: { width: 64, height: 64 },
  pastThumbImg: { width: 64, height: 64, borderRadius: 14 },
  pastMark: { position: 'absolute', top: 4, left: 4 },
  pastName: { fontFamily: 'Outfit_600SemiBold', fontSize: 15, color: colors.ink[900] },
  pastPriceRow: { marginTop: 2, flexDirection: 'row', alignItems: 'baseline', gap: 8 },
  pastPrice: { fontFamily: 'Outfit_700Bold', fontSize: 14, color: colors.ink[900] },
  pastCompare: { fontFamily: 'Outfit_500Medium', fontSize: 13, color: colors.neutral[400], textDecorationLine: 'line-through' },
  pastOff: { marginTop: 2, fontFamily: 'Outfit_700Bold', fontSize: 13, color: colors.zInfo },
  pastCaption: { marginTop: 4, fontFamily: 'Outfit_400Regular', fontSize: 13, color: colors.neutral[500] },
});
