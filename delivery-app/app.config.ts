import type { ConfigContext, ExpoConfig } from 'expo/config';

/**
 * Vooket Partner — one app for delivery partners and ride drivers.
 * Identifiers and keys come from the build environment (`.env` locally,
 * EAS environment variables on EAS Build). See `.env.example`.
 */
const bundleId = process.env.APP_BUNDLE_ID?.trim() || 'com.superbasket.partner';
const appName = process.env.APP_NAME?.trim() || 'Vooket Partner';
const easProjectId = process.env.EAS_PROJECT_ID?.trim();
const easOwner = process.env.EAS_OWNER?.trim();
const googleMapsAndroidApiKey = process.env.GOOGLE_MAPS_ANDROID_API_KEY?.trim();

const LOCATION_ALWAYS =
  'Vooket Partner shares your location while you are online so nearby orders and rides can be offered to you and customers can track their delivery, even when the app is in the background.';
const LOCATION_WHEN_IN_USE =
  'Vooket Partner uses your location to offer you nearby orders and rides and to guide you to pickups and drops.';

/**
 * Preview and production builds read their public API and realtime settings
 * from eas.json (API URL and the Reverb key/host/port/scheme; the Reverb key
 * is public, the API serves it at /app-config). An EAS environment variable of
 * the same name can supply a value a profile leaves out. A build
 * without the API URL cannot reach any server, so it fails; a missing Reverb
 * value only disables live updates (the app polls), so it warns in the build
 * log. See docs/DEPLOYMENT.md, "Mobile builds (EAS)".
 */
const easBuildProfile = process.env.EAS_BUILD_PROFILE;
if (easBuildProfile === 'preview' || easBuildProfile === 'production') {
  if (!process.env.EXPO_PUBLIC_API_BASE_URL?.trim()) {
    throw new Error(`EXPO_PUBLIC_API_BASE_URL is not set for the "${easBuildProfile}" EAS build profile.`);
  }
  const missingRealtime = [
    'EXPO_PUBLIC_REVERB_APP_KEY',
    'EXPO_PUBLIC_REVERB_HOST',
    'EXPO_PUBLIC_REVERB_PORT',
    'EXPO_PUBLIC_REVERB_SCHEME',
  ].filter((name) => !process.env[name]?.trim());
  if (missingRealtime.length > 0) {
    console.warn(
      `[${easBuildProfile} build] ${missingRealtime.join(', ')} not set: realtime updates are disabled and the app falls back to polling. ` +
        `Run: eas env:create --environment ${easBuildProfile} --name EXPO_PUBLIC_REVERB_APP_KEY --visibility plaintext`
    );
  }
}

export default ({ config }: ConfigContext): ExpoConfig => ({
  ...config,
  name: appName,
  slug: 'superbasket-partner',
  version: '1.0.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  // `superbasketpartner://` stays first so existing links keep working;
  // `vooketpartner://` is an additional alias.
  scheme: ['superbasketpartner', 'vooketpartner'],
  userInterfaceStyle: 'light',
  newArchEnabled: true,
  ios: {
    supportsTablet: false,
    bundleIdentifier: bundleId,
    infoPlist: {
      NSLocationWhenInUseUsageDescription: LOCATION_WHEN_IN_USE,
      NSLocationAlwaysAndWhenInUseUsageDescription: LOCATION_ALWAYS,
      NSLocationAlwaysUsageDescription: LOCATION_ALWAYS,
      NSCameraUsageDescription: 'Vooket Partner uses the camera to capture your KYC documents and delivery proof.',
      NSPhotoLibraryUsageDescription: 'Vooket Partner needs photo access to upload your KYC documents.',
      UIBackgroundModes: ['location', 'fetch', 'remote-notification'],
      LSApplicationQueriesSchemes: ['comgooglemaps', 'googlemaps', 'maps'],
    },
  },
  android: {
    package: bundleId,
    adaptiveIcon: {
      backgroundColor: '#E6F4FE',
      foregroundImage: './assets/images/android-icon-foreground.png',
      backgroundImage: './assets/images/android-icon-background.png',
      monochromeImage: './assets/images/android-icon-monochrome.png',
    },
    edgeToEdgeEnabled: true,
    predictiveBackGestureEnabled: false,
    permissions: [
      'android.permission.ACCESS_COARSE_LOCATION',
      'android.permission.ACCESS_FINE_LOCATION',
      'android.permission.ACCESS_BACKGROUND_LOCATION',
      'android.permission.FOREGROUND_SERVICE',
      'android.permission.FOREGROUND_SERVICE_LOCATION',
      'android.permission.POST_NOTIFICATIONS',
      'android.permission.VIBRATE',
      'android.permission.WAKE_LOCK',
      'android.permission.CAMERA',
    ],
    ...(googleMapsAndroidApiKey ? { config: { googleMaps: { apiKey: googleMapsAndroidApiKey } } } : {}),
  },
  plugins: [
    'expo-router',
    [
      'expo-splash-screen',
      {
        image: './assets/images/splash-icon.png',
        imageWidth: 256,
        resizeMode: 'contain',
        backgroundColor: '#0F766E',
      },
    ],
    'expo-secure-store',
    [
      'expo-location',
      {
        locationAlwaysAndWhenInUsePermission: LOCATION_ALWAYS,
        locationAlwaysPermission: LOCATION_ALWAYS,
        locationWhenInUsePermission: LOCATION_WHEN_IN_USE,
        isIosBackgroundLocationEnabled: true,
        isAndroidBackgroundLocationEnabled: true,
        isAndroidForegroundServiceEnabled: true,
      },
    ],
    [
      'expo-notifications',
      {
        color: '#0F766E',
        sounds: ['./assets/sounds/offer.wav'],
      },
    ],
    [
      'expo-image-picker',
      {
        photosPermission: 'Vooket Partner needs photo access to upload your KYC documents.',
        cameraPermission: 'Vooket Partner uses the camera to capture your KYC documents and delivery proof.',
      },
    ],
    'expo-document-picker',
    'expo-audio',
  ],
  experiments: {
    typedRoutes: false,
  },
  extra: {
    router: {},
    ...(easProjectId ? { eas: { projectId: easProjectId } } : {}),
  },
  ...(easOwner ? { owner: easOwner } : {}),
});
