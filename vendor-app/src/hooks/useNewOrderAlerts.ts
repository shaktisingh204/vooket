import { useEffect, useRef } from 'react';
import { AppState } from 'react-native';
import * as Notifications from 'expo-notifications';
import { useQueryClient } from '@tanstack/react-query';
import { ORDER_POLL_MS } from '@/lib/config';
import { isNewOrder } from '@/lib/orderStatus';
import { onRealtimeConnection, isRealtimeConnected, subscribePrivate } from '@/lib/realtime';
import { ordersApi } from '@/repositories/vendor';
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

  // Realtime subscription
  useEffect(() => {
    if (!vendorId) return;
    let unsub: () => void = () => undefined;
    let cancelled = false;
    const refresh = () => {
      qc.invalidateQueries({ queryKey: ['orders'] });
      qc.invalidateQueries({ queryKey: ['dashboard'] });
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
      const data = (n.request.content.data ?? {}) as OrderEvent & { type?: string };
      const id = Number(data.order_id ?? data.id);
      if (id && (data.type === 'order.new' || data.type === 'new_order' || (data.status && isNewOrder(data.status)))) {
        seen.current?.add(id);
        push({ orderId: id, orderNumber: data.order_number });
      }
      qc.invalidateQueries({ queryKey: ['orders'] });
    });
    return () => sub.remove();
  }, [qc, push]);

  // Polling fallback
  useEffect(() => {
    if (!vendorId) return;
    let stopped = false;
    const poll = async () => {
      if (stopped || AppState.currentState !== 'active') return;
      if (isRealtimeConnected() && seen.current) return;
      try {
        const page = await ordersApi.list({ page: 1 });
        const fresh = page.data.filter((o) => isNewOrder(o.status));
        if (seen.current === null) {
          // First load: remember what is already there; alert only for orders still waiting.
          seen.current = new Set(page.data.map((o) => o.id));
          fresh.forEach((o) => push({ orderId: o.id, orderNumber: o.order_number, total: o.total_amount }));
          return;
        }
        let changed = false;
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
  }, [vendorId, qc, push]);
}
