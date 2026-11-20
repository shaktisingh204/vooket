import type { Restaurant } from '@/shared/types/catalog';
import { deliveryDistanceKm } from '@/shared/utils/deliveryEta';
import { isOutletOpenNow } from '@/shared/utils/outletOpen';
import { formatCurrency } from '@/shared/utils/utils';

/**
 * Listing-card facts for a restaurant, read from the shared listing contract
 * (`is_open_now`, `delivering`, `opens_at_label`, `eta_min`/`eta_max`,
 * `best_offer_label`, `photos`, `is_pure_veg`, …) with a fallback to the older
 * fields for payloads that predate it. Every value is real data or null — a
 * card never invents an ETA, an offer or an opening time.
 */

/** Optional listing fields added by the restaurant listing/detail contract. */
export interface RestaurantListingFields {
  is_open_now?: boolean | null;
  delivering?: boolean | null;
  opens_at_label?: string | null;
  closes_in_minutes?: number | null;
  closing_soon?: boolean | null;
  locality?: string | null;
  distance_km?: number | string | null;
  eta_min?: number | null;
  eta_max?: number | null;
  is_pure_veg?: boolean | null;
  best_offer_label?: string | null;
  offers_count?: number | null;
  photos?: (string | null)[] | null;
}

export type ListingRestaurant = Restaurant & RestaurantListingFields;

const fields = (restaurant: Restaurant): RestaurantListingFields => restaurant as ListingRestaurant;

const num = (value: unknown): number | null => {
  const n = typeof value === 'number' ? value : Number.parseFloat(String(value ?? ''));
  return Number.isFinite(n) ? n : null;
};

export interface RestaurantListingStatus {
  /** Open AND serviceable AND accepting orders (the contract's `delivering`). */
  delivering: boolean;
  /** Open by schedule and the vendor's manual toggle. */
  open: boolean;
  /** Line-2 text when the restaurant is not delivering. */
  label: string | null;
  /** Red for "Not delivering currently". */
  tone: 'red' | 'grey';
  /** "Closes in 20 mins" while a delivering restaurant is about to close. */
  closingSoonLabel: string | null;
}

export function restaurantListingStatus(restaurant: Restaurant): RestaurantListingStatus {
  const x = fields(restaurant);
  const open = isOutletOpenNow(restaurant);
  const delivering = typeof x.delivering === 'boolean' ? x.delivering : open;

  if (delivering) {
    const mins = num(x.closes_in_minutes);
    const closingSoonLabel =
      mins !== null && mins > 0 && (x.closing_soon === true || mins <= 30)
        ? `Closes in ${Math.round(mins)} min${Math.round(mins) === 1 ? '' : 's'}`
        : null;
    return { delivering, open, label: null, tone: 'grey', closingSoonLabel };
  }

  // Like other food apps, the listing card always says "Not delivering currently";
  // the reopening time is shown on the restaurant page's CLOSED RIGHT NOW banner.
  return { delivering, open, label: 'Not delivering currently', tone: 'red', closingSoonLabel: null };
}

/** Whether the restaurant can take a delivery order right now. */
export function isRestaurantDelivering(restaurant: Restaurant): boolean {
  return restaurantListingStatus(restaurant).delivering;
}

/**
 * Stable split of a listing: delivering restaurants first (in the server's
 * order), the rest below under a "Not delivering right now" header.
 */
export function partitionByDelivering<T extends Restaurant>(list: T[]): { delivering: T[]; notDelivering: T[] } {
  const delivering: T[] = [];
  const notDelivering: T[] = [];
  for (const r of list) (isRestaurantDelivering(r) ? delivering : notDelivering).push(r);
  return { delivering, notDelivering };
}

/** "25–30 mins" from the contract's eta_min/eta_max, else the backend estimate. */
export function restaurantEtaRange(restaurant: Restaurant): string | null {
  const x = fields(restaurant);
  const eta = restaurant.delivery_eta;
  const etaOk = eta && (eta.status === 'estimated' || eta.status === 'partner_assigned');
  let min = num(x.eta_min) ?? (etaOk ? num(eta?.min_minutes) : null);
  let max = num(x.eta_max) ?? (etaOk ? num(eta?.max_minutes) : null);
  if (min === null && !eta) {
    const stored = num(restaurant.avg_delivery_time_min || restaurant.avg_prep_time_min);
    if (stored !== null && stored > 0) min = stored;
  }
  if (min === null || min <= 0) return null;
  min = Math.round(min);
  max = max !== null ? Math.round(max) : null;
  return max !== null && max > min ? `${min}–${max} mins` : `${min} mins`;
}

/** Route distance (km): backend routed leg, else the contract's distance_km, else the caller's. */
export function restaurantDistanceKm(restaurant: Restaurant, fallback?: number | null): number | null {
  const routed = deliveryDistanceKm(restaurant);
  if (routed !== null) return routed;
  const server = num(fields(restaurant).distance_km);
  if (server !== null && server > 0) return server;
  return typeof fallback === 'number' && Number.isFinite(fallback) ? fallback : null;
}

/** "Free delivery above ₹499" / "Free delivery", or null. */
export function freeDeliveryLabel(restaurant: Restaurant): string | null {
  const above = num(restaurant.free_delivery_above);
  if (above !== null && above > 0) return `Free delivery above ${formatCurrency(above)}`;
  if (num(restaurant.delivery_fee) === 0) return 'Free delivery';
  return null;
}

/** Text for the offer ribbon on the photo: the best offer, else the free-delivery rule. */
export function restaurantRibbonLabel(restaurant: Restaurant): string | null {
  const best = fields(restaurant).best_offer_label?.trim();
  return best || freeDeliveryLabel(restaurant);
}

/** Header-carousel photos: the contract's `photos`, else the cover/logo. */
export function restaurantPhotos(restaurant: Restaurant): string[] {
  const photos = (fields(restaurant).photos ?? []).filter(
    (p): p is string => typeof p === 'string' && p.trim().length > 0
  );
  const unique = Array.from(new Set(photos));
  if (unique.length > 0) return unique;
  const cover = restaurant.cover_image ?? restaurant.logo;
  return cover ? [cover] : [];
}

/** Whether the payload carries the contract's `photos` list at all. */
export function hasPhotoList(restaurant: Restaurant): boolean {
  return Array.isArray(fields(restaurant).photos);
}

export function isPureVegRestaurant(restaurant: Restaurant): boolean {
  const x = fields(restaurant);
  return typeof x.is_pure_veg === 'boolean' ? x.is_pure_veg : restaurant.is_veg === true;
}
