import { Link } from 'react-router-dom';
import { Bike, Car, CarTaxiFront, ChevronRight } from 'lucide-react';
import { ViewCartBar } from '@/features/cart/components/view-cart-bar';
import { useActiveOrders } from '@/shared/hooks/useHomeExtras';
import { pickActiveOrder, trackingRoute, type ActiveOrderCard as ActiveOrder } from '@/shared/services/homeExtras';
import { imageUrl } from '@/shared/config/images';
import { cn } from '@/shared/utils/utils';

type HomeService = 'food' | 'grocery' | 'rides';

function rideIcon(code?: string | null) {
  if (code === 'bike') return Bike;
  if (code === 'auto') return CarTaxiFront;
  return Car;
}

/**
 * Floating "Track order" card for a live order or ride: thumbnail, outlet
 * name, the API's status line and a button that opens tracking.
 */
export function ActiveOrderCard({ order, more = 0 }: { order: ActiveOrder; more?: number }) {
  const isRide = order.kind === 'ride';
  const RideIcon = rideIcon(order.vehicle_code);
  const accent = order.kind === 'grocery' ? 'bg-grocery-700' : isRide ? 'bg-brand-600' : 'bg-food-600';
  const image = !isRide && order.image ? imageUrl(order.image) : null;

  return (
    <Link
      to={trackingRoute(order)}
      aria-label={`${order.title}, ${order.status_text}. Track ${isRide ? 'ride' : 'order'}`}
      className="mx-auto flex max-w-3xl items-center gap-3 rounded-2xl border border-neutral-100 bg-white p-2.5 shadow-float"
    >
      <span className="flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-full bg-food-50 ring-1 ring-food-100">
        {isRide ? (
          <RideIcon className="h-6 w-6 text-brand-600" />
        ) : image ? (
          <img src={image} alt="" className="h-full w-full object-cover" />
        ) : (
          <span className="text-lg font-extrabold text-food-600">{order.title.slice(0, 1).toUpperCase()}</span>
        )}
      </span>
      <span className="min-w-0 flex-1">
        <span className="block truncate text-sm font-extrabold text-ink-900">{order.title}</span>
        <span className="mt-0.5 flex items-center gap-1.5 text-xs font-semibold text-neutral-600">
          <span className="h-2 w-2 shrink-0 animate-pulse rounded-full bg-emerald-500" />
          <span className="truncate">{order.status_text}</span>
        </span>
        {more > 0 ? <span className="mt-0.5 block text-[11px] text-neutral-400">+{more} more in progress</span> : null}
      </span>
      <span className={cn('inline-flex shrink-0 items-center gap-0.5 rounded-full px-3 py-2 text-xs font-extrabold text-white', accent)}>
        {isRide ? 'Track ride' : 'Track order'}
        <ChevronRight className="h-3.5 w-3.5" />
      </span>
    </Link>
  );
}

/**
 * Everything that floats above the home bottom navigation: the existing
 * "View cart" pill (Food / Grocery) stacked above the live order card so the
 * two never overlap.
 */
export function HomeDock({ service }: { service: HomeService }) {
  const { data } = useActiveOrders();
  // On the Rides home the live card sits inside the booking sheet, under the
  // destination field (see RidesActiveOrderCard): floating it above the
  // switcher covered "Where do you want to go?" on short phones.
  const active = service === 'rides' ? null : pickActiveOrder(data, service);

  return (
    <div className="flex flex-col gap-2 px-[var(--page-gutter)] pb-2 empty:hidden">
      {service !== 'rides' ? <ViewCartBar type={service} inline /> : null}
      {active ? <ActiveOrderCard order={active.card} more={active.more} /> : null}
    </div>
  );
}

/**
 * The Rides home's live order / ride card, rendered in the booking sheet's
 * flow instead of the fixed bottom dock so it can never cover the
 * destination field.
 */
export function RidesActiveOrderCard({ className }: { className?: string }) {
  const { data } = useActiveOrders();
  const active = pickActiveOrder(data, 'rides');
  if (!active) return null;
  return (
    <div className={className} data-testid="rides-active-order">
      <ActiveOrderCard order={active.card} more={active.more} />
    </div>
  );
}
