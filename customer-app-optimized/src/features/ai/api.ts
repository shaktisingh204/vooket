/**
 * AI layer client (contract C12).
 *
 *   GET  /ai/recommendations?vertical=food|grocery -> { items, reason }
 *   GET  /ai/suggestions                           -> cards
 *   POST /ai/assistant { message, context? }       -> { reply, items?, actions? }
 *   POST /ai/events { type, entity_type, entity_id, meta? }
 *   GET  /ai/cart-suggestions?cart_type=          -> { items, reason, source }
 *   GET  /ai/offers?service=|cart_type=           -> { offers }
 *   GET  /ai/ride-suggestions?latitude=&longitude= -> { suggestions }
 *   GET  /ai/delivery-timing?store_id=            -> { timing }
 *
 * The backend for these is evolving, so every response is normalised
 * defensively and an endpoint that answers 404/403/501/503 is remembered as
 * unavailable for the rest of the session — the UI then hides that surface
 * instead of showing errors.
 */
import { ApiError, apiClient } from '@/shared/services/client';
import type { Product, Restaurant, Store } from '@/shared/types/catalog';
import { asMealPeriod, reportMealPeriodEnd, type MealPeriod } from './mealPeriod';

export type AiVertical = 'food' | 'grocery';
export type AiEndpoint =
  | 'recommendations'
  | 'suggestions'
  | 'assistant'
  | 'events'
  | 'replenishment'
  | 'cartSuggestions'
  | 'offers'
  | 'rideSuggestions'
  | 'deliveryTiming';

/* ------------------------------------------------------------------ */
/* Availability                                                        */
/* ------------------------------------------------------------------ */

const disabled = new Set<AiEndpoint>();
const listeners = new Set<() => void>();

/** Status codes that mean "this AI surface does not exist / is switched off". */
export function isFeatureOffError(error: unknown): boolean {
  return error instanceof ApiError && [403, 404, 405, 501, 503].includes(error.status);
}

export function markAiUnavailable(endpoint: AiEndpoint): void {
  if (disabled.has(endpoint)) return;
  disabled.add(endpoint);
  listeners.forEach((l) => l());
}

export function isAiAvailable(endpoint: AiEndpoint): boolean {
  return !disabled.has(endpoint);
}

