import { useQuery } from '@tanstack/react-query';
import { repositories } from '@/shared/repositories';
import { useAuthStore } from '@/features/auth/store/authStore';
import type { ActiveOrderCard, ActiveOrders } from '@/shared/types/models';

export const activeOrdersKey = ['active-orders'] as const;

/**
 * The signed-in customer's live orders and ride, polled while a home screen
 * is open so the "Track order" card follows the status. Guests never ask.
 */
export function useActiveOrders() {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);

  return useQuery<ActiveOrders>({
    queryKey: activeOrdersKey,
    queryFn: () => repositories.orders.getActive(),
    enabled: isAuthenticated,
    staleTime: 15 * 1000,
    refetchInterval: 30 * 1000,
    retry: false,
  });
}

/**
 * The card a home shows: the live record of that home's own service first
 * (a ride on Rides, a Food order on Food…), otherwise the newest live record.
 * `more` counts the other live records so the card can say "+1 more".
 */
export function pickActiveOrder(
  data: ActiveOrders | undefined,
  service: 'food' | 'grocery' | 'rides'
): { card: ActiveOrderCard; more: number } | null {
  if (!data) return null;
  const all = [...(data.ride ? [data.ride] : []), ...data.orders];
  if (all.length === 0) return null;

  const kind = service === 'rides' ? 'ride' : service;
  const card = all.find((c) => c.kind === kind) ?? data.orders[0] ?? data.ride!;
  return { card, more: all.length - 1 };
}

/** Where tracking for a live record lives. */
export function trackingRoute(card: ActiveOrderCard): string {
  return card.kind === 'ride' ? `/ride/${card.id}` : `/order/${card.id}`;
}
