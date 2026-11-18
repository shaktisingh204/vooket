import { useCallback, useRef } from 'react';
import * as Crypto from 'expo-crypto';
import { ApiError } from '@/shared/services/client';

/**
 * One Idempotency-Key (C7) per checkout attempt.
 *
 * `current()` returns the same UUID until the attempt settles, so a retried
 * request (double tap, flaky network) can only ever create one order. The key
 * is dropped after a success or a definitive server rejection (e.g. "store
 * closed"), so the customer's next attempt is a fresh one. A network failure
 * (status 0) keeps the key: the order may already exist server-side.
 */
export function useCheckoutAttemptKey() {
  const keyRef = useRef<string | null>(null);

  const current = useCallback((): string => {
    if (!keyRef.current) keyRef.current = Crypto.randomUUID();
    return keyRef.current;
  }, []);

  const settle = useCallback((error?: unknown) => {
    if (error instanceof ApiError && error.status === 0) return;
    keyRef.current = null;
  }, []);

  return { current, settle };
}
