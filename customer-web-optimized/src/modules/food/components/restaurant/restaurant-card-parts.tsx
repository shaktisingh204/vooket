import type { Restaurant } from '@/shared/types/catalog';
import { cn, formatCurrency } from '@/shared/utils/utils';

/**
 * The bits every restaurant card shares, no matter which layout it uses.
 *
 * They live in their own module — outside both the compact "notch" card and
 * the large "featured" card — so the two layouts use exactly the same rules
 * for the rating, the offer and the veg marker without either card depending
 * on the other's markup. That keeps the grid/large boundary explicit: the
 * notch is a *layout* decision, the rating value is not.
 */

/**
 * The restaurant's real rating, or null when the API reported none.
 *
 * `avg_rating` (the reviews average) wins over the stored `rating` column.
 * A missing, unparseable or non-positive value yields null so the card can
 * simply omit the badge — a rating is never invented, and `NaN` can never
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
 * photo of the compact grid and recommendation cards. Null when the kitchen
 * has none, so the chip is simply left out.
 */
export function signatureDishLabel(restaurant: Restaurant): string | null {
  const dish = restaurant.signature_dish;
  if (!dish || !dish.name?.trim()) return null;
  if (dish.label?.trim()) return dish.label.trim();
  const price = typeof dish.price === 'string' ? parseFloat(dish.price) : dish.price;
  return Number.isFinite(price) ? `${dish.name.trim()} · ${formatCurrency(price)}` : dish.name.trim();
}

/**
 * Pure-veg kitchen: the backend's `is_pure_veg` contract flag, else the
 * restaurant's own `is_veg` flag. A mixed menu is never badged pure veg.
 */
export function isPureVegRestaurant(restaurant: Restaurant): boolean {
  const flag = (restaurant as Restaurant & { is_pure_veg?: boolean | null }).is_pure_veg;
  return typeof flag === 'boolean' ? flag : restaurant.is_veg === true;
}

/** Pure-veg / non-veg marker shown next to the restaurant name. */
export function RestaurantVegMark({ isVeg, size = 14 }: { isVeg: boolean; size?: number }) {
  const color = isVeg ? 'border-success' : 'border-danger';
  const dot = isVeg ? 'bg-success' : 'bg-danger';
  return (
    <span
      className={cn('flex shrink-0 items-center justify-center border-2 bg-white', color)}
      style={{ width: size, height: size, borderRadius: size / 4 }}
      title={isVeg ? 'Pure veg' : 'Non veg'}
    >
      <span
        className={cn('rounded-full', dot)}
        style={{ width: Math.max(4, Math.round(size * 0.43)), height: Math.max(4, Math.round(size * 0.43)) }}
      />
    </span>
  );
}
