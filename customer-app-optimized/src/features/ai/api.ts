/**
 * AI layer client (contract C12).
 *
 *   GET  /ai/recommendations?vertical=food|grocery -> { items, reason }
 *   GET  /ai/suggestions                           -> cards
 *   POST /ai/assistant { message, context? }       -> { reply, items?, actions? }
 *   POST /ai/events { type, entity_type, entity_id, meta? }
 *
 * The backend for these is evolving, so every response is normalised
 * defensively and an endpoint that answers 404/403/501/503 is remembered as
 * unavailable for the rest of the session — the UI then hides that surface
 * instead of showing errors.
 */
import { ApiError, apiClient } from '@/shared/services/client';
import type { Product, Restaurant, Store } from '@/shared/types/catalog';

export type AiVertical = 'food' | 'grocery';
export type AiEndpoint = 'recommendations' | 'suggestions' | 'assistant' | 'events' | 'replenishment';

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
  if (typeof raw === 'string') return { key: `s-${index}`, title: raw, body: null, image: null, action: null, items: [] };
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
}

export interface AiAssistantReply {
  reply: string;
  items: AiItem[];
  actions: AiAction[];
}

export const aiApi = {
  async recommendations(vertical: AiVertical, extra?: { store_id?: number | null }): Promise<AiRecommendations | null> {
    const qs = new URLSearchParams({ vertical });
    if (extra?.store_id) qs.set('store_id', String(extra.store_id));
    const result = await guarded('recommendations', () => apiClient.get<unknown>(`/ai/recommendations?${qs.toString()}`));
    if (result == null) return null;
    const obj = isObj(result) ? result : {};
    return {
      items: normalizeAiItems(Array.isArray(result) ? result : obj.items ?? obj.recommendations ?? obj.data ?? []),
      reason: str(obj.reason),
      buyAgain: normalizeAiItems(obj.buy_again ?? obj.running_low ?? obj.replenishment ?? []),
    };
  },

  /** Replenishment ("running low") predictions — wires the previously unused monthly endpoint. */
  async replenishment(): Promise<AiItem[] | null> {
    const result = await guarded('replenishment', () => apiClient.get<unknown>(`/ai/grocery/monthly`));
    return result == null ? null : normalizeAiItems(result);
  },

  async suggestions(): Promise<AiSuggestionCard[] | null> {
    const result = await guarded('suggestions', () => apiClient.get<unknown>(`/ai/suggestions`));
    if (result == null) return null;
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
    };
  },

  async event(body: { type: string; entity_type: string; entity_id: number | null; meta?: Record<string, unknown> }) {
    return guarded('events', () => apiClient.post<unknown>(`/ai/events`, body));
  },
};
