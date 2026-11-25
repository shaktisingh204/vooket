import type { OrderStatus, OrderType } from '@/shared/types/models';

/**
 * Canonical Food order-tracking steps shown in the progress indicator.
 *
 * Backend statuses are many-to-one against these steps (e.g. PENDING and the
 * legacy PLACED both render as the first "Placed" step; ACCEPTED and CONFIRMED
 * both render as "Accepted"), so the tracker never jumps or shows a step the
 * customer never saw. Mirrors customer-web/src/lib/orderStatus.ts.
 */
export const FOOD_TRACKING_FLOW = [
  'PLACED',
  'ACCEPTED',
  'PREPARING',
  'READY',
  'PARTNER_ASSIGNED',
  'PICKED_UP',
  'OUT_FOR_DELIVERY',
  'DELIVERED',
] as const;

export type FoodTrackingStepKey = (typeof FOOD_TRACKING_FLOW)[number];

export const STEP_LABELS: Record<FoodTrackingStepKey, string> = {
  PLACED: 'Placed',
  ACCEPTED: 'Accepted',
  PREPARING: 'Preparing',
  READY: 'Ready',
  PARTNER_ASSIGNED: 'Partner assigned',
  PICKED_UP: 'Picked up',
  OUT_FOR_DELIVERY: 'On the way',
  DELIVERED: 'Delivered',
};

/** Map any backend order status onto its canonical tracking step. */
export function normalizeFoodStatus(status: OrderStatus | string | null | undefined): FoodTrackingStepKey {
  switch (status) {
    case 'ACCEPTED':
    case 'CONFIRMED':
      return 'ACCEPTED';
    case 'PREPARING':
    case 'PICKING':
    case 'PROCESSING':
    case 'PACKING':
    case 'PACKED':
      return 'PREPARING';
    case 'READY':
      return 'READY';
    case 'PARTNER_ASSIGNED':
      return 'PARTNER_ASSIGNED';
    case 'PICKED_UP':
      return 'PICKED_UP';
    case 'OUT_FOR_DELIVERY':
    case 'ARRIVED':
      return 'OUT_FOR_DELIVERY';
    case 'DELIVERED':
      return 'DELIVERED';
    // PENDING / PLACED / SCHEDULED and anything unknown are pre-acceptance.
    default:
      return 'PLACED';
  }
}

export interface OrderStep {
  key: string;
  label: string;
  state: 'done' | 'current' | 'todo';
}

/** Build the tracker steps for the current status (cancelled = no step active). */
export function buildOrderSteps(status: OrderStatus | string, cancelled = false): OrderStep[] {
  const currentStep = normalizeFoodStatus(status);
  const currentIndex = FOOD_TRACKING_FLOW.indexOf(currentStep);
  return FOOD_TRACKING_FLOW.map((key, idx) => {
    let state: OrderStep['state'] = 'todo';
    if (!cancelled) {
      if (idx < currentIndex) state = 'done';
      else if (idx === currentIndex && status === 'DELIVERED') state = 'done';
      else if (idx === currentIndex) state = 'current';
    }
    return { key, label: STEP_LABELS[key], state };
  });
}

/**
 * Grocery order-tracking steps. Grocery fulfilment is
 * Store accepts -> Picking -> Packing -> Packed -> Delivery partner -> Delivered,
 * so picking and packing are separate visible steps (Food's single
 * "Preparing" step would hide them). Mirrors the backend OrderStateMachine
 * grocery path.
 */
export const GROCERY_TRACKING_FLOW = [
  'PLACED',
  'ACCEPTED',
  'PICKING',
  'PACKING',
  'PACKED',
  'PARTNER_ASSIGNED',
  'OUT_FOR_DELIVERY',
  'DELIVERED',
] as const;

export type GroceryTrackingStepKey = (typeof GROCERY_TRACKING_FLOW)[number];

export const GROCERY_STEP_LABELS: Record<GroceryTrackingStepKey, string> = {
  PLACED: 'Placed',
  ACCEPTED: 'Accepted',
  PICKING: 'Picking',
  PACKING: 'Packing',
  PACKED: 'Packed',
  PARTNER_ASSIGNED: 'Partner assigned',
  OUT_FOR_DELIVERY: 'On the way',
  DELIVERED: 'Delivered',
};

