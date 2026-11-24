import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { BellRing, BellOff, Volume2 } from 'lucide-react';
import { ordersApi } from '@/repositories/vendor';
import { orderBillsApi } from '@/repositories/orderBills';
import { startOrderRing, stopOrderRing, unlockOrderRing } from '@/lib/orderRing';
import { activeAlerts, useOrderRingStore } from '@/store/orderRingStore';
import { formatCurrency } from '@/lib/utils';
import { Button } from '@/components/ui/button';

/** How often the new-order feed is polled (also while the tab is in the background). */
const POLL_MS = 8000;

/**
 * New-order ring for the whole signed-in panel.
 *
 * Polls the vendor's active orders (the same backend-scoped feed the panel
 * already used for its new-order chime). A new order that waits for the store
 * rings on loop — for up to the admin-set ring time (default 5 minutes) or
 * until the store accepts it, rejects it, opens it from the banner or presses
 * "Stop ring" — and shows a blinking banner on every page.
 *
 * Browsers block sound until the page has been clicked once, so until then a
 * notice asks the vendor to "Enable order sound" (any click also does it).
 */
export function OrderRingWatcher({ identity }: { identity: string }) {
  const navigate = useNavigate();
  const {
    alerts,
    ringMinutes,
    soundEnabled,
    soundBlocked,
    sync,
    setRingMinutes,
    setSoundEnabled,
    setSoundBlocked,
    acknowledge,
    acknowledgeAll,
  } = useOrderRingStore();
  const [now, setNow] = useState(() => Date.now());

  const { data } = useQuery({
    queryKey: ['vendor-order-sound-feed'],
    queryFn: () => ordersApi.list({ per_page: 30 }),
    refetchInterval: POLL_MS,
    refetchIntervalInBackground: true,
    enabled: !!identity,
  });

  const { data: settings } = useQuery({
    queryKey: ['vendor-order-alert-settings'],
    queryFn: orderBillsApi.alertSettings,
    staleTime: 10 * 60_000,
    enabled: !!identity,
  });

  useEffect(() => {
    if (settings?.ring_minutes) setRingMinutes(settings.ring_minutes);
  }, [settings, setRingMinutes]);

  useEffect(() => {
    if (identity && data) sync(identity, data.data);
  }, [identity, data, sync]);

  // Re-check the ring window every second while any alert is showing.
  useEffect(() => {
    if (alerts.length === 0) return;
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [alerts.length]);

  const ringing = activeAlerts(alerts, ringMinutes, now);
  const isRinging = ringing.length > 0;

  useEffect(() => {
    if (!isRinging) {
      stopOrderRing();
      return;
    }
    let cancelled = false;
    void startOrderRing().then((ok) => {
      if (!cancelled) setSoundBlocked(!ok);
    });
    return () => {
      cancelled = true;
    };
  }, [isRinging, soundEnabled, setSoundBlocked]);

  useEffect(() => () => stopOrderRing(), []);

  // Any click or key press in the panel also turns the sound on.
  useEffect(() => {
    if (soundEnabled) return;
    const onGesture = () => {
      void unlockOrderRing().then((ok) => {
        if (ok) setSoundEnabled(true);
      });
    };
    window.addEventListener('pointerdown', onGesture, { capture: true });
    window.addEventListener('keydown', onGesture, { capture: true });
    return () => {
      window.removeEventListener('pointerdown', onGesture, { capture: true });
      window.removeEventListener('keydown', onGesture, { capture: true });
    };
  }, [soundEnabled, setSoundEnabled]);

  // Flash the tab title while ringing so a background tab stands out.
  useEffect(() => {
    if (!isRinging) return;
    const original = document.title;
    let flip = false;
    const timer = window.setInterval(() => {
      flip = !flip;
      document.title = flip ? `(${ringing.length}) New order!` : original;
    }, 1000);
    return () => {
      window.clearInterval(timer);
      document.title = original;
    };
  }, [isRinging, ringing.length]);

  const enableSound = () => {
    void unlockOrderRing().then((ok) => {
      setSoundEnabled(ok);
      if (!ok) setSoundBlocked(true);
    });
  };

  if (!identity) return null;

  const first = alerts[0];

  return (
    <>
      {!soundEnabled && alerts.length === 0 && (
        <div
          className="fixed bottom-4 right-4 z-[65] w-[calc(100%-2rem)] max-w-sm rounded-2xl border border-amber-200 bg-white p-4 shadow-float"
          role="status"
        >
          <div className="flex items-start gap-3">
            <span className="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-amber-50 text-amber-600">
              <BellOff className="h-4.5 w-4.5" />
            </span>
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold text-neutral-900">Turn on the new-order sound</p>
              <p className="mt-0.5 text-xs text-neutral-500">
                New orders ring for up to {ringMinutes} minutes. Keep this tab open.
              </p>
              <Button size="sm" className="mt-3" onClick={enableSound}>
                <Volume2 className="h-3.5 w-3.5" /> Enable order sound
              </Button>
            </div>
          </div>
        </div>
      )}

      {first && (
        <div className="fixed inset-x-0 top-3 z-[75] flex justify-center px-4" role="alert" aria-live="assertive">
          <div
            className={`flex w-full max-w-2xl flex-wrap items-center gap-3 rounded-2xl px-4 py-3 text-white shadow-float ${
              isRinging ? 'animate-ring-blink bg-red-600' : 'bg-amber-600'
            }`}
          >
            <BellRing className="h-6 w-6 shrink-0" />
            <div className="min-w-0 flex-1">
              <p className="text-base font-bold">
                {alerts.length > 1 ? `${alerts.length} new orders` : 'New order'}
                {first.orderNumber ? ` #${first.orderNumber}` : ''}
                {first.total !== undefined ? ` · ${formatCurrency(first.total)}` : ''}
              </p>
              <p className="text-xs text-white/90">
                {isRinging
                  ? 'Accept or reject it now. The ring stops when you act on it.'
                  : 'Still waiting for you. The ring has stopped.'}
                {isRinging && soundBlocked && ' Sound is blocked - click "Turn on sound".'}
              </p>
            </div>
            {isRinging && soundBlocked && (
              <Button size="sm" variant="outline" onClick={enableSound}>
                <Volume2 className="h-3.5 w-3.5" /> Turn on sound
              </Button>
            )}
            <Button
              size="sm"
              variant="outline"
              onClick={() => {
                acknowledge(first.orderId);
                navigate(`/orders?order=${first.orderId}`);
              }}
            >
              View order
            </Button>
            <Button size="sm" variant="secondary" onClick={acknowledgeAll}>
              {isRinging ? 'Stop ring' : 'Dismiss'}
            </Button>
          </div>
        </div>
      )}
    </>
  );
}
