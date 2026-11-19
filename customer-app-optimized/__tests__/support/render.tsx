import type { ReactElement } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, waitFor } from '@testing-library/react-native';

const clients: QueryClient[] = [];

/**
 * Wait for the network to go quiet, unmount,  then drop every cached query: screens set long `gcTime`s
 * (up to 30 min), and an unmounted query would otherwise keep a garbage
 * collection timer alive and stop Jest from exiting.
 */
afterEach(async () => {
  // Let in-flight requests land inside act() so late state updates do not
  // spill into the next test as act() warnings.
  await waitFor(() => {
    if (clients.some((client) => client.isFetching() > 0 || client.isMutating() > 0)) throw new Error('busy');
  });
  cleanup();
  clients.splice(0).forEach((client) => client.clear());
});

/**
 * Render a screen inside the providers the root layout normally supplies.
 * A fresh QueryClient per test keeps cached responses from leaking between
 * tests, and retries are off so a failing mock surfaces immediately.
 */
export function renderScreen(ui: ReactElement) {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity }, mutations: { retry: false, gcTime: Infinity } },
  });
  clients.push(client);
  return { client, ...render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>) };
}
