import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';

/**
 * Platform markup for this vendor's prices (GET /vendor/products/pricing).
 * Vendors enter only their own price; the customer price shown next to each
 * input is a read-only preview of what the server will calculate.
 */
export interface VendorMarkupInfo {
  enabled: boolean;
  service: 'food' | 'grocery';
  markup_percent: string;
  mrp_cap: boolean;
  rounding: string;
}

export const pricingApi = {
  info: () => api<VendorMarkupInfo>('/vendor/products/pricing'),
};

export function useVendorMarkup() {
  return useQuery({ queryKey: ['vendor-markup'], queryFn: () => pricingApi.info(), staleTime: 5 * 60_000 });
}

/** "100.5" -> 10050; null unless a non-negative amount with at most 2 decimals. */
export function toPaise(amount: string | number | null | undefined): number | null {
  if (amount === null || amount === undefined) return null;
  const m = /^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(String(amount).trim());
  if (!m) return null;
  return Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0'));
}

function basisPoints(rate: string): number | null {
  const m = /^(\d{1,3})(?:\.(\d{1,2}))?$/.exec(rate.trim());
  if (!m) return null;
  const bp = Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0'));
  return bp > 10000 ? null : bp;
}

/**
 * Customer price in whole rupees for a vendor price, mirroring the server:
 * vendor x (1 + markup), a fraction above ₹0.50 rounds up, ₹0.50 or below
 * rounds down, and a grocery MRP is never exceeded. Integer math only.
 */
export function customerPriceFor(vendorPrice: string | number, info: VendorMarkupInfo | undefined, mrp?: string | null): number | null {
  const vendorPaise = toPaise(vendorPrice);
  if (vendorPaise === null) return null;
  if (!info || !info.enabled) return vendorPaise / 100;
  const bp = basisPoints(info.markup_percent);
  if (bp === null) return null;
  const scaled = BigInt(vendorPaise) * BigInt(10000 + bp);
  const rupees = scaled / 1_000_000n;
  let customerPaise = Number((scaled % 1_000_000n > 500_000n ? rupees + 1n : rupees) * 100n);
  const mrpPaise = info.mrp_cap ? toPaise(mrp) : null;
  if (mrpPaise !== null && mrpPaise > 0 && customerPaise > mrpPaise) {
    const floored = Math.floor(mrpPaise / 100) * 100;
    customerPaise = floored >= vendorPaise ? floored : Math.max(mrpPaise, vendorPaise);
  }
  return customerPaise / 100;
}

/**
 * The markup the server will actually apply on save. The current rate applies
 * to a new product or a changed vendor price; an unchanged price keeps the
 * product's own pricing (its stored markup, or none on a product still on the
 * old pricing), because saving an unchanged form never moves a customer price.
 */
export function effectiveMarkupFor(
  info: VendorMarkupInfo | undefined,
  product: { price?: string | null; vendor_price?: string | null; markup_rate?: string | null; type?: string | null } | null | undefined,
  formPrice: string,
): VendorMarkupInfo | undefined {
  if (!info || !product) return info;
  const unchanged = toPaise(formPrice) !== null && toPaise(formPrice) === toPaise(product.vendor_price ?? product.price);
  if (!unchanged) return info;
  if (product.markup_rate == null) return { ...info, enabled: false };
  return { ...info, enabled: true, markup_percent: String(product.markup_rate) };
}
