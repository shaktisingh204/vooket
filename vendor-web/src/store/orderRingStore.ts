import { create } from 'zustand';

/** Order statuses that still wait for the store to accept or reject. */
export const RINGING_STATUSES = ['PENDING', 'PLACED', 'SCHEDULED'];

export const DEFAULT_RING_MINUTES = 5;

export interface RingOrder {
  id: number;
  order_number?: string;
  total_amount?: string | number;
  status: string;
  created_at?: string | null;
}

export interface RingAlert {
  orderId: number;
  orderNumber?: string;
  total?: string | number;
  /** When this panel first saw the order (epoch ms); the ring runs from here. */
  startedAt: number;
}

interface OrderRingState {
  identity: string;
  alerts: RingAlert[];
  ringMinutes: number;
  /** The browser allowed sound for this page (after a click). */
  soundEnabled: boolean;
  /** The last attempt to ring was blocked by the browser. */
  soundBlocked: boolean;
  setRingMinutes: (minutes: number) => void;
  setSoundEnabled: (enabled: boolean) => void;
  setSoundBlocked: (blocked: boolean) => void;
  /**
   * Feed the orders the panel currently sees. New waiting orders start an
   * alert; alerts for orders that are no longer waiting (accepted, rejected,
   * cancelled) end.
   */
  sync: (identity: string, orders: RingOrder[], now?: number) => void;
  /** The store accepted or rejected this order in this tab. */
  resolve: (orderId: number) => void;
  /** The store opened this order from the alert: it stops ringing for it. */
  acknowledge: (orderId: number) => void;
  /** "Stop ring": the store has seen every current alert. */
  acknowledgeAll: () => void;
}

const ACK_PREFIX = 'vendor-order-ring-ack:';
const MAX_REMEMBERED = 200;

function readAcknowledged(identity: string): number[] {
  try {
    const raw = window.localStorage.getItem(ACK_PREFIX + identity);
    const parsed: unknown = raw ? JSON.parse(raw) : [];
    return Array.isArray(parsed) ? parsed.filter((v): v is number => typeof v === 'number') : [];
  } catch {
    return [];
  }
}

function writeAcknowledged(identity: string, ids: number[]): void {
  try {
    window.localStorage.setItem(ACK_PREFIX + identity, JSON.stringify(ids.slice(-MAX_REMEMBERED)));
  } catch {
    // Storage blocked: acknowledgements last for this page only.
  }
}

/** Ids already seen per account, so a refetch never restarts a ring. */
const seenByIdentity = new Map<string, Set<number>>();

export const isRingingStatus = (status: string): boolean => RINGING_STATUSES.includes(status.toUpperCase());

/** The ring for an alert stops this many ms after it started. */
export const ringEndsAt = (alert: RingAlert, ringMinutes: number): number => alert.startedAt + ringMinutes * 60_000;

/** Alerts still inside their ring window. */
export const activeAlerts = (alerts: RingAlert[], ringMinutes: number, now = Date.now()): RingAlert[] =>
  alerts.filter((a) => ringEndsAt(a, ringMinutes) > now);

export const useOrderRingStore = create<OrderRingState>((set, get) => ({
  identity: '',
  alerts: [],
  ringMinutes: DEFAULT_RING_MINUTES,
  soundEnabled: false,
  soundBlocked: false,
  setRingMinutes: (minutes) =>
    set({ ringMinutes: Number.isFinite(minutes) && minutes > 0 ? minutes : DEFAULT_RING_MINUTES }),
  setSoundEnabled: (enabled) => set({ soundEnabled: enabled, soundBlocked: enabled ? false : get().soundBlocked }),
  setSoundBlocked: (blocked) => set({ soundBlocked: blocked }),
  sync: (identity, orders, now = Date.now()) => {
    if (!identity) return;
    const state = get();
    const switched = state.identity !== identity;
    let seen = seenByIdentity.get(identity);
    const firstLook = !seen;
    if (!seen) {
      seen = new Set();
      seenByIdentity.set(identity, seen);
    }

    const waiting = orders.filter((o) => isRingingStatus(o.status));
    const waitingIds = new Set(waiting.map((o) => o.id));
    const acknowledged = new Set(readAcknowledged(identity));
    const windowMs = state.ringMinutes * 60_000;

    // Orders that stopped waiting end their alert.
    const kept = (switched ? [] : state.alerts).filter((a) => waitingIds.has(a.orderId));
    const known = new Set(kept.map((a) => a.orderId));
    const added: RingAlert[] = [];

    for (const order of waiting) {
      if (seen.has(order.id)) continue;
      seen.add(order.id);
      if (known.has(order.id) || acknowledged.has(order.id)) continue;

      let startedAt = now;
      if (firstLook) {
        // Opening the panel: only orders placed inside the ring window ring,
        // and only for what is left of it.
        const created = order.created_at ? Date.parse(order.created_at) : NaN;
        if (Number.isFinite(created)) {
          if (now - created >= windowMs) continue;
          startedAt = Math.min(now, created);
        }
      }
      added.push({ orderId: order.id, orderNumber: order.order_number, total: order.total_amount, startedAt });
    }

    if (switched || added.length > 0 || kept.length !== state.alerts.length) {
      set({ identity, alerts: [...added, ...kept] });
    }
  },
  resolve: (orderId) => set({ alerts: get().alerts.filter((a) => a.orderId !== orderId) }),
  acknowledge: (orderId) => {
    const { identity, alerts } = get();
    if (identity) writeAcknowledged(identity, [...readAcknowledged(identity), orderId]);
    set({ alerts: alerts.filter((a) => a.orderId !== orderId) });
  },
  acknowledgeAll: () => {
    const { identity, alerts } = get();
    if (identity && alerts.length > 0) {
      writeAcknowledged(identity, [...readAcknowledged(identity), ...alerts.map((a) => a.orderId)]);
    }
    set({ alerts: [] });
  },
}));

/** Test helper: forget every account's seen orders. */
export function resetOrderRingMemory(): void {
  seenByIdentity.clear();
}
