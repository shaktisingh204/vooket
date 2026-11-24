/**
 * Global test setup for the UI smoke tests.
 *
 * Native-only packages are replaced with inert stand-ins and expo-router's
 * hooks are swapped for spies (see `router.js`), so a screen can be rendered on
 * its own without a navigator. Network access goes through `global.fetch`,
 * which each test replaces via `mockApi()`.
 */

jest.mock('expo-router', () => require('./router').expoRouterMock);

jest.mock('@react-native-async-storage/async-storage', () =>
  require('@react-native-async-storage/async-storage/jest/async-storage-mock'),
);

jest.mock('@react-native-community/netinfo', () =>
  require('@react-native-community/netinfo/jest/netinfo-mock.js'),
);

jest.mock('react-native-maps', () => {
  const React = require('react');
  const { View } = require('react-native');
  const Stub = (props) => React.createElement(View, props, props.children);
  // MapView is driven imperatively (camera moves), so its ref exposes no-op
  // versions of the methods screens call.
  const MapView = React.forwardRef((props, ref) => {
    React.useImperativeHandle(ref, () => ({
      animateToRegion: jest.fn(),
      animateCamera: jest.fn(),
      fitToCoordinates: jest.fn(),
      getCamera: jest.fn(async () => ({ center: { latitude: 0, longitude: 0 }, zoom: 15 })),
    }));
    return React.createElement(View, props, props.children);
  });
  return {
    __esModule: true,
    default: MapView,
    Marker: Stub,
    Polyline: Stub,
    Circle: Stub,
    PROVIDER_GOOGLE: 'google',
    PROVIDER_DEFAULT: undefined,
  };
});

jest.mock('pusher-js/react-native', () => {
  return jest.fn().mockImplementation(() => ({
    subscribe: jest.fn(() => ({ bind: jest.fn(), unbind: jest.fn(), unbind_all: jest.fn() })),
    unsubscribe: jest.fn(),
    disconnect: jest.fn(),
    connection: { bind: jest.fn(), unbind: jest.fn(), state: 'disconnected' },
  }));
});

jest.mock('expo-font', () => ({
  ...jest.requireActual('expo-font'),
  useFonts: () => [true, null],
  isLoaded: () => true,
  loadAsync: jest.fn(() => Promise.resolve()),
}));

afterEach(() => {
  require('./router').resetRouter();
});

jest.mock('react-native-safe-area-context', () => require('react-native-safe-area-context/jest/mock').default);

jest.mock('expo-video', () => {
  const React = require('react');
  const { View } = require('react-native');
  return {
    useVideoPlayer: () => ({ play: jest.fn(), pause: jest.fn(), replace: jest.fn(), addListener: jest.fn(() => ({ remove: jest.fn() })) }),
    VideoView: (props) => React.createElement(View, { testID: props.testID }),
  };
});

jest.mock('expo-notifications', () => {
  const subscription = { remove: jest.fn() };
  return {
    setNotificationHandler: jest.fn(),
    setNotificationChannelAsync: jest.fn(() => Promise.resolve(null)),
    getPermissionsAsync: jest.fn(() => Promise.resolve({ status: 'denied', granted: false, canAskAgain: true })),
    requestPermissionsAsync: jest.fn(() => Promise.resolve({ status: 'denied', granted: false, canAskAgain: true })),
    getExpoPushTokenAsync: jest.fn(() => Promise.resolve({ data: 'ExponentPushToken[test]' })),
    getDevicePushTokenAsync: jest.fn(() => Promise.resolve({ data: 'device-token', type: 'android' })),
    addNotificationReceivedListener: jest.fn(() => subscription),
    addNotificationResponseReceivedListener: jest.fn(() => subscription),
    addPushTokenListener: jest.fn(() => subscription),
    getLastNotificationResponseAsync: jest.fn(() => Promise.resolve(null)),
    useLastNotificationResponse: jest.fn(() => null),
    scheduleNotificationAsync: jest.fn(() => Promise.resolve('id')),
    dismissAllNotificationsAsync: jest.fn(() => Promise.resolve()),
    setBadgeCountAsync: jest.fn(() => Promise.resolve(true)),
    AndroidImportance: { MAX: 5, HIGH: 4, DEFAULT: 3, LOW: 2, MIN: 1 },
    AndroidNotificationVisibility: { PUBLIC: 1, PRIVATE: 0, SECRET: -1 },
  };
});

jest.mock('expo-crypto', () => {
  let n = 0;
  return {
    ...jest.requireActual('expo-crypto'),
    randomUUID: jest.fn(() => `00000000-0000-4000-8000-${String(++n).padStart(12, '0')}`),
    digestStringAsync: jest.fn(async (_alg, value) => `digest:${value}`),
    CryptoDigestAlgorithm: { SHA256: 'SHA-256' },
  };
});

// Toasts stay in the store (no auto-dismiss timer) so tests can assert on
// them, and are cleared between tests.
jest.mock('@/shared/stores/toastStore', () => {
  const actual = jest.requireActual('@/shared/stores/toastStore');
  const showToast = actual.useToastStore.getState().showToast;
  actual.useToastStore.setState({ showToast: (message, type) => showToast(message, type, 0) });
  return actual;
});

afterEach(() => {
  require('@/shared/stores/toastStore').useToastStore.getState().clearToasts();
});

// Haptics are a native call; tests only need to know a tap asked for one.
jest.mock('expo-haptics', () => ({
  impactAsync: jest.fn(() => Promise.resolve()),
  ImpactFeedbackStyle: { Light: 'light', Medium: 'medium', Heavy: 'heavy' },
}));

// Deliver React Query notifications synchronously instead of on a 0ms timer,
// so responses land inside RNTL's waitFor/findBy window rather than after it.
require('@tanstack/react-query').notifyManager.setScheduler((callback) => callback());
