import { Platform } from 'react-native';
import Constants from 'expo-constants';

/**
 * Runtime configuration. Only EXPO_PUBLIC_* variables are inlined into the
 * bundle, so nothing secret may live here.
 */
const trimSlash = (v: string) => v.replace(/\/+$/, '');

// Release builds never fall back to localhost: the URL comes from the EAS
// build profile (eas.json), and a missing value fails loudly instead of
// silently pointing a store build at the device itself.
export const API_BASE_URL = trimSlash(
  process.env.EXPO_PUBLIC_API_BASE_URL?.trim() || (__DEV__ ? 'http://localhost:8000/api/v1' : ''),
);

export const REVERB = {
  key: process.env.EXPO_PUBLIC_REVERB_APP_KEY?.trim() || '',
  host: process.env.EXPO_PUBLIC_REVERB_HOST?.trim() || (__DEV__ ? 'localhost' : ''),
  port: Number(process.env.EXPO_PUBLIC_REVERB_PORT || 8080),
  scheme: (process.env.EXPO_PUBLIC_REVERB_SCHEME?.trim() || 'http') as 'http' | 'https',
};

/** Broadcasting auth lives under the API prefix per contract C3. */
export const BROADCAST_AUTH_URL = `${API_BASE_URL}/broadcasting/auth`;

/** Identifies this client on push-token registration (C2). */
export const APP_ID = 'vendor_app';

/** Order polling interval used whenever realtime is not connected. */
export const ORDER_POLL_MS = 15000;

/**
 * Whether the native store-location map can be shown. iOS uses Apple Maps (no
 * key); Android needs GOOGLE_MAPS_ANDROID_API_KEY at build time (see
 * app.config.ts), because the Google Maps SDK aborts without one; web has no
 * native map. Address search works everywhere.
 */
export function nativeMapAvailable(): boolean {
  if (Platform.OS === 'web') return false;
  if (Platform.OS === 'ios') return true;
  return Constants.expoConfig?.extra?.androidMapsEnabled === true;
}
