import type { Restaurant } from '@/shared/types/catalog';
import { formatCurrency, roundRupees } from '@/shared/utils/utils';

/**
 * The bits every restaurant card shares, no matter which layout it uses.
 *
 * They live in their own module — outside both the compact "notch" card and
 * the large "featured" card — so the two layouts use exactly the same rules
 * for the rating and the offer without either card depending on the other's
 * markup. That keeps the grid/large boundary explicit: the notch is a
 * *layout* decision, the rating value is not.
 */

/**
 * The restaurant's real rating, or null when the API reported none.
 *
 * `avg_rating` (the reviews average) wins over the stored `rating` column.
 * A missing, unparseable or non-positive value yields null so the card can
 * simply omit the badge — a rating is never invented and `NaN` can never
 * reach the screen.
 */
export function restaurantRating(restaurant: Restaurant): number | null {
  const raw = restaurant.avg_rating ?? restaurant.rating;
  const parsed = parseFloat(String(raw ?? ''));
  return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
}

/**
 * The restaurant's real promotion, or null when it has none.
 *
 * A restaurant only ever carries a free-delivery rule, so the chip names that
 * rule (with its real threshold) instead of a generic label. It is omitted
 * entirely when there is neither a threshold nor a free delivery fee.
 */
export function restaurantOffer(restaurant: Restaurant): string | null {
  const freeAbove = restaurant.free_delivery_above ? parseFloat(restaurant.free_delivery_above) : null;
  if (freeAbove !== null && Number.isFinite(freeAbove) && freeAbove > 0) {
    return `Free above ${formatCurrency(freeAbove)}`;
  }
  if (parseFloat(restaurant.delivery_fee) === 0) return 'Free delivery';
  return null;
}

/**
 * "Chicken noodles · ₹240": the restaurant's signature dish (server pick:
 * most ordered, else bestseller / featured), shown as a dark chip over the
 * photo on the large feed card and on the compact grid / recommendation
 * cards. Null when the kitchen has none, so the chip is simply left out.
 */
export function signatureDishLabel(restaurant: Restaurant): string | null {
  const dish = restaurant.signature_dish;
  if (!dish || !dish.name?.trim()) return null;
  if (dish.label?.trim()) return dish.label.trim();
  const price = typeof dish.price === 'string' ? parseFloat(dish.price) : dish.price;
  return Number.isFinite(price) ? `${dish.name.trim()} · ₹${roundRupees(price).toLocaleString('en-IN')}` : dish.name.trim();
}
