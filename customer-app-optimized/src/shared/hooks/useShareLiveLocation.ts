import { useCallback, useEffect, useState } from 'react';
import * as ExpoLocation from 'expo-location';
import { repositories } from '@/shared/repositories';
import { ApiError } from '@/shared/services/client';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useLiveLocationStore } from '@/shared/stores/liveLocationStore';

/** At most one position report per this many ms (the server also throttles). */
export const LIVE_LOCATION_INTERVAL_MS = 30_000;

/** Order statuses during which the customer's location is shared. */
const ACTIVE_ORDER_STATUSES = [
  'PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PREPARING', 'PICKING', 'PROCESSING', 'PACKING', 'PACKED', 'READY',
  'PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED',
];

/** Ride statuses during which the rider's location is shared. */
const ACTIVE_RIDE_STATUSES = ['REQUESTING', 'DRIVER_ASSIGNED', 'DRIVER_ARRIVING', 'DRIVER_ARRIVED', 'IN_PROGRESS'];

export function isLiveOrderStatus(status: string | null | undefined): boolean {
  return !!status && ACTIVE_ORDER_STATUSES.includes(String(status).toUpperCase());
}

export function isLiveRideStatus(status: string | null | undefined): boolean {
  return !!status && ACTIVE_RIDE_STATUSES.includes(String(status).toUpperCase());
}

/** A refusal that means "stop reporting" (signed out, feature off, no consent, nothing active). */
function isStopError(error: unknown): boolean {
  return error instanceof ApiError && (error.status === 401 || error.status === 403 || error.status === 409);
}

function isConsentRefusal(error: unknown): boolean {
  if (!(error instanceof ApiError) || error.status !== 403) return false;
  const errors = (error as unknown as { errors?: { reason?: unknown } | null }).errors;
  return !!errors && typeof errors === 'object' && errors.reason === 'consent_required';
}

/**
 *   off          nothing to share (no live order / ride, signed out, feature off)
 *   ask          consent not given yet: show the consent sheet, nothing is sent
 *   declined     the customer chose "Not now" (change it in Settings)
 *   stopped      the customer pressed "Stop" for this order / ride
 *   starting     consent given, waiting for the OS permission / first fix
 *   sharing      reporting the position (show the "Sharing live location" pill)
 *   unavailable  no OS permission / location services, or the server refused
 */
export type LiveLocationStatus = 'off' | 'ask' | 'declined' | 'stopped' | 'starting' | 'sharing' | 'unavailable';

export interface ShareLiveLocation {
  status: LiveLocationStatus;
  allow: () => Promise<void>;
  decline: () => Promise<void>;
  stop: () => void;
}

/**
 * While an order or ride is live and its tracking screen is open, report the
 * customer's foreground device position (`POST /customer/location`) so the
 * delivery partner / driver and operations can find them.
 *
 * Only after the customer agreed on this account (consent sheet, or the
 * "Share live location during deliveries" setting) and the OS location
 * permission is granted. Foreground only (no background tracking), at most
 * every LIVE_LOCATION_INTERVAL_MS, never for an order / ride the customer
 * pressed "Stop" on, and it stops for good on this screen once the server says
 * the feature is off, consent is missing or nothing is active any more.
 *
 * `scope` identifies the order / ride (e.g. `order:12`) for "Stop".
 */
export function useShareLiveLocation(active: boolean, scope?: string | null): ShareLiveLocation {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const userId = useAuthStore((s) => s.user?.id ?? null);
  const loaded = useLiveLocationStore((s) => s.loaded && s.userId === userId);
  const consent = useLiveLocationStore((s) => s.consent);
  const enabled = useLiveLocationStore((s) => s.enabled);
  const stopped = useLiveLocationStore((s) => !!scope && s.stoppedScopes.includes(scope));
  const [watchState, setWatchState] = useState<'starting' | 'sharing' | 'unavailable'>('starting');

  const wanted = active && isAuthenticated && userId !== null;
  const mayShare = wanted && loaded && enabled && consent === true && !stopped;

  useEffect(() => {
    if (wanted && userId !== null) void useLiveLocationStore.getState().load(userId);
  }, [wanted, userId]);

  useEffect(() => {
    if (!mayShare) return;

    let cancelled = false;
    let halted = false;
    let lastSent = 0;
    let subscription: { remove: () => void } | null = null;
    setWatchState('starting');

    const halt = () => {
      halted = true;
      subscription?.remove();
      subscription = null;
      if (!cancelled) setWatchState('unavailable');
    };

    const report = (position: ExpoLocation.LocationObject) => {
      if (cancelled || halted) return;
      const now = Date.now();
      if (now - lastSent < LIVE_LOCATION_INTERVAL_MS) return;
      lastSent = now;
      repositories.user
        .reportLocation({
          latitude: position.coords.latitude,
          longitude: position.coords.longitude,
          accuracy: position.coords.accuracy ?? null,
        })
        .catch((error: unknown) => {
          if (!isStopError(error)) return;
          halt();
          // Consent withdrawn elsewhere (another device / the web): re-read it.
          if (isConsentRefusal(error) && userId !== null) void useLiveLocationStore.getState().load(userId, true);
        });
    };

    (async () => {
      try {
        let permission = await ExpoLocation.getForegroundPermissionsAsync();
        if (!permission.granted && permission.canAskAgain) {
          permission = await ExpoLocation.requestForegroundPermissionsAsync();
        }
        if (cancelled) return;
        if (!permission.granted) {
          setWatchState('unavailable');
          return;
        }

        const watcher = await ExpoLocation.watchPositionAsync(
          { accuracy: ExpoLocation.Accuracy.Balanced, timeInterval: 15_000, distanceInterval: 20 },
          report
        );
        if (cancelled || halted) {
          watcher.remove();
          return;
        }
        subscription = watcher;
        setWatchState('sharing');
      } catch {
        // No location services / permission: the admin map keeps the delivery-address pin.
        if (!cancelled) setWatchState('unavailable');
      }
    })();

    return () => {
      cancelled = true;
      subscription?.remove();
      subscription = null;
    };
  }, [mayShare, userId]);

  const allow = useCallback(() => useLiveLocationStore.getState().setConsent(true), []);
  const decline = useCallback(() => useLiveLocationStore.getState().setConsent(false), []);
  const stop = useCallback(() => {
    if (scope) useLiveLocationStore.getState().stopScope(scope);
  }, [scope]);

  let status: LiveLocationStatus = 'off';
  if (wanted && loaded && enabled) {
    if (consent === null) status = 'ask';
    else if (consent === false) status = 'declined';
    else if (stopped) status = 'stopped';
    else status = watchState;
  }

  return { status, allow, decline, stop };
}
