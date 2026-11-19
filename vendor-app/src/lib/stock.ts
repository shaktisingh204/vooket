import type { VendorProduct } from './types';

export type StockState = 'untracked' | 'out' | 'low' | 'ok';

/**
 * Stock state of a product for the low-stock indicator: matches the API's
 * `stock=low` filter (tracked, sellable quantity at or below the product's
 * threshold, not sold out).
 */
export function stockState(p: VendorProduct): StockState {
  if (p.in_stock === false) return 'out';
  const inv = p.inventory;
  if (!inv || inv.track_inventory === false) return 'untracked';
  const available = Number(inv.available_quantity ?? inv.quantity ?? 0);
  if (available <= 0) return 'out';
  const threshold = Number(inv.low_stock_threshold ?? 10);
  return available <= threshold ? 'low' : 'ok';
}
