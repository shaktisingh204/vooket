import type { Address, DeliveryOrder } from '@/typings/models';

export function formatAddress(address?: Address | null): string {
  if (!address) return '—';
  const parts = [
    address.address_line_1,
    address.address_line_2,
    address.city,
    address.postal_code,
  ].filter(Boolean);
  return parts.length ? parts.join(', ') : `#${address.id}`;
}

/**
 * Whether the vendor has finished the order so it can be collected. Mirrors
 * the backend pickup gate: trust its `ready_for_pickup` flag, otherwise fall
 * back to the READY / PACKED stamps (a partner-held order stays
 * PARTNER_ASSIGNED and only records ready_at / packed_at).
 */
export function isOrderReadyForPickup(
  order: Pick<DeliveryOrder, 'status' | 'order_type' | 'ready_at' | 'packed_at' | 'ready_for_pickup'>,
): boolean {
  if (typeof order.ready_for_pickup === 'boolean') return order.ready_for_pickup;

  const status = (order.status ?? '').toUpperCase();
  if (status === 'READY' || order.ready_at) return true;

  return (order.order_type ?? '').toLowerCase() === 'grocery' && (status === 'PACKED' || Boolean(order.packed_at));
}
