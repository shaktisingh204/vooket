import { useAppConfig } from '@/shared/hooks/useBranding';

/** Shown wherever card / UPI checkout or a wallet top-up is unavailable. */
export const ONLINE_PAYMENT_UNAVAILABLE_MESSAGE =
  'Online payment is not configured yet. Please pay with cash or your wallet.';

/**
 * Whether card / UPI checkout and wallet top-ups can be offered.
 *
 * Driven by `GET /app-config` → `payments.online_available`, which the backend
 * sets to false when no real payment gateway (Razorpay) is configured outside
 * local/testing. A backend that predates the flag is treated as available; the
 * server still refuses the payment with this same message (error reason
 * `online_payment_unavailable`).
 */
export function useOnlinePayments(): { available: boolean; loading: boolean } {
  const { data, isLoading } = useAppConfig();

  return {
    available: data?.payments?.online_available !== false,
    loading: isLoading,
  };
}

