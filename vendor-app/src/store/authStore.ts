import { create } from 'zustand';
import { ApiError, errorMessage, onUnauthorized } from '@/lib/api';
import { getToken, setToken } from '@/lib/tokenStorage';
import type { VendorUser } from '@/lib/types';
import { authApi } from '@/repositories/vendor';
import { registerForPush, unregisterPush } from '@/lib/push';
import { disconnectRealtime } from '@/lib/realtime';
import { useAlertStore } from '@/store/alertStore';

interface AuthState {
  user: VendorUser | null;
  initialized: boolean;
  isAuthenticated: boolean;
  /**
   * Set when the stored session could not be checked at startup (offline,
   * 5xx). The token is kept; the app shows a retry screen, not the login.
   */
  bootError: string | null;
  initialize: () => Promise<void>;
  loginEmail: (email: string, password: string) => Promise<void>;
  loginOtp: (phone: string, otp: string, otpToken: string) => Promise<void>;
  refreshProfile: () => Promise<void>;
  logout: () => Promise<void>;
  /** Local-only sign out (session already invalid server side). */
  clear: () => void;
}

/** A vendor-app session must resolve to a vendor (owner or dark-store staff). */
async function adoptToken(token: string): Promise<VendorUser> {
  await setToken(token);
  try {
    const user = await authApi.me();
    if (!user?.vendor) throw new Error('This account is not linked to a store.');
    return user;
  } catch (e) {
    await setToken(null);
    throw e;
  }
}

export const useAuthStore = create<AuthState>((set, get) => ({
  user: null,
  initialized: false,
  isAuthenticated: false,
  bootError: null,

  initialize: async () => {
    onUnauthorized(() => get().clear());
    const token = await getToken();
    if (!token) {
      set({ initialized: true });
      return;
    }
    let user: VendorUser | null;
    try {
      user = await authApi.me();
    } catch (e) {
      // Only a rejected session ends it. Offline boots and server errors keep
      // the token so the tablet resumes (and keeps ringing) once reachable.
      if (e instanceof ApiError && (e.status === 401 || e.status === 403)) {
        await setToken(null);
        set({ user: null, isAuthenticated: false, bootError: null, initialized: true });
      } else {
        set({ user: null, isAuthenticated: false, bootError: errorMessage(e), initialized: true });
      }
      return;
    }
    if (!user?.vendor) {
      await setToken(null);
      set({ user: null, isAuthenticated: false, bootError: null, initialized: true });
      return;
    }
    set({ user, isAuthenticated: true, bootError: null, initialized: true });
    registerForPush().catch(() => undefined);
  },

  loginEmail: async (email, password) => {
    const res = await authApi.loginEmail(email.trim(), password);
    const user = await adoptToken(res.token);
    set({ user, isAuthenticated: true, bootError: null });
    registerForPush().catch(() => undefined);
  },

  loginOtp: async (phone, otp, otpToken) => {
    const res = await authApi.verifyOtp(phone, otp, otpToken);
    const user = await adoptToken(res.token);
    set({ user, isAuthenticated: true, bootError: null });
    registerForPush().catch(() => undefined);
  },

  refreshProfile: async () => {
    try {
      const user = await authApi.me();
      if (user?.vendor) set({ user });
    } catch {
      // keep the cached profile; the 401 path signs out on its own
    }
  },

  logout: async () => {
    await unregisterPush().catch(() => undefined);
    try {
      await authApi.logout();
    } catch {
      // ignore network failures on logout
    }
    get().clear();
  },

  clear: () => {
    disconnectRealtime();
    // Stop a ringing new-order alert and drop alerts that belong to this session.
    useAlertStore.getState().dismiss();
    useAlertStore.getState().setRealtime(false);
    setToken(null).catch(() => undefined);
    set({ user: null, isAuthenticated: false, bootError: null });
  },
}));

/** Role helpers shared by screens. */
export const isDarkStoreStaff = (user: VendorUser | null): boolean =>
  !!user &&
  (user.is_vendor_staff === true ||
    user.is_dark_store_staff === true ||
    user.user_type === 'dark_store_staff' ||
    (user.roles ?? []).some((r) => r.slug === 'dark_store_staff'));

/** Grocery-style flow (picking → packing → ready) for grocery vendors, dark stores and their staff. */
export const usesPickPackFlow = (user: VendorUser | null): boolean =>
  !!user && (user.vendor?.vendor_type === 'grocery' || !!user.vendor?.is_dark_store || isDarkStoreStaff(user));
