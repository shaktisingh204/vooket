import { useEffect, useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { AlertTriangle, X } from 'lucide-react';
import { ordersApi } from '@/repositories/vendor';
import { playNotificationSound } from '@/lib/notificationSound';
import type { VendorOrder } from '@/typings/models';

/** How often the cancelled feed is polled (push arrives in a later wave). */
const POLL_MS = 10_000;

/** Cancellations older than this are history, not something to alert on. */
const MAX_ALERT_AGE_MS = 6 * 60 * 60 * 1000;

const MAX_VISIBLE_ALERTS = 4;

const STORAGE_PREFIX = 'vendor-cancellation-alert-since:';

function readSince(identity: string): number | null {
  try {
    const raw = window.localStorage.getItem(STORAGE_PREFIX + identity);
    const value = raw == null ? NaN : Number(raw);
    return Number.isFinite(value) ? value : null;
  } catch {
    return null;
  }
}

function writeSince(identity: string, value: number): void {
  try {
    window.localStorage.setItem(STORAGE_PREFIX + identity, String(value));
  } catch {
    // Storage blocked (private window): alerts still work for this session.
  }
}

const cancelledAt = (order: VendorOrder): number => (order.cancelled_at ? Date.parse(order.cancelled_at) : NaN);

const who = (type?: string | null): string => {
  switch (type) {
    case 'customer':
      return 'The customer';
    case 'admin':
      return 'Support';
    case 'delivery_partner':
      return 'The delivery partner';
    default:
      return 'Someone';
  }
};

/**
 * Alerts the vendor when an order is cancelled by someone other than the
 * store (customer, admin/support, partner), so they stop preparing it.
 *
 * Polls the most-recently-cancelled orders (the API sorts that tab by
 * `cancelled_at`). The first observation only sets a baseline from the
 * server's own timestamps, so a reload never replays old cancellations; the
 * baseline is kept per account in localStorage so a cancellation that lands
 * while the page is reloading is still shown afterwards.
 */
export function OrderCancellationWatcher({ identity }: { identity: string }) {
  const qc = useQueryClient();
  const navigate = useNavigate();
  const [alerts, setAlerts] = useState<VendorOrder[]>([]);
  const sinceRef = useRef<number | null>(null);
  const seededFor = useRef<string>('');

  const { data } = useQuery({
    queryKey: ['vendor-order-cancellation-feed', identity],
    queryFn: () => ordersApi.list({ status: 'cancelled', per_page: 20 }),
    refetchInterval: POLL_MS,
    refetchIntervalInBackground: true,
    enabled: !!identity,
  });

  useEffect(() => {
    if (!identity || !data) return;
    const orders = data.data;
    const newest = orders.reduce((max, o) => Math.max(max, cancelledAt(o) || 0), 0);

    if (seededFor.current !== identity) {
      seededFor.current = identity;
      const stored = readSince(identity);
      if (stored == null) {
        // First visit on this browser: everything listed is already history.
        sinceRef.current = newest;
        writeSince(identity, newest);
        return;
      }
      sinceRef.current = stored;
    }

    const since = sinceRef.current ?? 0;
    const fresh = orders.filter((o) => {
      const at = cancelledAt(o);
      return (
        Number.isFinite(at) &&
        at > since &&
        Date.now() - at < MAX_ALERT_AGE_MS &&
        o.cancelled_by_type !== 'vendor'
      );
    });

    if (newest > since) {
      sinceRef.current = newest;
      writeSince(identity, newest);
    }

    if (fresh.length === 0) return;

    setAlerts((prev) => {
      const known = new Set(prev.map((a) => a.id));
      return [...fresh.filter((o) => !known.has(o.id)), ...prev].slice(0, MAX_VISIBLE_ALERTS);
    });
    playNotificationSound('notification');
    // Drop the cancelled orders from the active list right away.
    void qc.invalidateQueries({ queryKey: ['vendor-orders'] });
    void qc.invalidateQueries({ queryKey: ['vendor-dashboard'] });
    void qc.invalidateQueries({ queryKey: ['vendor-order-sound-feed'] });
  }, [data, identity, qc]);

  if (alerts.length === 0) return null;

  const dismiss = (id: number) => setAlerts((prev) => prev.filter((a) => a.id !== id));

  return (
    <div
      className="fixed right-4 top-4 z-[70] flex w-[calc(100%-2rem)] max-w-sm flex-col gap-2"
      role="alert"
      aria-live="assertive"
    >
      {alerts.map((order) => (
        <div key={order.id} className="rounded-2xl border border-red-200 bg-white p-4 shadow-float">
          <div className="flex items-start gap-3">
            <span className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-red-50 text-red-600">
              <AlertTriangle className="h-4 w-4" />
            </span>
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold text-neutral-900">Order {order.order_number} cancelled</p>
              <p className="text-xs text-neutral-500">
                {who(order.cancelled_by_type)} cancelled it. Stop preparing this order.
              </p>
              {order.cancel_reason && (
                <p className="mt-1 truncate text-xs text-neutral-600" title={order.cancel_reason}>
                  Reason: {order.cancel_reason}
                </p>
              )}
              <button
                className="mt-2 text-xs font-semibold text-brand-600 hover:text-brand-700"
                onClick={() => {
                  dismiss(order.id);
                  navigate(`/orders?order=${order.id}`);
                }}
              >
                View order
              </button>
            </div>
            <button
              onClick={() => dismiss(order.id)}
              className="rounded-lg p-1 text-neutral-400 hover:bg-ink-50"
              aria-label="Dismiss"
            >
              <X className="h-4 w-4" />
            </button>
          </div>
        </div>
      ))}
    </div>
  );
}
