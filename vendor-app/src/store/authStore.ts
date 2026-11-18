import { create } from 'zustand';
import { onUnauthorized } from '@/lib/api';
import { getToken, setToken } from '@/lib/tokenStorage';
import type { VendorUser } from '@/lib/types';
import { authApi } from '@/repositories/vendor';
import { registerForPush, unregisterPush } from '@/lib/push';
import { disconnectRealtime } from '@/lib/realtime';

interface AuthState {
  user: VendorUser | null;
  initialized: boolean;
  isAuthenticated: boolean;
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

  initialize: async () => {
    onUnauthorized(() => get().clear());
    const token = await getToken();
    if (!token) {
      set({ initialized: true });
      return;
    }
    try {
      const user = await authApi.me();
      if (!user?.vendor) throw new Error('no vendor');
      set({ user, isAuthenticated: true, initialized: true });
      registerForPush().catch(() => undefined);
    } catch {
      await setToken(null);
      set({ user: null, isAuthenticated: false, initialized: true });
    }
  },

  loginEmail: async (email, password) => {
    const res = await authApi.loginEmail(email.trim(), password);
    const user = await adoptToken(res.token);
    set({ user, isAuthenticated: true });
    registerForPush().catch(() => undefined);
  },

  loginOtp: async (phone, otp, otpToken) => {
    const res = await authApi.verifyOtp(phone, otp, otpToken);
    const user = await adoptToken(res.token);
    set({ user, isAuthenticated: true });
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
    setToken(null).catch(() => undefined);
    set({ user: null, isAuthenticated: false });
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
