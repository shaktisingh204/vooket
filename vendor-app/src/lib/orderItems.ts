import type { OrderItem, OrderItemCustomization } from './types';

/**
 * The customer's chosen options/add-ons for one line. The backend returns a
 * normalised `customizations` list; older API builds only sent the raw
 * enriched `selected_options`, so fall back to reading that.
 */
export function itemCustomizations(item: OrderItem): OrderItemCustomization[] {
  if (Array.isArray(item.customizations)) return item.customizations;
  if (!Array.isArray(item.selected_options)) return [];
  return item.selected_options.flatMap((raw) => {
    if (!raw || typeof raw !== 'object') return [];
    const o = raw as Record<string, unknown>;
    const name = typeof o.option_name === 'string' ? o.option_name : typeof o.name === 'string' ? o.name : '';
    if (!name.trim()) return [];
    return [
      {
        group_name: typeof o.group_name === 'string' ? o.group_name : null,
        option_name: name.trim(),
        price: Number(o.price ?? 0) || 0,
        kind: 'option' as const,
      },
    ];
  });
}

/** Options grouped by their group, e.g. [{ group: 'Size', options: ['Large'] }]. */
export function groupedCustomizations(item: OrderItem): { group: string | null; options: OrderItemCustomization[] }[] {
  const groups: { group: string | null; options: OrderItemCustomization[] }[] = [];
  for (const c of itemCustomizations(item)) {
    const key = c.group_name ?? (c.kind === 'addon' ? 'Add-ons' : null);
    const existing = groups.find((g) => g.group === key);
    if (existing) existing.options.push(c);
    else groups.push({ group: key, options: [c] });
  }
  return groups;
}

/** One-line summary for list cards: "Size: Large · Extras: Cheese, Olives". */
export function customizationSummary(item: OrderItem): string {
  return groupedCustomizations(item)
    .map((g) => `${g.group ? `${g.group}: ` : ''}${g.options.map((o) => o.option_name).join(', ')}`)
    .join(' · ');
}

/** The server-priced line total (unit price already includes paid options). */
export function itemLineTotal(item: OrderItem): number {
  const stored = Number(item.line_total);
  if (item.line_total != null && Number.isFinite(stored)) return stored;
  return Number(item.unit_price ?? 0) * Number(item.quantity || 0);
}

export function itemTitle(item: OrderItem): string {
  return `${item.quantity} × ${item.product_name}${item.variant_name ? ` (${item.variant_name})` : ''}`;
}
