import { useCallback, useEffect, useState } from 'react';
import { repositories } from '@/shared/repositories';
import { ApiError } from '@/shared/services/apiClient';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useLiveLocationStore } from '@/shared/stores/liveLocationStore';

/** At most one position report per this many ms (the server also throttles). */
export const LIVE_LOCATION_INTERVAL_MS = 30_000;

const ACTIVE_ORDER_STATUSES = [
  'PENDING', 'PLACED', 'ACCEPTED', 'CONFIRMED', 'PREPARING', 'PICKING', 'PROCESSING', 'PACKING', 'PACKED', 'READY',
  'PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED',
];

const ACTIVE_RIDE_STATUSES = ['REQUESTING', 'DRIVER_ASSIGNED', 'DRIVER_ARRIVING', 'DRIVER_ARRIVED', 'IN_PROGRESS'];

export function isLiveOrderStatus(status: string | null | undefined): boolean {
  return !!status && ACTIVE_ORDER_STATUSES.includes(String(status).toUpperCase());
}

export function isLiveRideStatus(status: string | null | undefined): boolean {
  return !!status && ACTIVE_RIDE_STATUSES.includes(String(status).toUpperCase());
}

function isConsentRefusal(error: unknown): boolean {
  if (!(error instanceof ApiError) || error.status !== 403) return false;
  const reason = (error.errors as Record<string, unknown> | undefined)?.reason;
  return reason === 'consent_required';
}

/**
 *   off          nothing to share (no live order / ride, signed out, feature off)
 *   ask          consent not given yet: show the consent sheet, nothing is sent
 *   declined     the customer chose "Not now" (change it under Edit profile)
 *   stopped      the customer pressed "Stop" for this order / ride
 *   starting     consent given, waiting for the browser permission / first fix
 *   sharing      reporting the position (show the "Sharing live location" pill)
 *   unavailable  location blocked / unsupported, or the server refused
 */
export type LiveLocationStatus = 'off' | 'ask' | 'declined' | 'stopped' | 'starting' | 'sharing' | 'unavailable';

export interface ShareLiveLocation {
  status: LiveLocationStatus;
  allow: () => Promise<void>;
  decline: () => Promise<void>;
  stop: () => void;
}

/**
 * While an order or ride is live and its tracking page is open, report the
 * customer's browser position (`POST /customer/location`) so the delivery
 * partner / driver and operations can find them.
 *
 * Only after the customer agreed on this account (consent sheet, or the
 * "Share live location during deliveries" setting), using the browser's own
 * location permission (never asked again once denied), at most every
 * LIVE_LOCATION_INTERVAL_MS, never for an order / ride the customer pressed
 * "Stop" on, and it stops once the server says the feature is off, consent is
 * missing or nothing is active any more.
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
    if (typeof navigator === 'undefined' || !navigator.geolocation) {
      setWatchState('unavailable');
      return;
    }

    let cancelled = false;
    let watchId: number | null = null;
    let lastSent = 0;
    setWatchState('starting');

    const halt = () => {
      if (watchId !== null) navigator.geolocation.clearWatch(watchId);
      watchId = null;
      if (!cancelled) setWatchState('unavailable');
    };

    const onPosition = (position: GeolocationPosition) => {
      if (cancelled || watchId === null) return;
      setWatchState('sharing');
      const now = Date.now();
      if (now - lastSent < LIVE_LOCATION_INTERVAL_MS) return;
      lastSent = now;
      repositories.user
        .reportLocation({
          latitude: position.coords.latitude,
          longitude: position.coords.longitude,
          accuracy: Number.isFinite(position.coords.accuracy) ? position.coords.accuracy : null,
        })
        .catch((error: unknown) => {
          if (!(error instanceof ApiError) || ![401, 403, 409].includes(error.status)) return;
          halt();
          // Consent withdrawn elsewhere (the app / another tab): re-read it.
          if (isConsentRefusal(error) && userId !== null) void useLiveLocationStore.getState().load(userId, true);
        });
    };

    const onError = (error: GeolocationPositionError) => {
      if (error.code === error.PERMISSION_DENIED) halt();
    };

    const start = () => {
      if (cancelled) return;
      try {
        watchId = navigator.geolocation.watchPosition(onPosition, onError, {
          enableHighAccuracy: false,
          maximumAge: 15_000,
          timeout: 20_000,
        });
      } catch {
        watchId = null;
        setWatchState('unavailable');
      }
    };

    // Respect an earlier "Block": only watch when the permission is not denied.
    const permissions = (navigator as Navigator & { permissions?: Permissions }).permissions;
    if (permissions?.query) {
      permissions
        .query({ name: 'geolocation' as PermissionName })
        .then((status) => {
          if (status.state !== 'denied') start();
          else if (!cancelled) setWatchState('unavailable');
        })
        .catch(start);
    } else {
      start();
    }

    return () => {
      cancelled = true;
      if (watchId !== null) navigator.geolocation.clearWatch(watchId);
      watchId = null;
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
