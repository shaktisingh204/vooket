/**
 * UI smoke tests (proposal §8.4). Screens render against a mocked API:
 * `global.fetch` is replaced per test by `__tests__/support/mockApi`.
 */
module.exports = {
  preset: 'jest-expo',
  setupFilesAfterEnv: ['<rootDir>/__tests__/support/setup.js'],
  testMatch: ['<rootDir>/__tests__/**/*.test.[jt]s?(x)'],
  transformIgnorePatterns: [
    'node_modules/(?!((jest-)?react-native|@react-native(-community)?|expo(nent)?|@expo(nent)?/.*|react-navigation|@react-navigation/.*|@tanstack/.*|zustand))',
  ],
  moduleNameMapper: {
    // Icon fonts need expo-font/expo-asset at runtime; tests only need a View.
    '^@expo/vector-icons(/.*)?$': '<rootDir>/__tests__/support/iconStub.js',
    '^@/(.*)$': '<rootDir>/src/$1',
  },
};
