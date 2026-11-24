import { useEffect, useState } from 'react';
import { Printer, ReceiptText } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast';
import { getThermalWidth, printOrderBill, setThermalWidth, THERMAL_WIDTHS } from '@/lib/printBill';
import type { BillLayout, ThermalWidth } from '@/repositories/orderBills';

/** The thermal roll width chosen on this browser, kept in sync across the panel. */
export function useThermalWidth(): [ThermalWidth, (width: ThermalWidth) => void] {
  const [width, setWidth] = useState<ThermalWidth>(getThermalWidth);
  useEffect(() => {
    const onChange = () => setWidth(getThermalWidth());
    window.addEventListener('vendor-print-settings', onChange);
    return () => window.removeEventListener('vendor-print-settings', onChange);
  }, []);
  return [width, setThermalWidth];
}

/**
 * "Print bill" (A4) and "Print thermal bill" (58mm / 80mm receipt with the
 * kitchen ticket) for one order. `compact` is the order-list variant.
 */
export function PrintBillButtons({
  orderId,
  compact = false,
  showWidthPicker = false,
}: {
  orderId: number;
  compact?: boolean;
  showWidthPicker?: boolean;
}) {
  const [busy, setBusy] = useState<BillLayout | null>(null);
  const [width, setWidth] = useThermalWidth();

  const print = async (layout: BillLayout) => {
    setBusy(layout);
    try {
      await printOrderBill(orderId, layout);
    } catch (err) {
      toast(err instanceof Error ? err.message : 'Could not print the bill', 'error');
    } finally {
      setBusy(null);
    }
  };

  return (
    <div className="inline-flex flex-wrap items-center gap-2" onClick={(e) => e.stopPropagation()}>
      <Button
        size="sm"
        variant="outline"
        disabled={busy !== null}
        onClick={() => void print('a4')}
        title="Print an A4 bill"
      >
        <Printer className="h-3.5 w-3.5" />
        {busy === 'a4' ? 'Preparing…' : 'Print bill'}
      </Button>
      <Button
        size="sm"
        variant="outline"
        disabled={busy !== null}
        onClick={() => void print('thermal')}
        title={`Print a ${width}mm thermal receipt`}
      >
        <ReceiptText className="h-3.5 w-3.5" />
        {busy === 'thermal' ? 'Preparing…' : compact ? 'Print thermal bill' : `Print thermal bill (${width}mm)`}
      </Button>
      {showWidthPicker && (
        <label className="inline-flex items-center gap-1.5 text-xs text-neutral-500">
          Paper
          <select
            className="h-8 rounded-lg border border-ink-200 bg-white px-2 text-xs text-neutral-800"
            value={width}
            onChange={(e) => setWidth(Number(e.target.value) === 58 ? 58 : 80)}
            aria-label="Thermal paper width"
          >
            {THERMAL_WIDTHS.map((w) => (
              <option key={w} value={w}>
                {w}mm
              </option>
            ))}
          </select>
        </label>
      )}
    </div>
  );
}