export function subscribeAiAvailability(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/** Run a request; a feature-off status marks the endpoint and resolves `null`. */
async function guarded<T>(endpoint: AiEndpoint, run: () => Promise<T>): Promise<T | null> {
  if (disabled.has(endpoint)) return null;
  try {
    return await run();
  } catch (error) {
    if (isFeatureOffError(error)) {
      markAiUnavailable(endpoint);
      return null;
    }
    throw error;
  }
}

/* ------------------------------------------------------------------ */
/* Normalisation                                                       */
/* ------------------------------------------------------------------ */

export type AiItem =
  | { kind: 'product'; key: string; product: Product; reason?: string | null }
  | { kind: 'restaurant'; key: string; restaurant: Restaurant; reason?: string | null }
  | { kind: 'store'; key: string; store: Store; reason?: string | null };

export interface AiAction {
  key: string;
  label: string;
  type: string;
  route: string | null;
  query?: string | null;
  /**
   * Backend `add_to_cart` actions carry the product ids to add. These are run
   * against the products already shown with the action (reply items / card
   * items) instead of being routed: the product screen can only render a
   * product that was carried to it.
   */
  productIds?: number[];
}

export interface AiSuggestionCard {
  key: string;
  title: string;
  body: string | null;
  image: string | null;
  action: AiAction | null;
  items: AiItem[];
  /** "meal_time" cards: the meal the picks are for (breakfast / lunch / snacks / dinner). */
  mealPeriod: MealPeriod | null;
  /** False when too few dishes fit the meal and popular dishes are shown. */
  matchedMeal: boolean;
}

type Obj = Record<string, unknown>;
const isObj = (v: unknown): v is Obj => !!v && typeof v === 'object' && !Array.isArray(v);
const str = (v: unknown): string | null => (typeof v === 'string' && v.trim() ? v : typeof v === 'number' ? String(v) : null);
const num = (v: unknown): number | null => {
  const n = typeof v === 'number' ? v : typeof v === 'string' ? Number(v) : NaN;
  return Number.isFinite(n) && n > 0 ? n : null;
};

function arrayOf(value: unknown, ...keys: string[]): unknown[] {
  if (Array.isArray(value)) return value;
  if (!isObj(value)) return [];
  for (const k of keys) {
    const inner = value[k];
    if (Array.isArray(inner)) return inner;
    if (isObj(inner) && Array.isArray(inner.data)) return inner.data;
  }
  return [];
}

/** Turn one raw recommendation row into a typed, renderable item. */
export function normalizeAiItem(raw: unknown, index = 0): AiItem | null {
  if (!isObj(raw)) return null;
  // Backend products carry their reason as recommendation_reason.
  const reason = str(raw.reason) ?? str(raw.recommendation_reason) ?? str(raw.message) ?? null;
  const declared = (str(raw.entity_type) ?? str(raw.kind) ?? str(raw.item_type) ?? '').toLowerCase();

  // Wrapped shapes: { product: {...} }, { restaurant: {...} }, { store: {...} }, { entity: {...} }
  const wrapped =
    (isObj(raw.product) && ['product', raw.product] as const) ||
    (isObj(raw.restaurant) && !num(raw.price) && ['restaurant', raw.restaurant] as const) ||
    (isObj(raw.store) && !num(raw.price) && ['store', raw.store] as const) ||
    (isObj(raw.entity) && [declared || 'product', raw.entity] as const) ||
    null;

  let kind: string;
  let entity: Obj;
  if (wrapped) {
    kind = wrapped[0];
    entity = wrapped[1] as Obj;
  } else {
    entity = raw;
    const t = declared || (str(raw.type) ?? '').toLowerCase();
    if (t === 'restaurant' || t === 'store' || t === 'product') kind = t;
    else if ('price' in raw) kind = 'product';
    else if ('cuisine_type' in raw || 'avg_delivery_time_min' in raw) kind = 'restaurant';
    else if ('store_type' in raw || 'delivery_radius_km' in raw) kind = 'store';
    else kind = 'product';
  }

  const id = num(entity.id);
  const name = str(entity.name);
  if (!id || !name) return null;
  const key = `${kind}-${id}-${index}`;

  if (kind === 'restaurant') {
    return { kind, key, reason, restaurant: { is_open: true, rating: '0', ...entity } as unknown as Restaurant };
  }
  if (kind === 'store') {
    return { kind, key, reason, store: { is_open: true, rating: '0', ...entity } as unknown as Store };
  }
  const product = {
    is_available: true,
    is_active: true,
    compare_at_price: null,
    image: null,
    images: null,
    is_veg: null,
    min_order_qty: 1,
    max_order_qty: null,
    ...entity,
    price: str(entity.price) ?? '0',
  } as unknown as Product;
  if (!product.type) {
    (product as { type: Product['type'] }).type = product.restaurant_id ? 'food' : 'grocery';
  }
  return { kind: 'product', key, reason, product };
}

export function normalizeAiItems(value: unknown): AiItem[] {
  return arrayOf(value, 'items', 'products', 'recommendations', 'data')
    .map((row, i) => normalizeAiItem(row, i))
    .filter((x): x is AiItem => x !== null);
}

/** Labels for backend action types (C12) that arrive without one. */
const DEFAULT_ACTION_LABELS: Record<string, string> = {
  reorder: 'Reorder',
  add_to_cart: 'Add to cart',
  book_ride: 'Book a ride',
  browse: 'Browse',
};

/** Map an action/CTA object onto an app route. Unknown actions keep a null route. */
export function normalizeAiAction(raw: unknown, index = 0): AiAction | null {
  if (typeof raw === 'string') {
    return { key: `a-${index}`, label: raw, type: 'prompt', route: null, query: raw };
  }
  if (!isObj(raw)) return null;
  const type = (str(raw.type) ?? str(raw.action) ?? 'open').toLowerCase();
  const payload = isObj(raw.payload) ? raw.payload : isObj(raw.params) ? raw.params : raw;
  const id = (k: string) => num(payload[k]) ?? num(raw[k]);
  const query = str(payload.query) ?? str(raw.query);
  let route = str(raw.route) ?? str(raw.deeplink) ?? str(raw.url) ?? str(payload.route);
  if (route && /^https?:/i.test(route)) route = null;

  const rawProductIds = Array.isArray(payload.product_ids)
    ? payload.product_ids
    : Array.isArray(raw.product_ids)
      ? raw.product_ids
      : [];
  const cartProductIds = type.includes('cart')
    ? rawProductIds.map((v) => num(v)).filter((v): v is number => v !== null)
    : [];

  // Backend add_to_cart actions carry product_ids: the caller adds them to the
  // cart (see useRunAiAction) instead of routing to a product page.
  // A suggested trip (commute card / ride assistant) carries its destination:
  // prefill it on the rides screen instead of opening an empty booking.
  const destination = isObj(payload.destination) ? payload.destination : isObj(raw.destination) ? raw.destination : null;
  if (!route && type.includes('ride') && destination) {
    const lat = num(destination.latitude ?? destination.lat);
    const lng = num(destination.longitude ?? destination.lng);
    if (lat !== null && lng !== null) {
      const label = str(destination.address) ?? str(destination.label) ?? '';
      route = `/rides?drop_lat=${lat}&drop_lng=${lng}&drop_label=${encodeURIComponent(label)}`;
    }
  }

  if (!route && cartProductIds.length === 0) {
    const storeId = id('store_id') ?? (type.includes('store') ? id('id') : null);
    const restaurantId = id('restaurant_id') ?? (type.includes('restaurant') ? id('id') : null);
    const productId = id('product_id') ?? (type.includes('product') ? id('id') : null);
    const orderId = id('order_id') ?? (type.includes('order') ? id('id') : null);
    const vertical = str(payload.vertical) ?? str(raw.vertical);
    if (storeId) route = `/store/${storeId}`;
    else if (restaurantId) route = `/restaurant/${restaurantId}`;
    else if (productId) route = `/product/${productId}?service=${vertical === 'food' ? 'food' : 'grocery'}`;
    else if (orderId) route = `/order/${orderId}`;
    else if (type.includes('search') && query) route = `/search?type=${vertical ?? 'food'}&q=${encodeURIComponent(query)}`;
    else if (type === 'browse' && (vertical === 'food' || vertical === 'grocery')) route = `/${vertical}`;
    else if (type.includes('cart')) route = '/cart';
    else if (type.includes('ride')) route = '/rides';
    else if (type.includes('grocery')) route = '/grocery';
    else if (type.includes('food')) route = '/food';
    else if (type.includes('wallet')) route = '/wallet';
    else if (type.includes('orders')) route = '/orders';
  }
  if (route && !route.startsWith('/')) route = `/${route}`;

  const label =
    str(raw.label) ?? str(raw.title) ?? str(raw.text) ?? str(raw.cta) ??
    (route?.startsWith('/store') ? 'Open store' : route?.startsWith('/restaurant') ? 'Open restaurant' : null) ??
    DEFAULT_ACTION_LABELS[type] ??
    (query ? query : null);
  if (!label) return null;
  if (!route && !query && cartProductIds.length === 0) return null;
  return {
    key: `a-${index}-${type}`,
    label,
    type,
    route,
    query,
    ...(cartProductIds.length > 0 ? { productIds: cartProductIds } : {}),
  };
}

export function normalizeAiActions(value: unknown): AiAction[] {
  return arrayOf(value, 'actions')
    .map((a, i) => normalizeAiAction(a, i))
    .filter((x): x is AiAction => x !== null);
}

function normalizeSuggestion(raw: unknown, index: number): AiSuggestionCard | null {
  if (typeof raw === 'string') {
    return { key: `s-${index}`, title: raw, body: null, image: null, action: null, items: [], mealPeriod: null, matchedMeal: false };
  }
  if (!isObj(raw)) return null;
  const title = str(raw.title) ?? str(raw.headline) ?? str(raw.message);
  if (!title) return null;
  const body = str(raw.body) ?? str(raw.subtitle) ?? str(raw.description) ?? (str(raw.message) !== title ? str(raw.message) : null);
  const actionSource = raw.action ?? raw.cta ?? (Array.isArray(raw.actions) ? raw.actions[0] : null) ?? (raw.type ? raw : null);
  return {
    key: `s-${str(raw.id) ?? index}`,
    title,
    body,
    image: str(raw.image) ?? str(raw.image_url) ?? null,
    action: actionSource ? normalizeAiAction(actionSource, index) : null,
    items: normalizeAiItems(raw.items ?? raw.products ?? []),
    mealPeriod: asMealPeriod(raw.meal_period),
    matchedMeal: raw.matched_meal !== false,
  };
}

/* ------------------------------------------------------------------ */
/* Requests                                                            */
/* ------------------------------------------------------------------ */

export interface AiRecommendations {
  items: AiItem[];
  reason: string | null;
  /** "Buy again / running low" rows when the endpoint returns them inline. */
  buyAgain: AiItem[];
  /** Food: the meal the picks are for, e.g. "lunch" (time of day, India time). */
  mealPeriod: MealPeriod | null;
  /** Rail subtitle, e.g. "Lunch picks for right now" or "Popular near you". */
  label: string | null;
  /** False when too few dishes fit the meal and popular dishes are shown instead. */
  matchedMeal: boolean;
  /** When the current meal ends (ISO 8601), so the rail can refresh then. */
  periodEndsAt: string | null;
}

export interface AiCartSuggestions {
  items: AiItem[];
  reason: string | null;
  source: string | null;
}

/** A coupon the customer can redeem, priced for their cart or usual order. */
export interface AiOfferSuggestion {
  id: number;
  code: string;
  name: string | null;
  description: string | null;
  service: string | null;
  estimatedSaving: number;
  amountToUnlock: number;
  eligibleNow: boolean;
  isApplied: boolean;
  message: string;
  reason: string | null;
}

/** A personalised trip learnt from the customer's ride history. */
export interface AiRideSuggestion {
  key: string;
  type: 'usual_time' | 'frequent' | 'recent' | 'return_trip' | string;
  label: string;
  address: string;
  latitude: number;
  longitude: number;
  rideCount: number;
  typicalTimeLabel: string | null;
  vehicleTypeId: number | null;
  reason: string;
}

/** Delivery timing advice from ride habits (cross-vertical). */
export interface AiDeliveryTiming {
  returnsHomeHour: number;
  awayNow: boolean;
  arrivingHomeSoon: boolean;
  windowLabel: string;
  message: string;
  recommendedSlot: { id: number; slotDate: string; label: string; startsAt: string } | null;
}

const amount = (v: unknown): number => {
  const n = typeof v === 'number' ? v : typeof v === 'string' ? Number(v) : NaN;
  return Number.isFinite(n) ? n : 0;
};

/** Recipe-to-grocery breakdown the assistant returns for recipe requests. */
export interface AiRecipeBreakdown {
  dish: string | null;
  ingredients: string[];
  missing: string[];
  /** 'llm' | 'recipe_book' | 'parsed' */
  source: string | null;
}

export interface AiAssistantReply {
  reply: string;
  items: AiItem[];
  actions: AiAction[];
  recipe: AiRecipeBreakdown | null;
}

const stringList = (v: unknown): string[] =>
  Array.isArray(v) ? v.filter((x): x is string => typeof x === 'string' && x.trim() !== '') : [];

const normalizeRecipe = (raw: unknown): AiRecipeBreakdown | null => {
  if (!isObj(raw)) return null;
  const ingredients = stringList(raw.ingredients);
  if (ingredients.length === 0) return null;
  return {
    dish: str(raw.dish) ?? null,
    ingredients,
    missing: stringList(raw.missing),
    source: str(raw.ingredients_source) ?? null,
  };
};

export const aiApi = {
  async recommendations(
    vertical: AiVertical,
    extra?: { store_id?: number | null; veg?: boolean }
  ): Promise<AiRecommendations | null> {
    const qs = new URLSearchParams({ vertical });
    if (extra?.store_id) qs.set('store_id', String(extra.store_id));
    // §7.1: Veg Mode is honoured server-side (food picks limited to veg dishes).
    if (extra?.veg) qs.set('veg', '1');
    const result = await guarded('recommendations', () => apiClient.get<unknown>(`/ai/recommendations?${qs.toString()}`));
    if (result == null) return null;
    const obj = isObj(result) ? result : {};
    const periodEndsAt = str(obj.period_ends_at);
    if (vertical === 'food') reportMealPeriodEnd(periodEndsAt);
    return {
      items: normalizeAiItems(Array.isArray(result) ? result : obj.items ?? obj.recommendations ?? obj.data ?? []),
      reason: str(obj.reason),
      buyAgain: normalizeAiItems(obj.buy_again ?? obj.running_low ?? obj.replenishment ?? []),
      mealPeriod: vertical === 'food' ? asMealPeriod(obj.meal_period) : null,
      label: str(obj.label),
      matchedMeal: obj.matched_meal === true,
      periodEndsAt,
    };
  },

  /** Replenishment ("running low") predictions — wires the previously unused monthly endpoint. */
  async replenishment(): Promise<AiItem[] | null> {
    const result = await guarded('replenishment', () => apiClient.get<unknown>(`/ai/grocery/monthly`));
    return result == null ? null : normalizeAiItems(result);
  },

  async suggestions(opts?: { veg?: boolean }): Promise<AiSuggestionCard[] | null> {
    const result = await guarded('suggestions', () =>
      apiClient.get<unknown>(opts?.veg ? `/ai/suggestions?veg=1` : `/ai/suggestions`)
    );
    if (result == null) return null;
    for (const raw of arrayOf(result, 'cards', 'suggestions', 'items', 'data')) {
      if (isObj(raw) && raw.type === 'meal_time') reportMealPeriodEnd(str(raw.period_ends_at));
    }
    return arrayOf(result, 'cards', 'suggestions', 'items', 'data')
      .map((c, i) => normalizeSuggestion(c, i))
      .filter((x): x is AiSuggestionCard => x !== null)
      .slice(0, 6);
  },

  async assistant(message: string, context?: string): Promise<AiAssistantReply | null> {
    const result = await guarded('assistant', () =>
      apiClient.post<unknown>(`/ai/assistant`, context ? { message, context } : { message })
    );
    if (result == null) return null;
    const obj = isObj(result) ? result : {};
    const reply = str(obj.reply) ?? str(obj.response) ?? str(obj.message) ?? (typeof result === 'string' ? result : '');
    return {
      reply: reply ?? '',
      items: normalizeAiItems(obj.items ?? obj.products ?? []),
      actions: normalizeAiActions(obj.actions ?? obj.suggestions ?? []),
      recipe: normalizeRecipe(obj.recipe),
    };
  },

  /** "Frequently bought together" for the customer's food or grocery cart. */
  async cartSuggestions(
    cartType: AiVertical,
    location?: { latitude: number; longitude: number } | null
  ): Promise<AiCartSuggestions | null> {
    const qs = new URLSearchParams({ cart_type: cartType });
    if (location) {
      qs.set('latitude', String(location.latitude));
      qs.set('longitude', String(location.longitude));
    }
    const result = await guarded('cartSuggestions', () => apiClient.get<unknown>(`/ai/cart-suggestions?${qs.toString()}`));
    if (result == null) return null;
    const obj = isObj(result) ? result : {};
    return { items: normalizeAiItems(obj.items ?? []), reason: str(obj.reason), source: str(obj.source) };
  },

  /** Coupons worth suggesting: for a cart (with "add ₹X more" nudges) or a service. */
  async offers(scope: { cartType?: AiVertical; service?: 'food' | 'grocery' | 'rides' }): Promise<AiOfferSuggestion[] | null> {
    const qs = new URLSearchParams();
    if (scope.cartType) qs.set('cart_type', scope.cartType);
    if (scope.service) qs.set('service', scope.service);
    const result = await guarded('offers', () => apiClient.get<unknown>(`/ai/offers?${qs.toString()}`));
    if (result == null) return null;
    return arrayOf(result, 'offers').flatMap((raw) => {
      if (!isObj(raw)) return [];
      const code = str(raw.code);
      const message = str(raw.message);
      if (!code || !message) return [];
      return [
        {
          id: num(raw.id) ?? 0,
          code,
          name: str(raw.name),
          description: str(raw.description),
          service: str(raw.service),
          estimatedSaving: amount(raw.estimated_saving),
          amountToUnlock: amount(raw.amount_to_unlock),
          eligibleNow: raw.eligible_now === true,
          isApplied: raw.is_applied === true,
          message,
          reason: str(raw.reason),
        },
      ];
    });
  },

  /** Personalised ride suggestions from ride history. */
  async rideSuggestions(location?: { latitude: number; longitude: number } | null): Promise<AiRideSuggestion[] | null> {
    const qs = new URLSearchParams();
    if (location) {
      qs.set('latitude', String(location.latitude));
      qs.set('longitude', String(location.longitude));
    }
    const result = await guarded('rideSuggestions', () => apiClient.get<unknown>(`/ai/ride-suggestions?${qs.toString()}`));
    if (result == null) return null;
    return arrayOf(result, 'suggestions').flatMap((raw, i) => {
      if (!isObj(raw)) return [];
      const latitude = Number(raw.latitude);
      const longitude = Number(raw.longitude);
      const label = str(raw.label);
      if (!label || !Number.isFinite(latitude) || !Number.isFinite(longitude)) return [];
      return [
        {
          key: str(raw.key) ?? `ride-${i}`,
          type: str(raw.type) ?? 'recent',
          label,
          address: str(raw.address) ?? label,
          latitude,
          longitude,
          rideCount: num(raw.ride_count) ?? 1,
          typicalTimeLabel: str(raw.typical_time_label),
          vehicleTypeId: num(raw.vehicle_type_id),
          reason: str(raw.reason) ?? '',
        },
      ];
    });
  },

  /** When to deliver, learnt from when the customer usually gets home. */
  async deliveryTiming(storeId?: number | null): Promise<AiDeliveryTiming | null> {
    const qs = storeId ? `?store_id=${storeId}` : '';
    const result = await guarded('deliveryTiming', () => apiClient.get<unknown>(`/ai/delivery-timing${qs}`));
    const timing = isObj(result) && isObj(result.timing) ? result.timing : null;
    if (!timing) return null;
    const window = isObj(timing.preferred_window) ? timing.preferred_window : {};
    const slot = isObj(timing.recommended_slot) ? timing.recommended_slot : null;
    const message = str(timing.message);
    if (!message) return null;
    return {
      returnsHomeHour: amount(timing.returns_home_hour),
      awayNow: timing.away_now === true,
      arrivingHomeSoon: timing.arriving_home_soon === true,
      windowLabel: str(window.label) ?? '',
      message,
      recommendedSlot:
        slot && num(slot.id)
          ? {
              id: num(slot.id) as number,
              slotDate: str(slot.slot_date) ?? '',
              label: str(slot.label) ?? '',
              startsAt: str(slot.starts_at) ?? '',
            }
          : null,
    };
  },

  async event(body: { type: string; entity_type: string; entity_id: number | null; meta?: Record<string, unknown> }) {
    return guarded('events', () => apiClient.post<unknown>(`/ai/events`, body));
  },
};
