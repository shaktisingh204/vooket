/**
 * Customer-price preview for the vendor's own price (platform markup).
 *
 * Mirrors the server (PlatformMarkupService): customer = vendor x (1 + markup),
 * rounded to a whole rupee where a fraction above ₹0.50 rounds up and ₹0.50 or
 * below rounds down, and never above a grocery item's MRP. Integer paise math
 * only: vendorPaise x (10000 + basis points) stays far below 2^53, so plain
 * numbers are exact (no BigInt needed on Hermes).
 */
export interface VendorMarkupInfo {
  enabled: boolean;
  service: 'food' | 'grocery';
  markup_percent: string;
  mrp_cap: boolean;
  rounding?: string;
}

/** "100.5" -> 10050; null unless a non-negative amount with at most 2 decimals. */
export function toPaise(amount: string | number | null | undefined): number | null {
  if (amount === null || amount === undefined) return null;
  const m = /^(\d{1,7})(?:\.(\d{1,2}))?$/.exec(String(amount).trim());
  if (!m) return null;
  return Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0'));
}

export function rateBasisPoints(rate: string | number): number | null {
  const m = /^(\d{1,3})(?:\.(\d{1,2}))?$/.exec(String(rate).trim());
  if (!m) return null;
  const bp = Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0'));
  return bp > 10000 ? null : bp;
}

/** Customer price in paise for a vendor price in paise at a markup rate. */
export function customerPaise(vendorPaise: number, rate: string | number): number | null {
  const bp = rateBasisPoints(rate);
  if (bp === null || !Number.isInteger(vendorPaise) || vendorPaise < 0) return null;
  const scaled = vendorPaise * (10000 + bp);
  const rupees = Math.floor(scaled / 1_000_000);
  const remainder = scaled - rupees * 1_000_000;
  return (remainder > 500_000 ? rupees + 1 : rupees) * 100;
}

/** Customer price in rupees, or null when the vendor price is not a valid amount. */
export function customerPriceFor(vendorPrice: string | number, info: VendorMarkupInfo | null | undefined, mrp?: string | null): number | null {
  const vendor = toPaise(vendorPrice);
  if (vendor === null) return null;
  if (!info || !info.enabled) return vendor / 100;
  let customer = customerPaise(vendor, info.markup_percent);
  if (customer === null) return null;
  const mrpPaise = info.mrp_cap ? toPaise(mrp) : null;
  if (mrpPaise !== null && mrpPaise > 0 && customer > mrpPaise) {
    const floored = Math.floor(mrpPaise / 100) * 100;
    customer = floored >= vendor ? floored : Math.max(mrpPaise, vendor);
  }
  return customer / 100;
}

/**
 * The markup the server will actually apply on save. The current rate applies
 * to a new product or a changed vendor price; an unchanged price keeps the
 * product's own pricing (its stored markup, or none on a product still on the
 * old pricing), because saving an unchanged form never moves a customer price.
 */
export function effectiveMarkupFor(
  info: VendorMarkupInfo | null | undefined,
  product: { price?: string | number | null; vendor_price?: string | number | null; markup_rate?: string | number | null } | null | undefined,
  formPrice: string,
): VendorMarkupInfo | null | undefined {
  if (!info || !product) return info;
  const entered = toPaise(formPrice);
  const unchanged = entered !== null && entered === toPaise(product.vendor_price ?? product.price);
  if (!unchanged) return info;
  if (product.markup_rate == null) return { ...info, enabled: false };
  return { ...info, enabled: true, markup_percent: String(product.markup_rate) };
}
