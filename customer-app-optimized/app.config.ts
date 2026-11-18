import type { ConfigContext, ExpoConfig } from 'expo/config';

/**
 * Expo app config. Keys are never committed: they are read from the build
 * environment (`.env` locally, EAS environment variables / secrets on EAS
 * Build) when the config is evaluated. See `.env.example`.
 */
const googleMapsAndroidApiKey = process.env.GOOGLE_MAPS_ANDROID_API_KEY?.trim();
/**
 * Path to the Firebase google-services.json for com.superbasket.customer.
 * Android Expo push tokens need FCM initialised from it; without it
 * getExpoPushTokenAsync throws and no Android device gets pushes. Provide it
 * as an EAS file environment variable (GOOGLE_SERVICES_JSON) so it stays out
 * of the repo, and upload the FCM V1 service-account key to EAS credentials.
 */
const googleServicesFile = process.env.GOOGLE_SERVICES_JSON?.trim();

export default ({ config }: ConfigContext): ExpoConfig => ({
  ...config,
  name: 'SuperBasket',
  slug: 'superbasket-customer',
  version: '1.0.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  scheme: 'superbasket',
  userInterfaceStyle: 'light',
  newArchEnabled: true,
  ios: {
    supportsTablet: true,
    bundleIdentifier: 'com.superbasket.customer',
    infoPlist: {
      NSLocationWhenInUseUsageDescription:
        'SuperBasket uses your location to show nearby stores, restaurants, drivers and delivery estimates.',
      LSApplicationQueriesSchemes: ['tez', 'phonepe', 'paytmmp'],
    },
  },
  android: {
    package: 'com.superbasket.customer',
    adaptiveIcon: {
      backgroundColor: '#E6F4FE',
      foregroundImage: './assets/images/android-icon-foreground.png',
      backgroundImage: './assets/images/android-icon-background.png',
      monochromeImage: './assets/images/android-icon-monochrome.png',
    },
    edgeToEdgeEnabled: true,
    predictiveBackGestureEnabled: false,
    permissions: [
      'ACCESS_COARSE_LOCATION',
      'ACCESS_FINE_LOCATION',
      'android.permission.ACCESS_COARSE_LOCATION',
      'android.permission.ACCESS_FINE_LOCATION',
    ],
    ...(googleMapsAndroidApiKey
      ? { config: { googleMaps: { apiKey: googleMapsAndroidApiKey } } }
      : {}),
    ...(googleServicesFile ? { googleServicesFile } : {}),
  },
  web: {
    output: 'static',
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
        dark: {
          image: './assets/images/splash-icon.png',
          imageWidth: 256,
          backgroundColor: '#D72022',
        },
      },
    ],
    'expo-secure-store',
    [
      'expo-image-picker',
      {
        photosPermission: 'Allow access to your photos to set a profile picture and attach photos to support requests.',
        cameraPermission: false,
        microphonePermission: false,
      },
    ],
    [
      'expo-location',
      {
        locationWhenInUsePermission:
          'Allow SuperBasket to use your location to show nearby stores, restaurants, drivers and delivery estimates.',
      },
    ],
    'expo-video',
    [
      'expo-notifications',
      {
        color: '#D72022',
      },
    ],
  ],
  experiments: {
    typedRoutes: true,
  },
  extra: {
    router: {},
    eas: {
      projectId: '89bdffed-fe1e-4493-aad6-e56952aadbd5',
    },
  },
  owner: 'gaurav87',
});