/** Map any backend status of a grocery order onto its tracking step. */
export function normalizeGroceryStatus(status: OrderStatus | string | null | undefined): GroceryTrackingStepKey {
  switch (status) {
    case 'ACCEPTED':
    case 'CONFIRMED':
      return 'ACCEPTED';
    case 'PICKING':
    case 'PROCESSING':
    case 'PREPARING':
      return 'PICKING';
    case 'PACKING':
      return 'PACKING';
    case 'PACKED':
    case 'READY':
      return 'PACKED';
    case 'PARTNER_ASSIGNED':
      return 'PARTNER_ASSIGNED';
    case 'PICKED_UP':
    case 'OUT_FOR_DELIVERY':
    case 'ARRIVED':
      return 'OUT_FOR_DELIVERY';
    case 'DELIVERED':
      return 'DELIVERED';
    default:
      return 'PLACED';
  }
}

/** Tracker steps for a grocery order (cancelled = no step active). */
export function buildGroceryOrderSteps(status: OrderStatus | string, cancelled = false): OrderStep[] {
  const currentIndex = GROCERY_TRACKING_FLOW.indexOf(normalizeGroceryStatus(status));
  return GROCERY_TRACKING_FLOW.map((key, idx) => {
    let state: OrderStep['state'] = 'todo';
    if (!cancelled) {
      if (idx < currentIndex) state = 'done';
      else if (idx === currentIndex && status === 'DELIVERED') state = 'done';
      else if (idx === currentIndex) state = 'current';
    }
    return { key, label: GROCERY_STEP_LABELS[key], state };
  });
}

/**
 * The status a grocery order's progress should be shown at. A partner can be
 * assigned while the store is still working: the backend then keeps the order
 * PARTNER_ASSIGNED and only stamps `picking_at` / `packing_at` / `packed_at`
 * (OrderStateMachine::retainsPartnerAssignment), so the bare status would mark
 * picking and packing as done before they happened. The stamps decide instead.
 */
export function effectiveGroceryStatus(order: {
  status: OrderStatus | string;
  picking_at?: string | null;
  packing_at?: string | null;
  packed_at?: string | null;
  ready_at?: string | null;
}): OrderStatus | string {
  if (String(order.status).toUpperCase() !== 'PARTNER_ASSIGNED') return order.status;
  if (order.packed_at || order.ready_at) return 'PARTNER_ASSIGNED';
  if (order.packing_at) return 'PACKING';
  if (order.picking_at) return 'PICKING';
  // Partner assigned before the store started picking.
  return 'ACCEPTED';
}

/**
 * Food counterpart of effectiveGroceryStatus(). A partner assigned while the
 * kitchen is still working keeps the order PARTNER_ASSIGNED, so the bare
 * status would tick Preparing and Ready before they happened. The
 * `preparing_at` / `ready_at` stamps decide instead.
 */
export function effectiveFoodStatus(order: {
  status: OrderStatus | string;
  preparing_at?: string | null;
  ready_at?: string | null;
}): OrderStatus | string {
  if (String(order.status).toUpperCase() !== 'PARTNER_ASSIGNED') return order.status;
  if (order.ready_at) return 'PARTNER_ASSIGNED';
  if (order.preparing_at) return 'PREPARING';
  // Partner assigned before the kitchen started preparing.
  return 'ACCEPTED';
}

export interface OrderProgress {
  currentKey: FoodTrackingStepKey;
  currentLabel: string;
  /** 0-based index of the current step within the flow. */
  index: number;
  total: number;
  /** 0-100, used by the compact non-scrolling progress bar. */
  percent: number;
}

/**
 * Compact progress derived from the real backend status. Replaces the old
 * horizontally-scrolling timeline: callers render a single current label plus a
 * short progress bar instead of every step.
 */
export function orderProgress(status: OrderStatus | string, cancelled = false): OrderProgress {
  const currentKey = normalizeFoodStatus(status);
  const total = FOOD_TRACKING_FLOW.length;
  const index = Math.max(0, FOOD_TRACKING_FLOW.indexOf(currentKey));
  const stepReached = status === 'DELIVERED' ? total : index + 1;
  const percent = cancelled ? 0 : Math.round((stepReached / total) * 100);
  return {
    currentKey,
    currentLabel: STEP_LABELS[currentKey],
    index,
    total,
    percent,
  };
}

