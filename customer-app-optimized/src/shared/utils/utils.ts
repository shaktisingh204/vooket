import type { Product } from '@/shared/types/catalog';

/**
 * Whole-rupee amount under the client's rounding rule: a fractional part ABOVE
 * 50 paise rounds up, 50 paise or below rounds down (100.30 -> 100,
 * 100.50 -> 100, 100.51 -> 101). Mirrors PlatformMarkupService on the server.
 * Works in integer paise so float noise (100.5000001) cannot flip the result.
 */
export function roundRupees(value: number): number {
  if (!Number.isFinite(value)) return 0;
  if (value < 0) return -roundRupees(-value);
  const paise = Math.round(value * 100);
  const rupees = Math.floor(paise / 100);
  return paise % 100 > 50 ? rupees + 1 : rupees;
}

/**
 * Customer-facing amount. The client rule is "do not display decimal values
 * to customers", so every amount is shown in whole rupees ("₹120"),
 * rounded with roundRupees. The server already prices catalogue items and
 * bill lines in whole rupees; this keeps any legacy paise value off screen.
 */
export function formatCurrency(value: string | number, currency = 'INR'): string {
  const num = typeof value === 'string' ? parseFloat(value) : value;
  if (num == null || Number.isNaN(num)) return '\u20B90';
  return new Intl.NumberFormat('en-IN', {
    style: 'currency',
    currency,
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
  }).format(roundRupees(num));
}

export function formatDate(iso: string): string {
  const d = new Date(iso);
  return d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });
}

export function formatDateTime(iso: string): string {
  const d = new Date(iso);
  return `${d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })} \u00B7 ${d.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' })}`;
}

export function timeFromNow(iso: string): string {
  const diff = Date.now() - new Date(iso).getTime();
  const mins = Math.floor(diff / 60000);
  if (mins < 1) return 'just now';
  if (mins < 60) return `${mins}m ago`;
  const hours = Math.floor(mins / 60);
  if (hours < 24) return `${hours}h ago`;
  const days = Math.floor(hours / 24);
  return `${days}d ago`;
}

export function ratingLabel(rating: string | number | null | undefined): string {
  if (rating === null || rating === undefined || rating === '') return 'New';
  const r = parseFloat(String(rating));
  return Number.isNaN(r) ? 'New' : r.toFixed(1);
}

export function isOrderPaid(paymentStatus: string | null | undefined): boolean {
  const s = (paymentStatus ?? '').toLowerCase();
  return s === 'paid' || s === 'success' || s === 'refunded' || s === 'partially_refunded';
}

export type OrderPaymentBadgeTone = 'success' | 'neutral' | 'warning';

/**
 * The payment badge of an order's "Bill details" card.
 *
 * A cancelled or rejected order that was never paid reads "Not charged"
 * (not "pending", which sounds like money is still owed). One that was paid
 * reads "Refunded" / "Refund in progress" from the backend's refund fields
 * (`payment_status` REFUNDED, `refund_status` completed / pending / partial).
 * Every other case keeps the raw payment status.
 */
export function orderPaymentBadge(order: {
  status?: string | null;
  payment_status?: string | null;
  refund_status?: string | null;
}): { label: string; tone: OrderPaymentBadgeTone } {
  const payment = (order.payment_status ?? '').toLowerCase();
  const fallback = {
    label: (order.payment_status ?? 'pending').replace(/_/g, ' '),
    tone: (isOrderPaid(order.payment_status) ? 'success' : 'neutral') as OrderPaymentBadgeTone,
  };
  const status = (order.status ?? '').toUpperCase();
  if (!status.includes('CANCEL') && status !== 'REJECTED') return fallback;

  if (payment === '' || payment === 'pending' || payment === 'unpaid') {
    return { label: 'Not charged', tone: 'neutral' };
  }
  const refund = (order.refund_status ?? '').toLowerCase();
  if (payment === 'refunded' || refund === 'completed') return { label: 'Refunded', tone: 'success' };
  if (refund === 'pending' || refund === 'partial' || payment === 'partially_refunded') {
    return { label: 'Refund in progress', tone: 'warning' };
  }
  return fallback;
}

/**
 * Order statuses at or after vendor acceptance.
 *
 * Mirrors the backend state machine (OrderStateMachine): a food order starts at
 * PENDING (legacy PLACED) and moves to ACCEPTED/CONFIRMED once the vendor
 * accepts, then through preparation and dispatch to DELIVERED. Once an order
 * reaches any of these statuses the customer can no longer Cancel or Reorder it.
 */
const VENDOR_ACCEPTED_OR_LATER_STATUSES = [
  'ACCEPTED',
  'CONFIRMED',
  'PREPARING',
  // Grocery preparation (pick / pack) steps.
  'PICKING',
  'PROCESSING',
  'PACKING',
  'PACKED',
  'READY',
  'PARTNER_ASSIGNED',
  'PICKED_UP',
  'OUT_FOR_DELIVERY',
  'ARRIVED',
  'DELIVERED',
];

export function isOrderPastVendorAcceptance(status: string | null | undefined): boolean {
  return !!status && VENDOR_ACCEPTED_OR_LATER_STATUSES.includes(status);
}

export function discountPercent(p: Product): number | null {
  if (p.compare_at_price === null || p.compare_at_price === undefined) return null;
  const mrp = parseFloat(p.compare_at_price);
  const price = parseFloat(p.price);
  if (mrp <= 0 || mrp <= price) return null;
  return Math.round(((mrp - price) / mrp) * 100);
}

export function formatINR(value: string | number): string {
  const num = typeof value === 'string' ? parseFloat(value) : value;
  if (num == null || Number.isNaN(num)) return '\u20B90';
  return `\u20B9${roundRupees(num).toLocaleString('en-IN')}`;
}

/** Struck-through compare-at total for a cart line, or null when it is not above the line total. */
export function cartLineCompareTotal(
  compareAt: string | number | null | undefined,
  quantity: number,
  lineTotal: string | number,
): number | null {
  if (compareAt === null || compareAt === undefined || compareAt === '') return null;
  const total = Number(compareAt) * quantity;
  const paid = Number(lineTotal);
  if (!Number.isFinite(total) || !Number.isFinite(paid) || total <= paid) return null;
  return total;
}
