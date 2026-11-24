import { useQuery } from '@tanstack/react-query';
import type { CartPricingQuote } from '@/shared/types/models';
import { repositories } from '@/shared/repositories';
import { useAuthStore } from '@/features/auth/store/authStore';

/** Fallback copy when the server gave no message. */
export const COD_DISABLED_MESSAGE = 'Cash on delivery is disabled after 2 cancellations — pay online';

export const PAYMENT_PERMISSIONS_QUERY_KEY = ['payment-permissions'] as const;

export interface CodAvailability {
  codAllowed: boolean;
  message: string | null;
  loading: boolean;
}

/**
 * Cash on delivery for one cart: the account permission combined with the
 * delivery distance rule from the backend cart quote (beyond the COD radius
 * only online payment is accepted).
 */
export function withDistanceCodRule(base: CodAvailability, quote: CartPricingQuote | null | undefined): CodAvailability {
  if (!base.codAllowed || quote?.cod_available !== false) return base;

  return {
    ...base,
    codAllowed: false,
    message: quote.cod_unavailable_message?.trim() || 'Cash on delivery is not available for this address. Please pay online.',
  };
}

/**
 * Whether cash on delivery can be offered to the signed-in customer. After
 * repeated cancellations the server switches COD off for the account
 * (`GET /profile/payment-permissions`); checkout then disables the cash option
 * and shows `message`. The server still refuses cash if this is stale.
 * Signed-out users and older backends are treated as allowed.
 */
export function useCodAvailability(): CodAvailability {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const { data, isLoading } = useQuery({
    queryKey: PAYMENT_PERMISSIONS_QUERY_KEY,
    queryFn: () => repositories.user.getPaymentPermissions(),
    enabled: isAuthenticated,
    staleTime: 0,
    retry: false,
  });

  const codAllowed = !isAuthenticated || data?.cod_enabled !== false;

  return {
    codAllowed,
    message: codAllowed ? null : data?.cod_message?.trim() || COD_DISABLED_MESSAGE,
    loading: isAuthenticated && isLoading,
  };
}
