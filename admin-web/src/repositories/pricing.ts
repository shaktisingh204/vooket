import { api, apiClient } from '@/lib/api';

/**
 * Vendor pricing with an automatic platform markup
 * (backend: PricingMarkupController, module `pricing`).
 */

export interface MarkupSettings {
  markup_enabled: boolean;
  markup_percent: string;
  food_markup_percent: string | null;
  grocery_markup_percent: string | null;
  markup_stack_commission: boolean;
  /** Grocery customer prices never exceed the whole rupee under the MRP (default on). */
  markup_cap_at_mrp: boolean;
}

export interface ResolvedRate {
  rate: string;
  source: 'vendor' | 'food' | 'grocery' | 'platform' | 'default' | 'preview';
}

export interface VendorMarkupRow {
  vendor_id: number;
  business_name: string;
  vendor_type: string;
  service: 'food' | 'grocery';
  price_markup_rate: string | null;
  effective: ResolvedRate;
  /** Set after an override change: that vendor's products were re-priced. */
  repriced?: RepriceSummary | null;
}

export interface MarkupOverview {
  settings: MarkupSettings;
  effective: { food: ResolvedRate; grocery: ResolvedRate };
  default_rate: string;
  rounding_examples: { calculated: string; customer_price: string }[];
  vendor_overrides: VendorMarkupRow[];
  catalogue: { markup_priced: number; legacy_priced: number; capped_at_mrp: number };
  /** Set after a save that moved prices: the catalogue was re-priced automatically. */
  repriced?: RepriceSummary | null;
}

export interface RepriceRow {
  product_id: number;
  name: string;
  vendor_price: string;
  old_price: string;
  new_price: string;
  markup_rate: string | null;
  capped_at_mrp: boolean;
}

export interface RepriceSummary {
  scanned: number;
  changed: number;
  persisted: boolean;
  sample: RepriceRow[];
}

export type MarkupSettingsUpdate = Partial<{
  markup_enabled: boolean;
  markup_percent: number;
  food_markup_percent: number | null;
  grocery_markup_percent: number | null;
  markup_stack_commission: boolean;
  markup_cap_at_mrp: boolean;
}>;

export const pricingMarkupApi = {
  overview: () => api<MarkupOverview>('/admin/pricing-markup'),
  update: (body: MarkupSettingsUpdate) => apiClient.put<MarkupOverview>('/admin/pricing-markup', body),
  vendors: (search: string) =>
    api<VendorMarkupRow[]>(`/admin/pricing-markup/vendors${search.trim() ? `?search=${encodeURIComponent(search.trim())}` : ''}`),
  setVendorRate: (vendorId: number, rate: number | null) =>
    apiClient.put<VendorMarkupRow>(`/admin/pricing-markup/vendors/${vendorId}`, { price_markup_rate: rate }),
  apply: (body: { dry_run: boolean; service?: 'food' | 'grocery' | null; vendor_id?: number | null }) =>
    apiClient.post<RepriceSummary>('/admin/pricing-markup/apply', body),
};

/**
 * Same integer math as the backend PlatformMarkupService::customerPaise():
 * vendor price (paise) x (1 + rate) rounded to a whole rupee, where a
 * fractional part above ₹0.50 rounds up and ₹0.50 or below rounds down.
 * The decision is taken on the exact product, never on a float.
 */
export function markupCustomerPaise(vendorPaise: number, rate: string | number): number {
  const bp = rateToBasisPoints(rate);
  if (bp === null || !Number.isInteger(vendorPaise) || vendorPaise < 0) return NaN;
  const scaled = BigInt(vendorPaise) * BigInt(10000 + bp);
  const rupees = scaled / 1_000_000n;
  const remainder = scaled % 1_000_000n;
  return Number((remainder > 500_000n ? rupees + 1n : rupees) * 100n);
}

/**
 * Customer price with the Legal Metrology MRP cap (grocery): never above the
 * whole rupee under the MRP, so it never shows paise (backend quote()).
 */
export function markupQuote(vendorPrice: string, rate: string, mrp?: string | null) {
  const vendorPaise = toPaise(vendorPrice);
  if (vendorPaise === null) return null;
  let customer = markupCustomerPaise(vendorPaise, rate);
  if (Number.isNaN(customer)) return null;
  let capped = false;
  const mrpPaise = mrp ? toPaise(mrp) : null;
  if (mrpPaise !== null && mrpPaise > 0 && customer > mrpPaise) {
    capped = true;
    customer = Math.floor(mrpPaise / 100) * 100;
  }
  return { vendorPaise, customerPaise: customer, markupPaise: customer - vendorPaise, capped };
}

/** "12.5" -> 1250 basis points; null for anything outside 0..100 with at most 2 decimals. */
export function rateToBasisPoints(rate: string | number): number | null {
  const text = String(rate).trim();
  const m = /^(\d{1,3})(?:\.(\d{1,2}))?$/.exec(text);
  if (!m) return null;
  const bp = Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0'));
  return bp > 10000 ? null : bp;
}

/** "100.5" -> 10050; null when not a non-negative amount with at most 2 decimals. */
export function toPaise(amount: string): number | null {
  const m = /^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(amount.trim());
  if (!m) return null;
  return Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0'));
}

export const formatPaise = (paise: number) => `₹${(paise / 100).toFixed(2)}`;
