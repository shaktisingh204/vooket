import type { Product } from '@/shared/types/catalog';

/** Stock-related fields the catalogue API may attach to a product. */
type StockFields = {
  in_stock?: boolean | null;
  available_quantity?: number | string | null;
  stock_quantity?: number | string | null;
  low_stock_threshold?: number | string | null;
  inventory?: {
    available_quantity?: number | string | null;
    quantity?: number | string | null;
    low_stock_threshold?: number | string | null;
    track_inventory?: boolean | null;
  } | null;
};

export interface StockState {
  outOfStock: boolean;
  /** Units left when stock is low enough to warn about, else null. */
  lowStockLeft: number | null;
}

const toInt = (v: number | string | null | undefined): number | null => {
  if (v === null || v === undefined || v === '') return null;
  const n = typeof v === 'number' ? v : parseInt(v, 10);
  return Number.isFinite(n) ? n : null;
};

const DEFAULT_LOW_STOCK = 5;

/**
 * Stock state of a product from the fields the API sends. Never invents a
 * quantity: "only N left" shows only when the backend reported a count.
 */
export function productStockState(product: Product): StockState {
  const p = product as Product & StockFields;
  const tracked = p.inventory?.track_inventory !== false;
  const qty = tracked
    ? toInt(p.available_quantity) ?? toInt(p.stock_quantity) ?? toInt(p.inventory?.available_quantity) ?? null
    : null;

  const outOfStock = p.is_available === false || p.in_stock === false || (qty !== null && qty <= 0);
  if (outOfStock) return { outOfStock: true, lowStockLeft: null };

  const threshold = toInt(p.low_stock_threshold) ?? toInt(p.inventory?.low_stock_threshold) ?? DEFAULT_LOW_STOCK;
  const lowCap = Math.min(Math.max(threshold, 1), DEFAULT_LOW_STOCK);
  return { outOfStock: false, lowStockLeft: qty !== null && qty <= lowCap ? qty : null };
}
