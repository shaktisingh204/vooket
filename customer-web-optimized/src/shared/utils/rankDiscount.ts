/**
 * The customer rank's member discount is its own bill line, named after the
 * rank ("Silver member discount"). The cart quote carries the label in
 * `pricing_quote.rank_benefit`; a placed order keeps it in
 * `meta.rank_benefit`.
 */
type RankBenefit = { label?: unknown; rank_name?: unknown } | null | undefined;

export function rankDiscountLabel(source: RankBenefit): string {
  if (source && typeof source.label === 'string' && source.label.trim()) return source.label;
  const name = source && typeof source.rank_name === 'string' ? source.rank_name.trim() : '';
  return name ? `${name} member discount` : 'Member discount';
}

/** Label for a placed order's rank discount line. */
export function orderRankDiscountLabel(meta: Record<string, unknown> | null | undefined): string {
  return rankDiscountLabel(meta?.rank_benefit as RankBenefit);
}

/** Customer rank perks as plain lines for the rank chart. */
export interface RankPerks {
  discount_percent: number;
  max_discount: number | null;
  free_delivery_min_order: number | null;
  priority_support: boolean;
}

export function describeRankPerks(perks: RankPerks | null | undefined): string[] {
  if (!perks) return [];
  const lines: string[] = [];
  const rupees = (n: number) => `₹${Number.isInteger(n) ? n : n.toFixed(2)}`;
  if (perks.discount_percent > 0) {
    lines.push(`${perks.discount_percent}% off every order${perks.max_discount !== null ? ` (up to ${rupees(perks.max_discount)})` : ''}`);
  }
  if (perks.free_delivery_min_order !== null) {
    lines.push(perks.free_delivery_min_order > 0 ? `Free delivery above ${rupees(perks.free_delivery_min_order)}` : 'Free delivery');
  }
  if (perks.priority_support) lines.push('Priority support');
  return lines;
}
