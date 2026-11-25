import { create } from 'zustand';
import type { User } from '@/shared/types/catalog';
import { IS_MOCK } from '@/shared/config/dataSource';
import { onUnauthorized } from '@/shared/services/client';
import { auth, user } from '@/shared/repositories';
import { loadToken, persistToken } from '@/shared/services/token';
import { resetQueryCache } from '@/shared/query/queryClient';
import { forgetPushRegistration, unregisterPushNotifications } from '@/shared/services/push';
import { disconnectReverb } from '@/shared/services/reverb';

const MOCK_USER: User = {
  id: 1,
  name: 'Aarav Sharma',
  email: 'aarav@example.com',
  phone: '9876543210',
  country_code: '+91',
  avatar: null,
  user_type: 'customer',
  referral_code: 'AARAV10',
};

interface AuthState {
  user: User | null;
  isAuthenticated: boolean;
  initialized: boolean;
  otpToken: string | null;
  sendOtp: (phone: string, purpose?: 'login' | 'verify') => Promise<void>;
  loginWithEmail: (email: string, password: string) => Promise<void>;
  loginWithPhone: (phone: string, password: string) => Promise<void>;
  loginWithOtp: (phone: string, otp: string) => Promise<void>;
  loginWithGoogle: (credential: string) => Promise<void>;
  register: (payload: RegisterPayload) => Promise<void>;
  forgotPassword: (email: string) => Promise<string>;
  resetPassword: (payload: ResetPasswordPayload) => Promise<void>;
  logout: () => Promise<void>;
  fetchProfile: () => Promise<void>;
  setUser: (user: User) => void;
  initialize: () => Promise<void>;
}

export interface RegisterPayload {
  name: string;
  phone: string;
  email?: string;
  password: string;
  password_confirmation: string;
  country_code?: string;
  /** 6-digit code sent with sendOtp(phone, 'verify'); proves the phone. */
  otp?: string;
  /** Client-only flag, never sent. False when the server says sign-up needs no OTP. */
  otpRequired?: boolean;
  /** Refer & Earn: a friend's referral code (optional). */
  referral_code?: string;
  /** Random id of this install, sent with a referral code for fraud checks. */
  device_id?: string;
}

export interface ResetPasswordPayload {
  token: string;
  email: string;
  password: string;
  password_confirmation: string;
}

const delay = (ms = 500) => new Promise((r) => setTimeout(r, ms));

