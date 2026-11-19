/**
 * UI smoke tests (proposal §8.4). Screens render against a mocked API:
 * `global.fetch` is replaced per test by `__tests__/support/mockApi`.
 */
module.exports = {
  preset: 'jest-expo',
  setupFilesAfterEnv: ['<rootDir>/__tests__/support/setup.js'],
  testMatch: ['<rootDir>/__tests__/**/*.test.[jt]s?(x)'],
  transformIgnorePatterns: [
    'node_modules/(?!((jest-)?react-native|@react-native(-community)?|@react-native-google-signin|expo(nent)?|@expo(nent)?/.*|@expo-google-fonts/.*|react-navigation|@react-navigation/.*|lucide-react-native|react-native-svg|@tanstack/.*|zustand))',
  ],
  moduleNameMapper: {
    "^lucide-react-native$": "<rootDir>/__tests__/support/iconStub.js",
    '^@/(.*)$': '<rootDir>/src/$1',
  },
};
