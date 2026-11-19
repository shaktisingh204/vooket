import type { ReactElement } from 'react';
import { render } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import App from '@/App';
import { Toaster } from '@/components/ui/toast';
import { useAuthStore } from '@/store/authStore';
import type { AdminUser } from '@/typings/models';

export const superAdmin = {
  id: 1,
  name: 'Platform Admin',
  email: 'admin@vooket.test',
  roles: [{ id: 1, name: 'Super Admin', slug: 'super_admin' }],
  is_super_admin: true,
  is_active: true,
  phone: null,
} as unknown as AdminUser;

/** Mark the session signed in (as `initialize()` would after `/admin/me`). */
export function signInAs(profile: AdminUser = superAdmin) {
  window.localStorage.setItem('sa-token', 'admin-token');
  useAuthStore.setState({ token: 'admin-token', profile, isAuthenticated: true, initialized: true });
}

export function signOut() {
  useAuthStore.setState({ token: null, profile: null, isAuthenticated: false, initialized: true });
}

/** Render the real route tree at `path` with fresh query state. */
export function renderApp(path: string) {
  return renderWith(<App />, path);
}

export function renderWith(ui: ReactElement, path = '/') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return {
    client,
    ...render(
      <QueryClientProvider client={client}>
        <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
          {ui}
          <Toaster />
        </MemoryRouter>
      </QueryClientProvider>,
    ),
  };
}
