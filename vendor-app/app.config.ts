import type { ConfigContext, ExpoConfig } from 'expo/config';

/**
 * Expo app config for the SuperBasket vendor (merchant) app.
 *
 * Nothing secret is committed: identifiers and endpoints are read from the
 * build environment (`.env` locally, EAS environment variables on EAS Build).
 * See `.env.example`.
 */
const bundleId = process.env.VENDOR_APP_BUNDLE_ID?.trim() || 'com.superbasket.vendor';
const easProjectId = process.env.EAS_PROJECT_ID?.trim();
const owner = process.env.EXPO_OWNER?.trim();

export default ({ config }: ConfigContext): ExpoConfig => ({
  ...config,
  name: process.env.VENDOR_APP_NAME?.trim() || 'SuperBasket Partner Store',
  slug: 'superbasket-vendor',
  version: '1.0.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  scheme: 'superbasketvendor',
  userInterfaceStyle: 'light',
  newArchEnabled: true,
  ios: {
    supportsTablet: true,
    bundleIdentifier: bundleId,
    infoPlist: {
      NSCameraUsageDescription: 'Take photos of your products to show them to customers.',
      NSPhotoLibraryUsageDescription: 'Choose product photos to show them to customers.',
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
    permissions: ['POST_NOTIFICATIONS', 'VIBRATE', 'CAMERA'],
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
  ],
  experiments: {
    typedRoutes: false,
  },
  extra: {
    router: {},
    ...(easProjectId ? { eas: { projectId: easProjectId } } : {}),
  },
  ...(owner ? { owner } : {}),
});
