import { useCallback, useRef } from 'react';
import * as Crypto from 'expo-crypto';
import { ApiError } from '@/shared/services/client';

/**
 * Statuses after which the first request may still be running or may already
 * have committed server-side, so the retry must reuse the same key:
 *  - 0    network failure / client timeout
 *  - 408  request timeout
 *  - 409  EnsureIdempotency: the same key is still being processed
 *  - 425  too early
 *  - 429  rate limited
 *  - 5xx  server / gateway error (502/504 can arrive after PHP committed)
 * Reusing the key is always safe: the server replays a stored success, and
 * drops the record when the action failed, so the retry runs again cleanly.
 */
const AMBIGUOUS_STATUSES = new Set([0, 408, 409, 425, 429]);

export function isAmbiguousCheckoutFailure(error: unknown): boolean {
  if (!(error instanceof ApiError)) return true;
  return AMBIGUOUS_STATUSES.has(error.status) || error.status >= 500;
}

/**
 * One Idempotency-Key (C7) per checkout attempt.
 *
 * `current()` returns the same UUID until the attempt settles, so a retried
 * request (double tap, flaky network) can only ever create one order. The key
 * is dropped only after a success or a definitive rejection (400, 401, 403,
 * 404, 422, e.g. "store closed"), so the customer's next attempt is a fresh
 * one. Any outcome where the order may exist or still be in flight keeps the
 * key (see AMBIGUOUS_STATUSES).
 */
export function useCheckoutAttemptKey() {
  const keyRef = useRef<string | null>(null);

  const current = useCallback((): string => {
    if (!keyRef.current) keyRef.current = Crypto.randomUUID();
    return keyRef.current;
  }, []);

  const settle = useCallback((error?: unknown) => {
    if (error !== undefined && isAmbiguousCheckoutFailure(error)) return;
    keyRef.current = null;
  }, []);

  return { current, settle };
}