/** Prominent status heading for the tracking hero. */
export function orderStatusHeading(status: OrderStatus | string, orderType: OrderType | string): string {
  if (status === 'CANCELLED') return 'Order cancelled';
  const store = orderType === 'grocery' ? 'store' : 'restaurant';
  switch (status) {
    case 'SCHEDULED':
      return 'Your order is scheduled';
    case 'PENDING':
    case 'PLACED':
      return `Waiting for ${store} confirmation`;
    case 'ACCEPTED':
    case 'CONFIRMED':
      return `${orderType === 'grocery' ? 'Store' : 'Restaurant'} has accepted your order`;
    case 'PICKING':
    case 'PROCESSING':
      return orderType === 'grocery' ? 'Picking your items' : 'Preparing your order';
    case 'PACKING':
      return 'Packing your order';
    case 'PACKED':
      return orderType === 'grocery' ? 'Your order is packed' : 'Preparing your order';
    case 'PREPARING':
      return 'Preparing your order';
    case 'READY':
      return 'Your order is ready for pickup';
    case 'PARTNER_ASSIGNED':
      return 'Your delivery partner is waiting to pick up your order';
    case 'PICKED_UP':
      return 'Your order has been picked up';
    case 'OUT_FOR_DELIVERY':
      return 'Your order is on its way';
    case 'ARRIVED':
      return 'Your delivery partner has arrived';
    case 'DELIVERED':
      return orderType === 'grocery' ? 'Order delivered' : 'Enjoy your meal! Order delivered';
    default:
      return 'Tracking your order';
  }
}

/**
 * Delivery-partner banner copy. Shown only while a partner is assigned to a
 * non-terminal order; the message changes as the order moves through dispatch.
 */
export function partnerBannerMessage(status: OrderStatus | string): string | null {
  switch (status) {
    case 'PARTNER_ASSIGNED':
      return 'Your delivery partner is waiting to pick up your order';
    case 'PICKED_UP':
      return 'Your delivery partner has picked up your order';
    case 'OUT_FOR_DELIVERY':
      return 'Your delivery partner is heading to you';
    case 'ARRIVED':
      return 'Your delivery partner has arrived';
    default:
      return null;
  }
}

/** True once the order has reached a terminal state (delivered or cancelled). */
export function isTerminalStatus(status: OrderStatus | string): boolean {
  const normalized = String(status).toUpperCase();
  return normalized === 'DELIVERED' || normalized === 'CANCELLED';
}

export interface OrderStatusBand {
  /** Short headline for the tracking header band ("Preparing your order", "On the way"…). */
  title: string;
  /** One-line explanation under the headline. Never repeats the title. */
  subtitle: string;
}

/**
 * Copy for the brand-coloured status band at the top of the order tracking
 * screen. Derived only from the backend status; the ETA is shown separately.
 */
export function orderStatusBand(status: OrderStatus | string, orderType: OrderType | string): OrderStatusBand {
  const grocery = orderType === 'grocery';
  const store = grocery ? 'store' : 'restaurant';
  switch (String(status).toUpperCase()) {
    case 'CANCELLED':
      return { title: 'Order cancelled', subtitle: 'Any eligible refund is on its way' };
    case 'REJECTED':
      return { title: 'Order not accepted', subtitle: `The ${store} could not take this order` };
    case 'FAILED':
      return { title: 'Order failed', subtitle: 'Something went wrong with this order' };
    case 'SCHEDULED':
      return { title: 'Order scheduled', subtitle: 'We will start preparing it in time for your slot' };
    case 'PENDING':
    case 'PLACED':
      return { title: 'Order placed', subtitle: `Waiting for ${store} confirmation` };
    case 'ACCEPTED':
    case 'CONFIRMED':
      return { title: 'Order confirmed', subtitle: `${grocery ? 'Store' : 'Restaurant'} has accepted your order` };
    case 'PICKING':
    case 'PROCESSING':
      return grocery
        ? { title: 'Picking your items', subtitle: 'The store is collecting your items' }
        : { title: 'Preparing your order', subtitle: 'Your food is being prepared' };
    case 'PACKING':
      return { title: 'Packing your order', subtitle: 'Your items are being packed' };
    case 'PACKED':
      return grocery
        ? { title: 'Your order is packed', subtitle: 'Waiting for the delivery partner' }
        : { title: 'Preparing your order', subtitle: 'Your food is being prepared' };
    case 'PREPARING':
      return { title: 'Preparing your order', subtitle: grocery ? 'Your items are being prepared' : 'Your food is being prepared' };
    case 'READY':
      return { title: 'Order ready', subtitle: 'Waiting for the delivery partner to pick it up' };
    case 'PARTNER_ASSIGNED':
      return { title: 'Partner on the way to pickup', subtitle: `Your delivery partner is heading to the ${store}` };
    case 'PICKED_UP':
      return { title: 'Order picked up', subtitle: 'Your order has been picked up' };
    case 'OUT_FOR_DELIVERY':
      return { title: 'On the way', subtitle: 'Your order is on its way' };
    case 'ARRIVED':
      return { title: 'Arriving', subtitle: 'Your delivery partner has arrived' };
    case 'DELIVERED':
    case 'COMPLETED':
      return { title: 'Delivered', subtitle: grocery ? 'Your order was delivered' : 'Enjoy your meal!' };
    default:
      return { title: 'Tracking your order', subtitle: 'We will update this as your order moves' };
  }
}
