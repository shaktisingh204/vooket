import type { QueryClient } from '@tanstack/react-query';
import { toast } from '@/shared/stores/toastStore';
import type { ReorderResult } from '@/shared/types/models';

/**
 * Applies a reorder (C6) response: refreshes the cart, tells the customer
 * which items could not be re-added, and returns the cart route for the
 * module the items landed in. Accepts the legacy "order" response too.
 */
export function applyReorderResult(
  result: ReorderResult | null | undefined,
  fallbackType: 'food' | 'grocery' | string | undefined,
  queryClient: QueryClient,
): string {
  void queryClient.invalidateQueries({ queryKey: ['cart'] });

  const cartType = result?.cart?.cart_type ?? result?.order_type ?? fallbackType;
  const unavailable = result?.unavailable_items ?? [];
  const addedCount = result?.cart?.items?.length ?? null;

  if (unavailable.length > 0) {
    const names = unavailable
      .map((item) => item.name ?? item.product_name)
      .filter((name): name is string => !!name)
      .slice(0, 3);
    const more = unavailable.length - names.length;
    const label = names.length
      ? `${names.join(', ')}${more > 0 ? ` +${more} more` : ''}`
      : `${unavailable.length} item${unavailable.length > 1 ? 's' : ''}`;
    toast(`Unavailable now: ${label}`, addedCount === 0 ? 'error' : 'info');
  } else {
    toast('Items added to cart', 'success');
  }

  return cartType === 'grocery' ? '/cart?type=grocery' : '/cart';
}
