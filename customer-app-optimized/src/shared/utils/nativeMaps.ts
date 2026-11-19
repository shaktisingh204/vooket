import { Platform } from 'react-native';
import Constants, { ExecutionEnvironment } from 'expo-constants';

/**
 * Pure rule behind nativeMapsAvailable(), split out so it can be tested
 * without a native build.
 */
export function mapsAvailableFor(
  os: string,
  executionEnvironment: string | undefined,
  extra: { googleMapsAndroid?: unknown } | undefined,
): boolean {
  if (os !== 'android') return true;
  if (executionEnvironment === ExecutionEnvironment.StoreClient) return true;
  return extra?.googleMapsAndroid === true;
}

/**
 * Whether the native map (react-native-maps) can be rendered on this build.
 *
 * Android uses the Google Maps SDK, which needs the API key baked into the
 * build (GOOGLE_MAPS_ANDROID_API_KEY → app.config.ts `extra.googleMapsAndroid`).
 * A build made without it would show a blank map or crash, so every map
 * screen checks this and shows a plain fallback instead. iOS uses Apple Maps
 * (no key) and Expo Go ships its own key, so both always count as available.
 */
export function nativeMapsAvailable(): boolean {
  return mapsAvailableFor(
    Platform.OS,
    Constants.executionEnvironment,
    Constants.expoConfig?.extra as { googleMapsAndroid?: unknown } | undefined,
  );
}

/** Shown in place of a map when nativeMapsAvailable() is false. */
export const MAP_UNAVAILABLE_MESSAGE = 'Map is not available on this device.';
