import { describe, expect, it, beforeEach } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useAuthStore } from '@/store/authStore';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, signOut, superAdmin } from '@/test/render';
import { dashboard, liveSnapshot, page } from '@/test/fixtures';

describe('Admin login', () => {
  beforeEach(() => signOut());

  it('redirects a signed-out visitor from a protected page to the login form', async () => {
    mockApi({});
    renderApp('/orders');

    expect(await screen.findByRole('heading', { name: 'Vooket Admin' })).toBeInTheDocument();
    expect(screen.getByLabelText(/Email/)).toBeInTheDocument();
    expect(screen.getByLabelText(/Password/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Sign in' })).toBeEnabled();
  });

  it('signs in, loads the admin profile and opens the dashboard', async () => {
    const api = mockApi({
      'POST /auth/login/email': { token: 'admin-token', user: { id: 1, name: 'Platform Admin', email: 'admin@vooket.test' } },
      'GET /admin/me': superAdmin,
      'GET /admin/dashboard': dashboard,
      'GET /admin/dashboard/live': liveSnapshot,
      'GET /admin/orders': page([]),
    });
    renderApp('/login');

    await userEvent.type(screen.getByLabelText(/Email/), 'admin@vooket.test');
    await userEvent.type(screen.getByLabelText(/Password/), 'secret123');
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    expect(await screen.findByRole('heading', { name: 'Dashboard' })).toBeInTheDocument();
    expect(useAuthStore.getState().isAuthenticated).toBe(true);
    expect(window.localStorage.getItem('sa-token')).toBe('admin-token');
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/auth/login/email', body: { email: 'admin@vooket.test', password: 'secret123' } }),
    );
  });

  it('shows the API error and stays signed out on bad credentials', async () => {
    mockApi({
      'POST /auth/login/email': respond(422, { success: false, message: 'These credentials do not match our records.' }),
    });
    renderApp('/login');

    await userEvent.type(screen.getByLabelText(/Email/), 'admin@vooket.test');
    await userEvent.type(screen.getByLabelText(/Password/), 'wrong');
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    expect(await screen.findByText('These credentials do not match our records.')).toBeInTheDocument();
    expect(useAuthStore.getState().isAuthenticated).toBe(false);
    expect(window.localStorage.getItem('sa-token')).toBeNull();
  });

  it('refuses a token whose profile cannot be loaded (non-admin account)', async () => {
    mockApi({
      'POST /auth/login/email': { token: 'customer-token', user: { id: 9, name: 'Customer', email: 'c@example.com' } },
      'GET /admin/me': respond(403, { success: false, message: 'This action is unauthorized.' }),
    });
    renderApp('/login');

    await userEvent.type(screen.getByLabelText(/Email/), 'c@example.com');
    await userEvent.type(screen.getByLabelText(/Password/), 'secret123');
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    expect(await screen.findByText('This action is unauthorized.')).toBeInTheDocument();
    await waitFor(() => expect(useAuthStore.getState().isAuthenticated).toBe(false));
    expect(window.localStorage.getItem('sa-token')).toBeNull();
  });
});
