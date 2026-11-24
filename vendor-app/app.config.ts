import type { ConfigContext, ExpoConfig } from 'expo/config';

/**
 * Expo app config for the Vooket Vendor (merchant) app.
 *
 * Nothing secret is committed: identifiers and endpoints are read from the
 * build environment (`.env` locally, EAS environment variables on EAS Build).
 * See `.env.example`.
 */
const bundleId = process.env.VENDOR_APP_BUNDLE_ID?.trim() || 'com.superbasket.vendor';
const easProjectId = process.env.EAS_PROJECT_ID?.trim();
const owner = process.env.EXPO_OWNER?.trim();
/** Google Maps SDK key for the store-location map on Android (iOS uses Apple Maps). */
const googleMapsAndroidApiKey = process.env.GOOGLE_MAPS_ANDROID_API_KEY?.trim();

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
  name: process.env.VENDOR_APP_NAME?.trim() || 'Vooket Vendor',
  slug: 'superbasket-vendor',
  version: '1.0.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  // `superbasketvendor://` stays first so existing links keep working;
  // `vooketvendor://` is an additional alias.
  scheme: ['superbasketvendor', 'vooketvendor'],
  userInterfaceStyle: 'light',
  newArchEnabled: true,
  ios: {
    supportsTablet: true,
    bundleIdentifier: bundleId,
    infoPlist: {
      NSCameraUsageDescription: 'Take photos of your products for customers and of your KYC documents for verification.',
      NSPhotoLibraryUsageDescription: 'Choose product photos for customers and KYC document photos for verification.',
      NSLocationWhenInUseUsageDescription: 'Use your current location to pin your store on the map.',
      UIBackgroundModes: ['remote-notification', 'audio'],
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
    permissions: ['POST_NOTIFICATIONS', 'VIBRATE', 'CAMERA', 'ACCESS_COARSE_LOCATION', 'ACCESS_FINE_LOCATION'],
    ...(googleMapsAndroidApiKey ? { config: { googleMaps: { apiKey: googleMapsAndroidApiKey } } } : {}),
    ...(process.env.GOOGLE_SERVICES_JSON ? { googleServicesFile: process.env.GOOGLE_SERVICES_JSON } : {}),
  },
  web: {
    output: 'single',
    favicon: './assets/images/favicon.png',
  },
  plugins: [
    'expo-router',
    [
      'expo-splash-screen',
      {
        image: './assets/images/splash-icon.png',
        imageWidth: 256,
        resizeMode: 'contain',
        backgroundColor: '#D72022',
      },
    ],
    'expo-secure-store',
    [
      'expo-notifications',
      {
        color: '#D72022',
        sounds: ['./assets/sounds/new_order.wav'],
      },
    ],
    [
      'expo-image-picker',
      {
        photosPermission: 'Choose product photos to show them to customers.',
        cameraPermission: 'Take photos of your products to show them to customers.',
      },
    ],
    [
      'expo-location',
      {
        locationWhenInUsePermission: 'Use your current location to pin your store on the map.',
      },
    ],
  ],
  experiments: {
    typedRoutes: false,
  },
  extra: {
    router: {},
    // Android's Google Maps SDK aborts without a key, so the app only mounts
    // the map there when one was configured (address search still works).
    androidMapsEnabled: !!googleMapsAndroidApiKey,
    ...(easProjectId ? { eas: { projectId: easProjectId } } : {}),
  },
  ...(owner ? { owner } : {}),
});
