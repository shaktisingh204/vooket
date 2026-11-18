export const NEW_STATUSES = ['PLACED', 'PENDING', 'SCHEDULED'];
export const HISTORY_STATUSES = ['DELIVERED', 'CANCELLED', 'REJECTED', 'REFUNDED', 'FAILED'];

export const isNewOrder = (status: string) => NEW_STATUSES.includes(status.toUpperCase());

export const statusLabel = (status: string, pickPack: boolean): string => {
  const s = status.toUpperCase();
  const map: Record<string, string> = {
    PLACED: 'New',
    PENDING: 'New',
    SCHEDULED: 'Scheduled',
    ACCEPTED: 'Accepted',
    CONFIRMED: 'Accepted',
    PREPARING: pickPack ? 'Packing' : 'Preparing',
    PICKING: 'Picking',
    PACKING: 'Packing',
    PROCESSING: 'Processing',
    PACKED: 'Packed',
    READY: 'Ready for pickup',
    PARTNER_ASSIGNED: 'Partner assigned',
    PICKED_UP: 'Picked up',
    OUT_FOR_DELIVERY: 'Out for delivery',
    ARRIVED: 'Arrived',
    DELIVERED: 'Delivered',
    CANCELLED: 'Cancelled',
  };
  return map[s] ?? s.replace(/_/g, ' ').toLowerCase();
};

export const statusColor = (status: string): string => {
  const s = status.toUpperCase();
  if (NEW_STATUSES.includes(s)) return '#D72022';
  if (['DELIVERED'].includes(s)) return '#15803d';
  if (['CANCELLED', 'REJECTED', 'FAILED'].includes(s)) return '#6b7280';
  if (['READY', 'PACKED'].includes(s)) return '#2563eb';
  return '#b45309';
};

export type OrderAction =
  | { kind: 'accept' }
  | { kind: 'reject' }
  | { kind: 'status'; status: string; label: string }
  | { kind: 'picking' }
  | { kind: 'packing' };

/**
 * Fallback vendor actions derived from the status alone, for a payload that
 * lacks `vendor_actions`. Restaurants: accept → preparing → ready.
 * Grocery / dark stores: accept → picking → packing → ready (C10).
 * PARTNER_ASSIGNED is deliberately absent: the vendor's progress then lives
 * in stage timestamps, so only the server's `vendor_actions` can tell.
 */
export function nextActions(status: string, pickPack: boolean): OrderAction[] {
  const s = status.toUpperCase();
  if (NEW_STATUSES.includes(s)) return [{ kind: 'accept' }, { kind: 'reject' }];
  if (pickPack) {
    if (['ACCEPTED', 'CONFIRMED'].includes(s)) return [{ kind: 'picking' }, { kind: 'reject' }];
    if (['PICKING', 'PROCESSING'].includes(s)) return [{ kind: 'packing' }];
    if (['PACKING', 'PACKED', 'PREPARING'].includes(s)) return [{ kind: 'status', status: 'ready', label: 'Mark packed & ready' }];
    return [];
  }
  if (['ACCEPTED', 'CONFIRMED'].includes(s))
    return [{ kind: 'status', status: 'preparing', label: 'Start preparing' }, { kind: 'reject' }];
  if (s === 'PREPARING') return [{ kind: 'status', status: 'ready', label: 'Mark ready' }];
  return [];
}

const serverAction = (action: string, pickPack: boolean): OrderAction | null => {
  switch (action.toLowerCase()) {
    case 'accepted':
    case 'confirmed':
      return { kind: 'accept' };
    case 'cancelled':
      return { kind: 'reject' };
    case 'picking':
    case 'processing':
      return { kind: 'picking' };
    case 'packing':
      return { kind: 'packing' };
    case 'preparing':
      return { kind: 'status', status: 'preparing', label: pickPack ? 'Start packing' : 'Start preparing' };
    case 'packed':
      return { kind: 'status', status: 'packed', label: 'Mark packed' };
    case 'ready':
      return { kind: 'status', status: 'ready', label: pickPack ? 'Mark packed & ready' : 'Mark ready' };
    default:
      return null;
  }
};

/**
 * Vendor actions for an order: the server's `vendor_actions` when present
 * (it knows the preparation progress of a partner-held order and rejects
 * anything else with 409), otherwise the status-only fallback.
 */
export function orderActions(
  order: { status: string; vendor_actions?: string[] | null },
  pickPack: boolean,
): OrderAction[] {
  if (Array.isArray(order.vendor_actions)) {
    return order.vendor_actions
      .map((a) => serverAction(a, pickPack))
      .filter((a): a is OrderAction => a !== null);
  }
  return nextActions(order.status, pickPack);
}

export const money = (v: string | number | null | undefined): string => {
  const n = Number(v ?? 0);
  return `₹${(Number.isFinite(n) ? n : 0).toFixed(2)}`;
};

export const shortDate = (iso?: string | null): string => {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
};
