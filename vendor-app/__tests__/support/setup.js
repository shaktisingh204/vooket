/**
 * Global test setup for the UI smoke tests.
 *
 * Native-only packages are replaced with inert stand-ins and expo-router's
 * hooks are swapped for spies (see `router.js`), so a screen can be rendered on
 * its own without a navigator. Network access goes through `global.fetch`,
 * which each test replaces via `mockApi()`.
 */
jest.mock('expo-router', () => require('./router').expoRouterMock);

jest.mock('react-native-safe-area-context', () => require('react-native-safe-area-context/jest/mock').default);

jest.mock('@react-native-community/netinfo', () =>
  require('@react-native-community/netinfo/jest/netinfo-mock.js'),
);

jest.mock('react-native-maps', () => {
  const React = require('react');
  const { View } = require('react-native');
  const Stub = (props) => React.createElement(View, props, props.children);
  return { __esModule: true, default: Stub, Marker: Stub, Polyline: Stub, Circle: Stub, PROVIDER_GOOGLE: 'google' };
});

jest.mock('pusher-js', () =>
  jest.fn().mockImplementation(() => ({
    subscribe: jest.fn(() => ({ bind: jest.fn(), unbind: jest.fn(), unbind_all: jest.fn() })),
    unsubscribe: jest.fn(),
    disconnect: jest.fn(),
    connection: { bind: jest.fn(), unbind: jest.fn(), state: 'disconnected' },
  })),
);

jest.mock('expo-av', () => ({
  Audio: {
    setAudioModeAsync: jest.fn(() => Promise.resolve()),
    Sound: { createAsync: jest.fn(() => Promise.resolve({ sound: { playAsync: jest.fn(), stopAsync: jest.fn(), unloadAsync: jest.fn(), setIsLoopingAsync: jest.fn() } })) },
  },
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
