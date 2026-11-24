import { useEffect, useRef } from 'react';
import { AppState } from 'react-native';
import * as Notifications from 'expo-notifications';
import { useQueryClient } from '@tanstack/react-query';
import { ORDER_POLL_MS } from '@/lib/config';
import { isNewOrder } from '@/lib/orderStatus';
import { onRealtimeConnection, isRealtimeConnected, subscribePrivate } from '@/lib/realtime';
import { ordersApi } from '@/repositories/vendor';
import { orderBillsApi } from '@/repositories/orderBills';
import type { VendorOrder } from '@/lib/types';
import { useAlertStore } from '@/store/alertStore';

type OrderEvent = { order_id?: number; id?: number; order_number?: string; total_amount?: string | number; status?: string };

/**
 * New-order alerting for the whole signed-in app:
 *  - Reverb private channel vendor.{id}: 'order.new', 'order.cancelled', 'order.status' (C3)
 *  - push notifications received in the foreground (C2)
 *  - polling fallback of the active order list whenever realtime is not connected
 * Every source raises the same in-app alert (looping sound + banner).
 */
export function useNewOrderAlerts(vendorId: number | undefined) {
  const qc = useQueryClient();
  const seen = useRef<Set<number> | null>(null);
  const push = useAlertStore((s) => s.push);
  const dismiss = useAlertStore((s) => s.dismiss);
  const setRealtime = useAlertStore((s) => s.setRealtime);
  const setRingMinutes = useAlertStore((s) => s.setRingMinutes);

  // How long a new order rings (admin setting, default 5 minutes).
  useEffect(() => {
    if (!vendorId) return;
    let active = true;
    orderBillsApi
      .alertSettings()
      .then((settings) => {
        if (active && settings?.ring_minutes) setRingMinutes(Number(settings.ring_minutes));
      })
      .catch(() => undefined);
    return () => {
      active = false;
    };
  }, [vendorId, setRingMinutes]);

  // Realtime subscription
  useEffect(() => {
    if (!vendorId) return;
    let unsub: () => void = () => undefined;
    let cancelled = false;
    const refresh = () => {
      qc.invalidateQueries({ queryKey: ['orders'] });
      qc.invalidateQueries({ queryKey: ['dashboard'] });
      // The inbox row is written by a queued job; refresh the bell shortly after.
      setTimeout(() => qc.invalidateQueries({ queryKey: ['notifications'] }), 3000);
    };
    subscribePrivate(`vendor.${vendorId}`, {
      'order.new': (p) => {
        const e = (p ?? {}) as OrderEvent;
        const id = Number(e.order_id ?? e.id);
        if (id) {
          seen.current?.add(id);
          push({ orderId: id, orderNumber: e.order_number, total: e.total_amount });
        }
        refresh();
      },
      'order.cancelled': (p) => {
        const e = (p ?? {}) as OrderEvent;
        const id = Number(e.order_id ?? e.id);
        if (id) dismiss(id);
        refresh();
      },
      'order.status': () => refresh(),
    }).then((u) => {
      if (cancelled) u();
      else unsub = u;
    });
    const off = onRealtimeConnection(setRealtime);
    setRealtime(isRealtimeConnected());
    return () => {
      cancelled = true;
      unsub();
      off();
    };
  }, [vendorId, qc, push, dismiss, setRealtime]);

  // Foreground push notifications
  useEffect(() => {
    const sub = Notifications.addNotificationReceivedListener((n) => {
      const data = (n.request.content.data ?? {}) as OrderEvent & { type?: string; event?: string };
      const id = Number(data.order_id ?? data.id);
      const isCancel =
        data.event === 'vendor.order_cancelled' || data.type === 'order.cancelled' || data.status?.toUpperCase() === 'CANCELLED';
      if (id && isCancel) {
        dismiss(id);
      } else if (id && (data.type === 'order.new' || data.type === 'new_order' || (data.status && isNewOrder(data.status)))) {
        seen.current?.add(id);
        push({ orderId: id, orderNumber: data.order_number });
      }
      qc.invalidateQueries({ queryKey: ['orders'] });
      qc.invalidateQueries({ queryKey: ['notifications'] });
    });
    return () => sub.remove();
  }, [qc, push, dismiss]);

  // Polling fallback
  useEffect(() => {
    if (!vendorId) return;
    let stopped = false;
    /** Dismisses alerts for orders that left the new state; resolves false when any was dropped. */
    const clearStaleAlerts = async (listed: VendorOrder[], fresh: VendorOrder[]): Promise<boolean> => {
      const waiting = new Set(fresh.map((o) => o.id));
      const pending = useAlertStore.getState().alerts.filter((a) => !waiting.has(a.orderId));
      let unchanged = true;
      for (const alert of pending) {
        let status = listed.find((o) => o.id === alert.orderId)?.status;
        if (!status) {
          // The active list hides cancelled orders (and may page a new one out), so ask directly.
          try {
            status = (await ordersApi.get(alert.orderId)).status;
          } catch (e) {
            const code = (e as { status?: number }).status;
            if (code === 404 || code === 403) status = 'CANCELLED';
          }
        }
        if (status && !isNewOrder(status)) {
          dismiss(alert.orderId);
          unchanged = false;
        }
      }
      return unchanged;
    };
    const poll = async () => {
      if (stopped || AppState.currentState !== 'active') return;
      if (isRealtimeConnected() && seen.current) return;
      try {
        const page = await ordersApi.list({ page: 1 });
        const fresh = page.data.filter((o) => isNewOrder(o.status));
        // Without realtime nobody tells us an order was cancelled (or taken
        // on another device): drop every alert whose order is no longer new,
        // which also stops the ringtone once the last one goes.
        const stillNew = await clearStaleAlerts(page.data, fresh);
        if (stopped) return;
        if (seen.current === null) {
          // First load: remember what is already there; alert only for orders still waiting.
          seen.current = new Set(page.data.map((o) => o.id));
          fresh.forEach((o) => push({ orderId: o.id, orderNumber: o.order_number, total: o.total_amount }));
          return;
        }
        let changed = !stillNew;
        fresh.forEach((o) => {
          if (!seen.current!.has(o.id)) {
            seen.current!.add(o.id);
            push({ orderId: o.id, orderNumber: o.order_number, total: o.total_amount });
            changed = true;
          }
        });
        if (changed) {
          qc.invalidateQueries({ queryKey: ['orders'] });
          qc.invalidateQueries({ queryKey: ['dashboard'] });
        }
      } catch {
        // offline / transient — try again next tick
      }
    };
    poll();
    const t = setInterval(poll, ORDER_POLL_MS);
    return () => {
      stopped = true;
      clearInterval(t);
    };
  }, [vendorId, qc, push, dismiss]);
}
