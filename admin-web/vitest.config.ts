import { defineConfig, mergeConfig } from 'vitest/config';
import viteConfig from './vite.config';

/** UI smoke tests (proposal §8.4): pages render in jsdom against a mocked API. */
export default mergeConfig(
  viteConfig,
  defineConfig({
    test: {
      environment: 'jsdom',
      setupFiles: ['./src/test/setup.ts'],
      include: ['src/**/*.test.{ts,tsx}'],
      css: false,
      env: { VITE_API_BASE_URL: 'http://api.test/api/v1' },
    },
  }),
);
