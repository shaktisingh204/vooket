/** Runtime configuration. Only EXPO_PUBLIC_* values are inlined into the bundle. */
// Release builds never fall back to localhost: the URL comes from the EAS
// build profile (eas.json).
export const API_BASE_URL = (
  process.env.EXPO_PUBLIC_API_BASE_URL ?? (__DEV__ ? 'http://localhost:8000/api/v1' : '')
).replace(/\/$/, '');

/** Origin of the API (no /api/v1) — used for /broadcasting/auth fallback. */
export const API_ORIGIN = API_BASE_URL.replace(/\/api\/v\d+$/, '');

export const REVERB = {
  key: process.env.EXPO_PUBLIC_REVERB_APP_KEY ?? '',
  host: process.env.EXPO_PUBLIC_REVERB_HOST ?? (__DEV__ ? 'localhost' : ''),
  port: Number(process.env.EXPO_PUBLIC_REVERB_PORT ?? 8080),
  scheme: (process.env.EXPO_PUBLIC_REVERB_SCHEME ?? 'http') as 'http' | 'https',
};

/** Location reporting cadence (ms). */
export const LOCATION_INTERVAL_ACTIVE_MS = 10_000;
export const LOCATION_INTERVAL_IDLE_MS = 30_000;

/** Fallback polling cadence for offers when realtime is not connected. */
export const OFFER_POLL_MS = 8_000;
export const OFFER_POLL_REALTIME_MS = 30_000;
