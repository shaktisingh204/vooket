/**
 * Restaurant page view-model: the extra fields of the restaurant detail and
 * menu payloads (shared API contract) and the pure helpers that turn them into
 * display strings. Every helper tolerates an older payload that does not carry
 * the new fields yet, falling back to data the payload already had and never
 * inventing a value.
 */
import type { Product, Restaurant } from '@/shared/types/catalog';
import { deliveryDistanceKm, formatWallClock } from '@/shared/utils/deliveryEta';
import { formatDistanceKm, serverOutletDistanceKm } from '@/shared/utils/geo';
import { discountPercent, roundRupees } from '@/shared/utils/utils';
import { isOutletOpenNow } from '@/shared/utils/outletOpen';

export interface RestaurantOfferInfo {
  title: string;
  description?: string | null;
  code?: string | null;
  /** "50% OFF up to ₹100" — the title without the minimum order. */
  headline?: string | null;
  /** The coupon's own description ("You will get 50% flat discount"). */
  subtitle?: string | null;
  /** "On orders above ₹100 · valid till 28 Dec 2028". */
  terms?: string | null;
  min_order_amount?: number | null;
  valid_till_label?: string | null;
  expires_at?: string | null;
}

/** Restaurant detail payload with the restaurant-page contract fields. */
export type DetailRestaurant = Restaurant & {
  opens_at_label?: string | null;
  closes_in_minutes?: number | null;
  closing_soon?: boolean | null;
  delivering?: boolean | null;
  locality?: string | null;
  eta_min?: number | null;
  eta_max?: number | null;
  rating_count_label?: string | null;
  is_pure_veg?: boolean | null;
  best_offer_label?: string | null;
  offers_count?: number | null;
  offers?: RestaurantOfferInfo[] | null;
  feature_chips?: string[] | null;
  photos?: string[] | null;
  /** Carousel photos with the dish name each shows (cover first, caption null). */
  photo_items?: { url: string; caption?: string | null; product_id?: number | null }[] | null;
  supports_scheduling?: boolean | null;
  schedule_slots?: unknown;
  notify_subscribed?: boolean | null;
  /** Saved (bookmarked) by the signed-in customer. */
  is_favourite?: boolean | null;
  fssai_number?: string | null;
  /** The outlet's 14-digit FSSAI licence number (null when not on file). */
  fssai_license_number?: string | null;
};

/** Menu item with the restaurant-page contract fields. */
export type DetailProduct = Product & {
  is_highly_reordered?: boolean | null;
  /** "Highly reordered" when the dish qualifies (server wording), else null. */
  reorder_label?: string | null;
  repeat_customers?: number | null;
  reorder_ratio?: number | null;
  original_price?: string | number | null;
  discount_percent?: number | null;
  is_spicy?: boolean | null;
  is_bestseller?: boolean | null;
  coupon_eligible?: boolean | null;
};

export interface ScheduleSlot {
  /** ISO datetime sent back as `scheduled_for`. */
  value: string;
  /** Day bucket key (YYYY-MM-DD, local). */
  dayKey: string;
  /** "Today" / "Tomorrow" / "Fri, 21 Nov". */
  dayLabel: string;
  /** "5:00 PM - 5:30 PM" (or just the start when no end is given). */
  timeLabel: string;
  /** "Tomorrow, 5:00 PM" — shown on the page and the cart once chosen. */
  label: string;
}

const num = (v: unknown): number | null => {
  const n = typeof v === 'string' ? parseFloat(v) : typeof v === 'number' ? v : NaN;
  return Number.isFinite(n) ? n : null;
};

/** Open for instant orders right now (manual toggle AND schedule). */
export function restaurantIsOpen(r: DetailRestaurant): boolean {
  return isOutletOpenNow(r);
}

/** Pure-veg badge: the contract flag, else the restaurant's veg flag. */
export function isPureVeg(r: DetailRestaurant): boolean {
  return (r.is_pure_veg ?? r.is_veg) === true;
}

