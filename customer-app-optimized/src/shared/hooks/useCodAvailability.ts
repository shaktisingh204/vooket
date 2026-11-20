import { useQuery } from '@tanstack/react-query';
import { repositories } from '@/shared/repositories';
import { useAuthStore } from '@/features/auth/store/authStore';

/** `GET /profile/payment-permissions`: the customer's own payment options. */
export interface PaymentPermissions {
  cod_enabled: boolean;
  online_enabled: boolean;
  /** `cancellation_limit` when the automatic cancellation rule turned COD off, `admin` when support did. */
  cod_disabled_reason: 'cancellation_limit' | 'admin' | null;
  /** Customer-facing explanation, e.g. "Cash on delivery is disabled after 2 cancellations — pay online". */
  cod_message: string | null;
  cancellation_threshold: number;
}

/** Fallback copy when the server gave no message. */
export const COD_DISABLED_MESSAGE = 'Cash on delivery is disabled after 2 cancellations — pay online';

export const PAYMENT_PERMISSIONS_QUERY_KEY = ['payment-permissions'] as const;

/**
 * Whether cash on delivery (and cash rides) can be offered to the signed-in
 * customer. After repeated cancellations the server switches COD off for the
 * account; checkout and ride booking then hide / disable the cash option and
 * show `message`. The server still refuses cash (error reason `cod_disabled`)
 * if this is stale. Signed-out users and older backends are treated as allowed.
 */
export function useCodAvailability(): { codAllowed: boolean; message: string | null; loading: boolean } {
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