export const useAuthStore = create<AuthState>((set) => ({
  user: null,
  isAuthenticated: false,
  initialized: false,
  otpToken: null,

  sendOtp: async (phone, purpose = 'login') => {
    if (IS_MOCK) {
      await delay();
      set({ otpToken: 'mock-token' });
      return;
    }
    const data = await auth.sendOtp(phone, purpose);
    set({ otpToken: data.token });
  },

  loginWithEmail: async (email, password) => {
    if (IS_MOCK) {
      await delay();
      await persistToken('mock-token');
      set({ user: MOCK_USER, isAuthenticated: true, initialized: true });
      return;
    }
    const data = await auth.loginWithEmail(email, password);
    await persistToken(data.token);
    resetQueryCache();
    set({ user: data.user, isAuthenticated: true, initialized: true });
  },

  loginWithPhone: async (phone, password) => {
    if (IS_MOCK) {
      await delay();
      await persistToken('mock-token');
      set({ user: MOCK_USER, isAuthenticated: true, initialized: true });
      return;
    }
    const data = await auth.loginWithPhone(phone, password);
    await persistToken(data.token);
    resetQueryCache();
    set({ user: data.user, isAuthenticated: true, initialized: true });
  },

  loginWithOtp: async (phone, otp) => {
    const state = useAuthStore.getState();
    if (IS_MOCK) {
      await delay();
      await persistToken('mock-token');
      set({ user: MOCK_USER, isAuthenticated: true, initialized: true });
      return;
    }
    if (!state.otpToken) {
      throw new Error('Please request an OTP first.');
    }
    const data = await auth.loginWithOtp(phone, otp, state.otpToken);
    await persistToken(data.token);
    resetQueryCache();
    set({ user: data.user, isAuthenticated: true, initialized: true, otpToken: null });
  },

  loginWithGoogle: async (credential) => {
    if (IS_MOCK) {
      await delay();
      await persistToken('mock-token');
      set({ user: MOCK_USER, isAuthenticated: true, initialized: true });
      return;
    }
    const data = await auth.loginWithGoogle(credential);
    await persistToken(data.token);
    resetQueryCache();
    set({ user: data.user, isAuthenticated: true, initialized: true });
  },

  register: async (payload) => {
    if (IS_MOCK) {
      await delay();
      await persistToken('mock-token');
      set({
        user: { ...MOCK_USER, name: payload.name, phone: payload.phone, email: payload.email ?? MOCK_USER.email },
        isAuthenticated: true,
        initialized: true,
      });
      return;
    }
    // `otpRequired: false` comes from the server's public config
    // (otp.registration_required). The server still enforces its own switch,
    // so skipping the OTP here only works when the server allows it.
    const { otpRequired = true, ...fields } = payload;
    const otpToken = useAuthStore.getState().otpToken;
    let body: Omit<RegisterPayload, 'otpRequired'> & { otp_token?: string } = fields;
    if (otpRequired || fields.otp) {
      if (!otpToken || !fields.otp) {
        throw new Error('Please verify your phone number with the OTP first.');
      }
      body = { ...fields, otp_token: otpToken };
    } else {
      delete body.otp;
    }
    const data = await auth.register(body);
    await persistToken(data.token);
    resetQueryCache();
    set({ user: data.user, isAuthenticated: true, initialized: true, otpToken: null });
  },

  forgotPassword: async (email) => {
    if (IS_MOCK) {
      await delay();
      return 'If an account exists for this email and uses a password, a password reset link has been sent. Please check your inbox.';
    }
    const { message } = await auth.forgotPassword(email);
    return message;
  },

  resetPassword: async (payload) => {
    if (IS_MOCK) {
      await delay();
      return;
    }
    await auth.resetPassword(payload);
  },

  logout: async () => {
    disconnectReverb();
    if (!IS_MOCK) {
      // Revoke the push token while the session is still authorised.
      await unregisterPushNotifications();
      try {
        await auth.logout();
      } catch {
        // ignore
      }
    }
    await persistToken(null);
    resetQueryCache();
    set({ user: null, isAuthenticated: false, initialized: true });
  },

  fetchProfile: async () => {
    if (IS_MOCK) {
      await delay();
      set({ user: MOCK_USER, isAuthenticated: true, initialized: true });
      return;
    }
    const profile = await user.getProfile();
    set({ user: profile, isAuthenticated: true, initialized: true });
  },

  setUser: (user) => set({ user, isAuthenticated: true }),

  initialize: async () => {
    if (IS_MOCK) {
      set({ initialized: true });
      return;
    }
    const token = await loadToken();
    if (!token) {
      set({ initialized: true });
      return;
    }
    try {
      const profile = await user.getProfile();
      set({ user: profile, isAuthenticated: true, initialized: true });
    } catch {
      await persistToken(null);
      resetQueryCache();
      set({ user: null, isAuthenticated: false, initialized: true });
    }
  },
}));

onUnauthorized(() => {
  // A guest cart request can 401 legitimately; only clear when an authenticated
  // session is actually being ended.
  if (!useAuthStore.getState().isAuthenticated) return;
  // The session is gone: drop the local push registration (the server stops
  // delivering to it because the push token is bound to the ended session).
  forgetPushRegistration();
  resetQueryCache();
  useAuthStore.setState({ user: null, isAuthenticated: false, initialized: true });
});