/** "By 37K+" — compact rating-count caption. */
export function ratingCountLabel(r: DetailRestaurant): string | null {
  if (r.rating_count_label) return r.rating_count_label;
  const count = r.rating_count ?? 0;
  if (count <= 0) return null;
  if (count >= 1000) {
    const k = count / 1000;
    return `By ${k >= 100 ? Math.round(k) : Math.round(k * 10) / 10}K+`;
  }
  if (count >= 100) return `By ${Math.floor(count / 100) * 100}+`;
  return `By ${count}`;
}

export function ratingValue(r: DetailRestaurant): string | null {
  const n = num(r.rating) ?? num(r.avg_rating);
  return n && n > 0 ? n.toFixed(1) : null;
}

/** "1.9 km · Soro Locality". */
export function distanceLocalityLabel(r: DetailRestaurant): string {
  const km = num(r.distance_km) ?? deliveryDistanceKm(r) ?? serverOutletDistanceKm(r);
  const distance = formatDistanceKm(km);
  const locality = r.locality?.trim() || null;
  return [distance, locality].filter(Boolean).join(' · ');
}

/** "15-20 mins", from the contract range, else the server ETA payload. */
export function etaRangeLabel(r: DetailRestaurant): string | null {
  let min = num(r.eta_min);
  let max = num(r.eta_max);
  if (min === null && r.delivery_eta && (r.delivery_eta.status === 'estimated' || r.delivery_eta.status === 'partner_assigned')) {
    min = num(r.delivery_eta.min_minutes);
    max = num(r.delivery_eta.max_minutes);
  }
  if (min === null) return null;
  if (max === null || max <= min) return `${Math.round(min)} mins`;
  return `${Math.round(min)}-${Math.round(max)} mins`;
}

/**
 * Closed-banner copy: "This restaurant opens for food delivery at 4:30PM,
 * tomorrow". Built from the server's `opens_at_label` ("opens at 4:30PM,
 * tomorrow"), else from today's opening time.
 */
export function closedBannerText(r: DetailRestaurant): string {
  const label = r.opens_at_label?.trim() || (formatWallClock(r.opens_at) ? `Opens at ${formatWallClock(r.opens_at)}` : '');
  const m = /^opens\s+(.*)$/i.exec(label);
  if (m) return `This restaurant opens for food delivery ${m[1]}`;
  if (label) return `This restaurant is not taking orders right now. ${label}`;
  return 'This restaurant is not taking orders right now.';
}

/** Minutes to closing when within the "closing soon" window, else null. */
export function closingSoonMinutes(r: DetailRestaurant): number | null {
  const mins = num(r.closes_in_minutes);
  if (r.closing_soon === true && mins !== null) return Math.max(1, Math.round(mins));
  if (r.closing_soon == null && mins !== null && mins <= 30) return Math.max(1, Math.round(mins));
  return null;
}

/** The offers row: best label, list and count (with an honest fallback). */
export function restaurantOffers(r: DetailRestaurant): { best: string | null; list: RestaurantOfferInfo[]; count: number } {
  const list = (r.offers ?? []).filter((o): o is RestaurantOfferInfo => !!o && typeof o.title === 'string' && o.title.length > 0);
  const freeAbove = num(r.free_delivery_above);
  const fallback = freeAbove && freeAbove > 0 ? `Free delivery above ${rupees(freeAbove)}` : null;
  const best = r.best_offer_label?.trim() || list[0]?.title || fallback;
  const count = num(r.offers_count) ?? list.length;
  return { best, list, count: Math.max(0, Math.round(count)) };
}

/** The FSSAI licence number to print, or null to hide the line. */
export function restaurantFssai(r: DetailRestaurant): string | null {
  const value = (r.fssai_license_number ?? r.fssai_number ?? '').replace(/\s+/g, '');
  return value.length > 0 ? value : null;
}

