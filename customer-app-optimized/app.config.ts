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
  name: 'Vooket',
  slug: 'superbasket-customer',
  version: '1.0.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  // `superbasket://` stays first so existing links, password-reset emails and
  // Linking.createURL keep working; `vooket://` is an additional alias.
  scheme: ['superbasket', 'vooket'],
  userInterfaceStyle: 'automatic',
  newArchEnabled: true,
  ios: {
    supportsTablet: true,
    bundleIdentifier: 'com.superbasket.customer',
    infoPlist: {
      NSLocationWhenInUseUsageDescription:
        'Vooket uses your location to show nearby stores, restaurants, drivers and delivery estimates, and shares it with our operations team while an order or ride is active.',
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
        // Not `false`: that would strip the microphone permission voice
        // search needs (it blocks RECORD_AUDIO / deletes the iOS string).
        microphonePermission:
          'Allow Vooket to use the microphone so you can search and talk to the assistant with your voice.',
      },
    ],
    [
      'expo-location',
      {
        locationWhenInUsePermission:
          'Allow Vooket to use your location to show nearby stores, restaurants, drivers and delivery estimates, and to share it with our operations team while an order or ride is active.',
      },
    ],
    'expo-video',
    [
      // Voice search and the voice assistant (§7.1). Adds the iOS microphone
      // and speech-recognition usage strings and Android RECORD_AUDIO.
      'expo-speech-recognition',
      {
        microphonePermission:
          'Allow Vooket to use the microphone so you can search and talk to the assistant with your voice.',
        speechRecognitionPermission:
          'Allow Vooket to turn your speech into text for voice search and the voice assistant.',
        androidSpeechServicePackages: ['com.google.android.googlequicksearchbox'],
      },
    ],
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
    // Read by src/shared/utils/nativeMaps.ts: an Android build without a
    // Maps key hides the map screens' MapView instead of showing a blank map.
    googleMapsAndroid: Boolean(googleMapsAndroidApiKey),
    eas: {
      projectId: '89bdffed-fe1e-4493-aad6-e56952aadbd5',
    },
  },
  owner: 'gaurav87',
});
