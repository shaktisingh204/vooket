import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { BellRing, Printer, Volume2 } from 'lucide-react';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { useThermalWidth } from '@/components/orders/PrintBillButtons';
import { getIncludeKot, setIncludeKot, THERMAL_WIDTHS } from '@/lib/printBill';
import { startOrderRing, stopOrderRing, unlockOrderRing } from '@/lib/orderRing';
import { activeAlerts, useOrderRingStore } from '@/store/orderRingStore';

const TEST_RING_MS = 3000;

const DISMISS_KEY = 'vendor-order-alerts-info-dismissed';

function readDismissed(): boolean {
  try {
    return window.localStorage.getItem(DISMISS_KEY) === '1';
  } catch {
    return false;
  }
}

/**
 * Tells the store, before it matters, how new orders ring and how bills are
 * printed. The full card (store settings) also holds the per-browser print
 * choices; the compact card (dashboard) links there.
 */
export function OrderAlertsInfoCard({ compact = false }: { compact?: boolean }) {
  const { ringMinutes, soundEnabled, setSoundEnabled, alerts } = useOrderRingStore();
  const [width, setWidth] = useThermalWidth();
  const [kot, setKot] = useState(getIncludeKot);
  const [testing, setTesting] = useState(false);
  const testTimer = useRef<number | null>(null);
  const [dismissed, setDismissed] = useState(() => compact && readDismissed());

  useEffect(
    () => () => {
      if (testTimer.current !== null) window.clearTimeout(testTimer.current);
    },
    [],
  );

  const enableSound = () => {
    void unlockOrderRing().then(setSoundEnabled);
  };

  const testRing = () => {
    void startOrderRing().then((ok) => {
      setSoundEnabled(ok);
      if (!ok) return;
      setTesting(true);
      testTimer.current = window.setTimeout(() => {
        // Never cut off a real ring that started meanwhile.
        const state = useOrderRingStore.getState();
        if (activeAlerts(state.alerts, state.ringMinutes).length === 0) stopOrderRing();
        setTesting(false);
      }, TEST_RING_MS);
    });
  };

  const dismiss = () => {
    try {
      window.localStorage.setItem(DISMISS_KEY, '1');
    } catch {
      // Storage blocked: hidden for this page only.
    }
    setDismissed(true);
  };

  if (dismissed) return null;

  return (
    <Card className="border-amber-200 bg-amber-50/40">
      <div className="flex items-start gap-3">
        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700">
          <BellRing className="h-5 w-5" />
        </span>
        <div className="min-w-0 flex-1">
          <h2 className="font-bold text-neutral-900">New-order ring and bill printing</h2>

          <ul className="mt-2 list-disc space-y-1.5 pl-5 text-sm text-neutral-700">
            <li>
              When a new order arrives, this panel rings on loop for up to <strong>{ringMinutes} minutes</strong>, or
              until you accept it, reject it, open it from the banner or press <strong>Stop ring</strong>. A blinking
              banner shows on every page.
            </li>
            <li>
              Keep this tab open and your computer volume up. Browsers need one click before they can play sound, so
              click <strong>Enable order sound</strong> after you log in.
            </li>
            <li>
              Every order has <strong>Print bill</strong> (A4 page) and <strong>Print thermal bill</strong> (58mm or
              80mm receipt printer) buttons, in the orders list and in the order details.
            </li>
            <li>
              The thermal bill starts with a kitchen order ticket (KOT): items and quantities in large print, to tear
              off for the kitchen.
            </li>
          </ul>

          <div className="mt-4 flex flex-wrap items-center gap-2">
            {soundEnabled ? (
              <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-200">
                <Volume2 className="h-3.5 w-3.5" /> Order sound is on
              </span>
            ) : (
              <Button size="sm" onClick={enableSound}>
                <Volume2 className="h-3.5 w-3.5" /> Enable order sound
              </Button>
            )}
            <Button size="sm" variant="outline" onClick={testRing} disabled={testing || alerts.length > 0}>
              <BellRing className="h-3.5 w-3.5" /> {testing ? 'Ringing…' : 'Test ring'}
            </Button>
            {compact && (
              <>
                <Link to="/store-settings" className="text-xs font-semibold text-brand-600 hover:text-brand-700">
                  Printer settings
                </Link>
                <Button size="sm" variant="ghost" className="ml-auto" onClick={dismiss}>
                  Got it
                </Button>
              </>
            )}
          </div>

          {!compact && (
            <div className="mt-4 rounded-xl border border-ink-100 bg-white p-4">
              <p className="flex items-center gap-2 text-sm font-semibold text-neutral-900">
                <Printer className="h-4 w-4" /> Thermal printer on this computer
              </p>
              <div className="mt-3 flex flex-wrap items-center gap-4 text-sm text-neutral-700">
                <label className="inline-flex items-center gap-2">
                  Paper width
                  <select
                    className="h-9 rounded-lg border border-ink-200 bg-white px-2 text-sm"
                    value={width}
                    onChange={(e) => setWidth(Number(e.target.value) === 58 ? 58 : 80)}
                  >
                    {THERMAL_WIDTHS.map((w) => (
                      <option key={w} value={w}>
                        {w}mm
                      </option>
                    ))}
                  </select>
                </label>
                <label className="inline-flex items-center gap-2">
                  <input
                    type="checkbox"
                    className="h-4 w-4 rounded border-ink-200"
                    checked={kot}
                    onChange={(e) => {
                      setKot(e.target.checked);
                      setIncludeKot(e.target.checked);
                    }}
                  />
                  Print the kitchen ticket (KOT) with thermal bills
                </label>
              </div>
              <p className="mt-2 text-xs text-neutral-500">
                In the print window, pick your receipt printer and set margins to none for the best fit.
              </p>
            </div>
          )}
        </div>
      </div>
    </Card>
  );
}