/** Offers sheet card: headline, subtitle and the terms line. */
export function offerCardText(o: RestaurantOfferInfo): { headline: string; subtitle: string | null; terms: string | null } {
  const headline = o.headline?.trim() || o.title;
  const subtitle = o.subtitle?.trim() || (o.headline ? null : o.description?.trim() || null);
  let terms = o.terms?.trim() || null;
  if (!terms) {
    const min = num(o.min_order_amount);
    const parts = [min && min > 0 ? `On orders above ${rupees(min)}` : null, o.valid_till_label ? `valid till ${o.valid_till_label}` : null].filter(Boolean);
    terms = parts.length > 0 ? parts.join(' · ') : null;
  }
  return { headline, subtitle, terms };
}

/** Header photos: the contract list, else the cover image. */
export function restaurantPhotos(r: DetailRestaurant): string[] {
  const photos = (r.photos ?? []).filter((p): p is string => typeof p === 'string' && p.length > 0);
  if (photos.length > 0) return photos;
  return r.cover_image ? [r.cover_image] : [];
}

/* ------------------------------------------------------------------ */
/* Menu items                                                          */
/* ------------------------------------------------------------------ */

export function productOriginalPrice(p: DetailProduct): number | null {
  const price = num(p.price) ?? 0;
  const original = num(p.original_price) ?? num(p.compare_at_price);
  return original !== null && original > price ? original : null;
}

export function productDiscountPercent(p: DetailProduct): number | null {
  const pct = num(p.discount_percent);
  if (pct !== null && pct > 0) return Math.round(pct);
  const original = productOriginalPrice(p);
  const price = num(p.price);
  if (original !== null && price !== null) return Math.round(((original - price) / original) * 100);
  return discountPercent(p);
}

export const isSpicy = (p: DetailProduct) => p.is_spicy === true;
export const isHighlyReordered = (p: DetailProduct) => p.is_highly_reordered === true;
export const isBestseller = (p: DetailProduct) => p.is_bestseller === true || (p.is_bestseller == null && p.is_featured === true);

/** "₹279": always whole rupees (client rule: no decimals shown to customers). */
export function rupees(value: number | string | null | undefined): string {
  const n = num(value);
  if (n === null) return '₹0';
  return `₹${roundRupees(n).toLocaleString('en-IN')}`;
}

/* ------------------------------------------------------------------ */
/* Filters                                                             */
/* ------------------------------------------------------------------ */

export type MenuSort = 'relevance' | 'price_asc' | 'price_desc';

export interface MenuFilters {
  veg: boolean;
  nonveg: boolean;
  reordered: boolean;
  spicy: boolean;
  bestseller: boolean;
  discounted: boolean;
  sort: MenuSort;
}

export const EMPTY_FILTERS: MenuFilters = {
  veg: false,
  nonveg: false,
  reordered: false,
  spicy: false,
  bestseller: false,
  discounted: false,
  sort: 'relevance',
};

export function activeFilterCount(f: MenuFilters): number {
  return (
    [f.veg, f.nonveg, f.reordered, f.spicy, f.bestseller, f.discounted].filter(Boolean).length +
    (f.sort === 'relevance' ? 0 : 1)
  );
}

export function matchesFilters(p: DetailProduct, f: MenuFilters, query: string): boolean {
  const q = query.trim().toLowerCase();
  if (q && !p.name.toLowerCase().includes(q) && !(p.description ?? '').toLowerCase().includes(q)) return false;
  // Veg and Non-veg together mean "either": only one of them narrows the list.
  if (f.veg && !f.nonveg && p.is_veg !== true) return false;
  if (f.nonveg && !f.veg && p.is_veg !== false) return false;
  if (f.reordered && !isHighlyReordered(p)) return false;
  if (f.spicy && !isSpicy(p)) return false;
  if (f.bestseller && !isBestseller(p)) return false;
  if (f.discounted && productDiscountPercent(p) === null) return false;
  return true;
}

export function sortProducts<T extends DetailProduct>(list: T[], sort: MenuSort): T[] {
  if (sort === 'relevance') return list;
  const dir = sort === 'price_asc' ? 1 : -1;
  return [...list].sort((a, b) => ((num(a.price) ?? 0) - (num(b.price) ?? 0)) * dir);
}

