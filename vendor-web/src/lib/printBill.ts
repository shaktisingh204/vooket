import { orderBillsApi, type BillLayout, type ThermalWidth } from '@/repositories/orderBills';

/**
 * Bill printing for the vendor panel.
 *
 * The backend renders the bill (A4 or 58mm / 80mm thermal) as HTML behind the
 * vendor's bearer token. We fetch it, load it into a hidden iframe and call
 * print() on that frame, so the vendor never leaves the orders page and no
 * popup blocker gets in the way.
 *
 * The thermal width and the kitchen ticket (KOT) choice are per-browser
 * preferences: the printer belongs to the counter, not to the account.
 */

const WIDTH_KEY = 'vendor-print-thermal-width';
const KOT_KEY = 'vendor-print-thermal-kot';

export const THERMAL_WIDTHS: ThermalWidth[] = [58, 80];

export function getThermalWidth(): ThermalWidth {
  try {
    return window.localStorage.getItem(WIDTH_KEY) === '58' ? 58 : 80;
  } catch {
    return 80;
  }
}

export function setThermalWidth(width: ThermalWidth): void {
  try {
    window.localStorage.setItem(WIDTH_KEY, String(width));
  } catch {
    // Storage blocked: the choice lasts for this page only.
  }
  window.dispatchEvent(new CustomEvent('vendor-print-settings'));
}

export function getIncludeKot(): boolean {
  try {
    return window.localStorage.getItem(KOT_KEY) !== '0';
  } catch {
    return true;
  }
}

export function setIncludeKot(include: boolean): void {
  try {
    window.localStorage.setItem(KOT_KEY, include ? '1' : '0');
  } catch {
    // Storage blocked: the choice lasts for this page only.
  }
  window.dispatchEvent(new CustomEvent('vendor-print-settings'));
}

let activeFrame: HTMLIFrameElement | null = null;

/** Fetch the bill and open the browser print dialog for it. */
export async function printOrderBill(orderId: number, layout: BillLayout): Promise<void> {
  const html = await orderBillsApi.html(orderId, {
    layout,
    paper: getThermalWidth(),
    kot: getIncludeKot(),
  });

  activeFrame?.remove();
  const frame = document.createElement('iframe');
  frame.setAttribute('aria-hidden', 'true');
  frame.title = 'Order bill';
  frame.style.position = 'fixed';
  frame.style.right = '0';
  frame.style.bottom = '0';
  frame.style.width = '0';
  frame.style.height = '0';
  frame.style.border = '0';
  activeFrame = frame;

  await new Promise<void>((resolve) => {
    frame.onload = () => resolve();
    frame.srcdoc = html;
    document.body.appendChild(frame);
  });

  const win = frame.contentWindow;
  if (!win) throw new Error('Could not open the bill for printing.');
  win.focus();
  win.print();

  // Keep the frame until the dialog closes (print() blocks in most browsers);
  // remove it a little later so a slow print spooler still has the page.
  window.setTimeout(() => {
    if (activeFrame === frame) {
      frame.remove();
      activeFrame = null;
    }
  }, 60_000);
}
