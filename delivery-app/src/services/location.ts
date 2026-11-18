/**
 * Background location reporting.
 *
 * The task is defined at module scope (required by expo-task-manager) and this
 * module is imported from app/_layout.tsx so the definition exists whenever the
 * JS runtime boots — including headless restarts on Android.
 *
 * Cadence: ~10s while a job/ride is active, ~30s while idle. Updates stop
 * entirely when the partner goes offline or logs out.
 */
import * as Location from 'expo-location';
import * as TaskManager from 'expo-task-manager';
import { Platform } from 'react-native';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import { loadRole } from '@/api/token';
import { LOCATION_INTERVAL_ACTIVE_MS, LOCATION_INTERVAL_IDLE_MS } from '@/config';

export const LOCATION_TASK = 'superbasket-partner-location';

let currentInterval = LOCATION_INTERVAL_IDLE_MS;
let lastSentAt = 0;
let cachedRole: string | null = null;

async function postLocation(loc: Location.LocationObject): Promise<void> {
  const now = Date.now();
  // The OS may deliver updates faster than requested; throttle to the cadence.
  if (now - lastSentAt < currentInterval - 1500) return;
  lastSentAt = now;
  const role = cachedRole ?? (cachedRole = await loadRole());
  const body: { latitude: number; longitude: number; heading?: number; speed?: number; accuracy?: number } = {
    latitude: loc.coords.latitude,
    longitude: loc.coords.longitude,
  };
  if (loc.coords.heading != null && loc.coords.heading >= 0 && loc.coords.heading <= 360) body.heading = loc.coords.heading;
  if (loc.coords.speed != null && loc.coords.speed >= 0) body.speed = Math.min(180, loc.coords.speed * 3.6);
  if (loc.coords.accuracy != null && loc.coords.accuracy >= 0) body.accuracy = Math.min(5000, loc.coords.accuracy);
  try {
    if (role === 'driver') await driverApi.updateLocation(body);
    else if (role === 'delivery_partner') await partnerApi.updateLocation(body);
  } catch {
    // Network blips are expected on the road; the next fix retries.
  }
}

if (!TaskManager.isTaskDefined(LOCATION_TASK)) {
  TaskManager.defineTask<{ locations: Location.LocationObject[] }>(LOCATION_TASK, async ({ data, error }) => {
    if (error || !data?.locations?.length) return;
    const latest = data.locations[data.locations.length - 1];
    await postLocation(latest);
  });
}

export type PermissionResult = 'granted' | 'foreground-only' | 'denied';

export async function requestLocationPermissions(): Promise<PermissionResult> {
  const fg = await Location.requestForegroundPermissionsAsync();
  if (fg.status !== 'granted') return 'denied';
  const bg = await Location.requestBackgroundPermissionsAsync().catch(() => null);
  return bg?.status === 'granted' ? 'granted' : 'foreground-only';
}

function options(intervalMs: number): Location.LocationTaskOptions {
  return {
    accuracy: Location.Accuracy.High,
    timeInterval: intervalMs,
    distanceInterval: intervalMs === LOCATION_INTERVAL_ACTIVE_MS ? 15 : 40,
    deferredUpdatesInterval: intervalMs,
    pausesUpdatesAutomatically: false,
    activityType: Location.ActivityType.AutomotiveNavigation,
    showsBackgroundLocationIndicator: true,
    foregroundService: {
      notificationTitle: 'You are online',
      notificationBody: 'SuperBasket Partner is sharing your location for orders and rides.',
      notificationColor: '#0F766E',
      killServiceOnDestroy: false,
    },
  };
}

let foregroundWatcher: Location.LocationSubscription | null = null;

/** Starts (or re-tunes) background updates. Falls back to a foreground watcher without background permission. */
export async function startLocationUpdates(activeJob: boolean): Promise<PermissionResult> {
  currentInterval = activeJob ? LOCATION_INTERVAL_ACTIVE_MS : LOCATION_INTERVAL_IDLE_MS;
  cachedRole = await loadRole();
  const perm = await requestLocationPermissions();
  if (perm === 'denied') return perm;

  if (perm === 'granted' && Platform.OS !== 'web') {
    stopForegroundWatcher();
    // Calling start again with new options updates the running task.
    await Location.startLocationUpdatesAsync(LOCATION_TASK, options(currentInterval));
  } else {
    stopForegroundWatcher();
    foregroundWatcher = await Location.watchPositionAsync(
      { accuracy: Location.Accuracy.High, timeInterval: currentInterval, distanceInterval: 15 },
      (loc) => void postLocation(loc),
    );
  }
  // Send one fix immediately so dispatch sees the partner without waiting a full interval.
  lastSentAt = 0;
  Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.Balanced })
    .then((loc) => postLocation(loc))
    .catch(() => undefined);
  return perm;
}

function stopForegroundWatcher(): void {
  foregroundWatcher?.remove();
  foregroundWatcher = null;
}

export async function stopLocationUpdates(): Promise<void> {
  stopForegroundWatcher();
  try {
    if (await Location.hasStartedLocationUpdatesAsync(LOCATION_TASK)) {
      await Location.stopLocationUpdatesAsync(LOCATION_TASK);
    }
  } catch {
    // task was not registered
  }
  cachedRole = null;
}

export async function currentPosition(): Promise<{ lat: number; lng: number } | null> {
  try {
    const loc = await Location.getLastKnownPositionAsync();
    if (loc) return { lat: loc.coords.latitude, lng: loc.coords.longitude };
    const fresh = await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.Balanced });
    return { lat: fresh.coords.latitude, lng: fresh.coords.longitude };
  } catch {
    return null;
  }
}
