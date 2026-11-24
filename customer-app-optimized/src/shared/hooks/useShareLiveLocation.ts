import { useEffect } from 'react';
import * as ExpoLocation from 'expo-location';
import { repositories } from '@/shared/repositories';
import { ApiError } from '@/shared/services/client';
import { useAuthStore } from '@/features/auth/store/authStore';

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

/** A refusal that means "stop reporting" (signed out, feature off, nothing active). */
function isStopError(error: unknown): boolean {
  return error instanceof ApiError && (error.status === 401 || error.status === 403 || error.status === 409);
}

/**
 * While an order or ride is live and its tracking screen is open, report the
 * customer's foreground device position (`POST /customer/location`) so
 * operations can see where the ordering customer is on the admin live map.
 *
 * Foreground only (no background tracking), only after the OS location
 * permission is granted, at most every LIVE_LOCATION_INTERVAL_MS, and it stops
 * for good on this screen once the server says the feature is off or nothing
 * is active any more.
 */
export function useShareLiveLocation(active: boolean): void {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);

  useEffect(() => {
    if (!active || !isAuthenticated) return;

    let cancelled = false;
    let stopped = false;
    let lastSent = 0;
    let subscription: { remove: () => void } | null = null;

    const stop = () => {
      stopped = true;
      subscription?.remove();
      subscription = null;
    };

    const report = (position: ExpoLocation.LocationObject) => {
      if (cancelled || stopped) return;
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
          if (isStopError(error)) stop();
        });
    };

    (async () => {
      try {
        let permission = await ExpoLocation.getForegroundPermissionsAsync();
        if (!permission.granted && permission.canAskAgain) {
          permission = await ExpoLocation.requestForegroundPermissionsAsync();
        }
        if (cancelled || !permission.granted) return;

        const watcher = await ExpoLocation.watchPositionAsync(
          { accuracy: ExpoLocation.Accuracy.Balanced, timeInterval: 15_000, distanceInterval: 20 },
          report
        );
        if (cancelled || stopped) {
          watcher.remove();
          return;
        }
        subscription = watcher;
      } catch {
        // No location services / permission: the admin map keeps the delivery-address pin.
      }
    })();

    return () => {
      cancelled = true;
      subscription?.remove();
      subscription = null;
    };
  }, [active, isAuthenticated]);
}
