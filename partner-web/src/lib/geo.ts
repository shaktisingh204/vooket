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