import { create } from 'zustand';
import { playAlertSound, stopAlertSound } from '@/lib/sound';

export interface PendingAlert {
  orderId: number;
  orderNumber?: string;
  total?: string | number;
}

/** Default ring length; the admin setting from /vendor/order-alerts/settings overrides it. */
export const DEFAULT_RING_MINUTES = 5;

interface AlertState {
  alerts: PendingAlert[];
  realtime: boolean;
  /** The ringtone is playing (new order, inside the ring window, not yet acted on). */
  ringing: boolean;
  ringMinutes: number;
  push: (alert: PendingAlert) => void;
  dismiss: (orderId?: number) => void;
  /** "Stop ring": silence the ringtone but keep the banner until the orders are handled. */
  stopRing: () => void;
  setRealtime: (v: boolean) => void;
  setRingMinutes: (minutes: number) => void;
}

let ringTimer: ReturnType<typeof setTimeout> | null = null;

function clearRingTimer(): void {
  if (ringTimer !== null) {
    clearTimeout(ringTimer);
    ringTimer = null;
  }
}

export const useAlertStore = create<AlertState>((set, get) => ({
  alerts: [],
  realtime: false,
  ringing: false,
  ringMinutes: DEFAULT_RING_MINUTES,
  push: (alert) => {
    if (get().alerts.some((a) => a.orderId === alert.orderId)) return;
    set({ alerts: [...get().alerts, alert], ringing: true });
    playAlertSound();
    // Each new order rings for up to the ring window, then goes quiet; the
    // banner stays until the order is accepted, rejected or dismissed.
    clearRingTimer();
    ringTimer = setTimeout(() => {
      ringTimer = null;
      stopAlertSound();
      set({ ringing: false });
    }, get().ringMinutes * 60_000);
  },
  dismiss: (orderId) => {
    const rest = orderId === undefined ? [] : get().alerts.filter((a) => a.orderId !== orderId);
    set({ alerts: rest });
    if (rest.length === 0) {
      clearRingTimer();
      stopAlertSound();
      set({ ringing: false });
    }
  },
  stopRing: () => {
    clearRingTimer();
    stopAlertSound();
    set({ ringing: false });
  },
  setRealtime: (v) => set({ realtime: v }),
  setRingMinutes: (minutes) =>
    set({ ringMinutes: Number.isFinite(minutes) && minutes > 0 ? minutes : DEFAULT_RING_MINUTES }),
}));