/* ------------------------------------------------------------------ */
/* Schedule slots                                                      */
/* ------------------------------------------------------------------ */

const pad = (n: number) => String(n).padStart(2, '0');
const localDayKey = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

export function clockLabel(d: Date): string {
  const h = d.getHours();
  const m = d.getMinutes();
  const period = h >= 12 ? 'PM' : 'AM';
  const h12 = h % 12 === 0 ? 12 : h % 12;
  return `${h12}:${pad(m)} ${period}`;
}

export function dayLabel(d: Date, now: Date = new Date()): string {
  const today = localDayKey(now);
  const tomorrow = localDayKey(new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1));
  const key = localDayKey(d);
  if (key === today) return 'Today';
  if (key === tomorrow) return 'Tomorrow';
  const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  return `${days[d.getDay()]}, ${d.getDate()} ${months[d.getMonth()]}`;
}

/** "Tomorrow, 5:00 PM" for a chosen `scheduled_for`. */
export function scheduleLabel(iso: string, now: Date = new Date()): string {
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return `${dayLabel(d, now)}, ${clockLabel(d)}`;
}

const START_KEYS = ['value', 'start', 'starts_at', 'start_at', 'scheduled_for', 'datetime', 'from', 'time'] as const;
const END_KEYS = ['end', 'ends_at', 'end_at', 'to'] as const;

function pick(o: Record<string, unknown>, keys: readonly string[]): string | null {
  for (const k of keys) {
    const v = o[k];
    if (typeof v === 'string' && v.length > 0) return v;
  }
  return null;
}

/**
 * One slot. The server's own labels win (they are in the restaurant's
 * timezone); device-local labels are only the fallback.
 */
function toSlot(start: string, end: string | null, now: Date, server: Record<string, unknown> = {}): ScheduleSlot | null {
  const s = new Date(start);
  if (Number.isNaN(s.getTime())) return null;
  const e = end ? new Date(end) : null;
  const str = (k: string) => (typeof server[k] === 'string' && (server[k] as string).length > 0 ? (server[k] as string) : null);
  const localTime = e && !Number.isNaN(e.getTime()) ? `${clockLabel(s)} - ${clockLabel(e)}` : clockLabel(s);
  const day = str('day_label') ?? dayLabel(s, now);
  const time = str('time_label') ?? localTime;
  return {
    value: start,
    dayKey: str('date') ?? localDayKey(s),
    dayLabel: day,
    timeLabel: time,
    label: str('label') ?? `${day}, ${time.split(' - ')[0]}`,
  };
}

/**
 * Normalises the server's `schedule_slots` into a flat, chronological list.
 * Accepts a list of ISO strings, a list of `{start, end, label}` objects, day
 * groups (`[{date, slots: [...]}]`) or a `{date: slots[]}` map.
 */
export function normalizeScheduleSlots(raw: unknown, now: Date = new Date()): ScheduleSlot[] {
  const out: ScheduleSlot[] = [];
  const visit = (entry: unknown) => {
    if (typeof entry === 'string') {
      const slot = toSlot(entry, null, now);
      if (slot) out.push(slot);
      return;
    }
    if (!entry || typeof entry !== 'object') return;
    const o = entry as Record<string, unknown>;
    if (Array.isArray(o.slots)) {
      o.slots.forEach(visit);
      return;
    }
    const start = pick(o, START_KEYS);
    if (start) {
      const slot = toSlot(start, pick(o, END_KEYS), now, o);
      if (slot) out.push(slot);
    }
  };
  if (Array.isArray(raw)) raw.forEach(visit);
  else if (raw && typeof raw === 'object') Object.values(raw as Record<string, unknown>).forEach((v) => (Array.isArray(v) ? v.forEach(visit) : visit(v)));
  const seen = new Set<string>();
  return out
    .filter((s) => (seen.has(s.value) ? false : (seen.add(s.value), true)))
    .sort((a, b) => new Date(a.value).getTime() - new Date(b.value).getTime());
}
