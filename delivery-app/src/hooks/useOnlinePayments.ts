import { useQuery } from '@tanstack/react-query';
import { appConfigApi } from '@/api/appConfig';
import { ApiError } from '@/api/client';

export const ONLINE_PAYMENT_UNAVAILABLE_MESSAGE =
  'Online payment is not configured yet, so money cannot be added to your wallet online. Please contact support to settle collected cash.';

/** Error-envelope reason the backend sends when it refuses an online payment. */
const ONLINE_PAYMENT_UNAVAILABLE_REASON = 'online_payment_unavailable';

/**
 * Whether wallet top-ups (UPI / card / net banking) can be offered, from
 * `GET /app-config` → `payments.online_available`. A backend that predates the
 * flag counts as available; the server still refuses the payment and
 * `isOnlinePaymentUnavailableError` maps that refusal to the same message.
 */
export function useOnlinePayments(): { available: boolean; loading: boolean } {
  const { data, isLoading } = useQuery({
    queryKey: ['app-config'],
    queryFn: () => appConfigApi.get(),
    staleTime: 5 * 60 * 1000,
  });

  return { available: data?.payments?.online_available !== false, loading: isLoading };
}

export function isOnlinePaymentUnavailableError(err: unknown): boolean {
  return err instanceof ApiError && (err.errors?.reason ?? []).includes(ONLINE_PAYMENT_UNAVAILABLE_REASON);
}
