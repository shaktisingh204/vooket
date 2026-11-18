import { create } from 'zustand';
import { playAlertSound, stopAlertSound } from '@/lib/sound';

export interface PendingAlert {
  orderId: number;
  orderNumber?: string;
  total?: string | number;
}

interface AlertState {
  alerts: PendingAlert[];
  realtime: boolean;
  push: (alert: PendingAlert) => void;
  dismiss: (orderId?: number) => void;
  setRealtime: (v: boolean) => void;
}

export const useAlertStore = create<AlertState>((set, get) => ({
  alerts: [],
  realtime: false,
  push: (alert) => {
    if (get().alerts.some((a) => a.orderId === alert.orderId)) return;
    set({ alerts: [...get().alerts, alert] });
    playAlertSound();
  },
  dismiss: (orderId) => {
    const rest = orderId === undefined ? [] : get().alerts.filter((a) => a.orderId !== orderId);
    set({ alerts: rest });
    if (rest.length === 0) stopAlertSound();
  },
  setRealtime: (v) => set({ realtime: v }),
}));
