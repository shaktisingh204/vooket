/**
 * Global test setup for the UI smoke tests.
 *
 * Native-only packages and device services (GPS task, offer ringtone) are
 * replaced with inert stand-ins and expo-router's hooks are swapped for spies
 * (see `router.js`), so a screen can be rendered on its own without a
 * navigator. Network access goes through `global.fetch`, which each test
 * replaces via `mockApi()`.
 */
jest.mock('expo-router', () => require('./router').expoRouterMock);

jest.mock('react-native-safe-area-context', () => require('react-native-safe-area-context/jest/mock').default);

// Background GPS reporting needs expo-task-manager + OS permissions.
jest.mock('@/services/location', () => ({
  LOCATION_TASK: 'test-location-task',
  requestLocationPermissions: jest.fn(async () => 'granted'),
  startLocationUpdates: jest.fn(async () => 'granted'),
  stopLocationUpdates: jest.fn(async () => undefined),
  currentPosition: jest.fn(async () => ({ lat: 28.6139, lng: 77.209 })),
}));

// The offer ringtone plays through expo-audio.
jest.mock('@/services/sound', () => ({
  startOfferAlert: jest.fn(async () => undefined),
  stopOfferAlert: jest.fn(),
}));

jest.mock('expo-haptics', () => ({
  notificationAsync: jest.fn(() => Promise.resolve()),
  impactAsync: jest.fn(() => Promise.resolve()),
  selectionAsync: jest.fn(() => Promise.resolve()),
  NotificationFeedbackType: { Success: 'success', Warning: 'warning', Error: 'error' },
  ImpactFeedbackStyle: { Light: 'light', Medium: 'medium', Heavy: 'heavy' },
}));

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
    scheduleNotificationAsync: jest.fn(() => Promise.resolve('id')),
    dismissAllNotificationsAsync: jest.fn(() => Promise.resolve()),
    setBadgeCountAsync: jest.fn(() => Promise.resolve(true)),
    AndroidImportance: { MAX: 5, HIGH: 4, DEFAULT: 3, LOW: 2, MIN: 1 },
    AndroidNotificationVisibility: { PUBLIC: 1, PRIVATE: 0, SECRET: -1 },
  };
});

// Deliver React Query notifications synchronously instead of on a 0ms timer,
// so responses land inside RNTL's waitFor/findBy window rather than after it.
require('@tanstack/react-query').notifyManager.setScheduler((callback) => callback());

afterEach(() => {
  require('./router').resetRouter();
});
