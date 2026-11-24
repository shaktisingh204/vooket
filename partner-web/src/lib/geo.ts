const GEOLOCATION_ERRORS: Record<number, string> = {
  1: 'Location permission denied. Please allow location access in your browser and try again.',
  2: 'Your location could not be determined. Please try again.',
  3: 'Location request timed out. Please try again.',
};

export interface Coordinates {
  latitude: number;
  longitude: number;
}

/** Optional fix metadata the location endpoints accept (all optional). */
export interface LocationExtras {
  heading?: number;
  /** km/h */
  speed?: number;
  /** metres */
  accuracy?: number;
}

const clamp = (value: number, min: number, max: number) => Math.min(max, Math.max(min, value));

/**
 * Turn a browser fix into the API's optional fields, dropping anything the
 * device did not report (the API rejects explicit nulls) and converting
 * speed from m/s to km/h.
 */
export function locationExtras(coords: GeolocationCoordinates): LocationExtras {
  const extras: LocationExtras = {};
  if (Number.isFinite(coords.accuracy)) extras.accuracy = clamp(Math.round(coords.accuracy), 0, 5000);
  if (coords.heading != null && Number.isFinite(coords.heading)) extras.heading = clamp(coords.heading, 0, 360);
  if (coords.speed != null && Number.isFinite(coords.speed)) extras.speed = clamp(coords.speed * 3.6, 0, 180);
  return extras;
}

export function getCurrentPosition(): Promise<Coordinates> {
  return new Promise((resolve, reject) => {
    if (typeof navigator === 'undefined' || !navigator.geolocation) {
      reject(new Error('Location services are not supported on this device.'));
      return;
    }

    navigator.geolocation.getCurrentPosition(
      (pos) => resolve({ latitude: pos.coords.latitude, longitude: pos.coords.longitude }),
      (err) => reject(new Error(GEOLOCATION_ERRORS[err.code] ?? 'Could not get your location.')),
      { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 },
    );
  });
}
/** Great-circle distance in kilometres between two points (haversine). */
export function distanceKm(a: { lat: number; lng: number }, b: { lat: number; lng: number }): number {
  const rad = (d: number) => (d * Math.PI) / 180;
  const dLat = rad(b.lat - a.lat);
  const dLng = rad(b.lng - a.lng);
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.lat)) * Math.cos(rad(b.lat)) * Math.sin(dLng / 2) ** 2;
  return 2 * 6371 * Math.asin(Math.min(1, Math.sqrt(h)));
}

/** "350 m away" under a kilometre, "2.4 km away" above. */
export function formatDistanceAway(km: number): string {
  if (!Number.isFinite(km)) return '';
  if (km < 1) return `${Math.max(10, Math.round((km * 1000) / 10) * 10)} m away`;
  return `${km < 10 ? km.toFixed(1) : Math.round(km)} km away`;
}

/** "updated just now" / "updated 3 min ago" from an ISO timestamp. */
export function formatUpdatedAgo(iso?: string | null, now = Date.now()): string {
  if (!iso) return '';
  const t = new Date(iso).getTime();
  if (Number.isNaN(t)) return '';
  const minutes = Math.floor(Math.max(0, now - t) / 60_000);
  return minutes < 1 ? 'updated just now' : `updated ${minutes} min ago`;
}
