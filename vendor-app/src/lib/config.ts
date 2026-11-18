/**
 * Runtime configuration. Only EXPO_PUBLIC_* variables are inlined into the
 * bundle, so nothing secret may live here.
 */
const trimSlash = (v: string) => v.replace(/\/+$/, '');

export const API_BASE_URL = trimSlash(
  process.env.EXPO_PUBLIC_API_BASE_URL?.trim() || 'http://localhost:8000/api/v1',
);

export const REVERB = {
  key: process.env.EXPO_PUBLIC_REVERB_APP_KEY?.trim() || '',
  host: process.env.EXPO_PUBLIC_REVERB_HOST?.trim() || 'localhost',
  port: Number(process.env.EXPO_PUBLIC_REVERB_PORT || 8080),
  scheme: (process.env.EXPO_PUBLIC_REVERB_SCHEME?.trim() || 'http') as 'http' | 'https',
};

/** Broadcasting auth lives under the API prefix per contract C3. */
export const BROADCAST_AUTH_URL = `${API_BASE_URL}/broadcasting/auth`;

/** Identifies this client on push-token registration (C2). */
export const APP_ID = 'vendor_app';

/** Order polling interval used whenever realtime is not connected. */
export const ORDER_POLL_MS = 15000;
