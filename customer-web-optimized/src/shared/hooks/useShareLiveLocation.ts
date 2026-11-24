import { useEffect } from 'react';
import { repositories } from '@/shared/repositories';
import { ApiError } from '@/shared/services/apiClient';
import { useAuthStore } from '@/features/auth/store/authStore';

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

/**
 * While an order or ride is live and its tracking page is open, report the
 * customer's browser position (`POST /customer/location`) so operations can
 * see the ordering customer on the admin live map. Uses the browser's own
 * location permission (never asked again once denied), at most every
 * LIVE_LOCATION_INTERVAL_MS, and stops once the server says the feature is
 * off or nothing is active any more.
 */
export function useShareLiveLocation(active: boolean): void {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);

  useEffect(() => {
    if (!active || !isAuthenticated) return;
    if (typeof navigator === 'undefined' || !navigator.geolocation) return;

    let cancelled = false;
    let watchId: number | null = null;
    let lastSent = 0;

    const stop = () => {
      if (watchId !== null) navigator.geolocation.clearWatch(watchId);
      watchId = null;
    };

    const onPosition = (position: GeolocationPosition) => {
      if (cancelled || watchId === null) return;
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
          if (error instanceof ApiError && [401, 403, 409].includes(error.status)) stop();
        });
    };

    const start = () => {
      if (cancelled) return;
      try {
        watchId = navigator.geolocation.watchPosition(onPosition, () => undefined, {
          enableHighAccuracy: false,
          maximumAge: 15_000,
          timeout: 20_000,
        });
      } catch {
        watchId = null;
      }
    };

    // Respect an earlier "Block": only watch when the permission is not denied.
    const permissions = (navigator as Navigator & { permissions?: Permissions }).permissions;
    if (permissions?.query) {
      permissions
        .query({ name: 'geolocation' as PermissionName })
        .then((status) => {
          if (status.state !== 'denied') start();
        })
        .catch(start);
    } else {
      start();
    }

    return () => {
      cancelled = true;
      stop();
    };
  }, [active, isAuthenticated]);
}
