// https://docs.expo.dev/guides/using-eslint/
const { defineConfig } = require('eslint/config');
const expoConfig = require('eslint-config-expo/flat');
const globals = require('globals');

module.exports = defineConfig([
  expoConfig,
  {
    ignores: ['dist/*'],
  },
  {
    // UI smoke tests (jest-expo): jest globals.
    files: ['__tests__/**', 'jest.config.js'],
    languageOptions: { globals: { ...globals.jest, ...globals.node } },
  },
]);
