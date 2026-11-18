import { create } from 'zustand';
import { authApi } from '@/api/auth';
import { ApiError } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import { loadRole, loadToken, persistRole, persistToken } from '@/api/token';
import type { AuthUser, JobProfile, PartnerRole, Session } from '@/api/types';

const BLOCKED = new Set(['pending', 'rejected', 'suspended', 'under_review', 'inactive']);

export function isApproved(profile: JobProfile | null): boolean {
  const status = profile?.status?.toLowerCase().replace(/\s+/g, '_');
  return !!status && !BLOCKED.has(status);
}

export function rolesOf(user: AuthUser | null): PartnerRole[] {
  const slugs = user?.roles?.map((r) => r.slug) ?? [];
  const out: PartnerRole[] = [];
  if (slugs.includes('delivery_partner') || user?.user_type === 'delivery_partner') out.push('delivery_partner');
  if (slugs.includes('driver') || user?.user_type === 'driver') out.push('driver');
  return out;
}

export function fetchProfile(role: PartnerRole): Promise<JobProfile> {
  return role === 'driver' ? driverApi.profile() : partnerApi.profile();
}

type LogoutHook = () => Promise<void> | void;
const logoutHooks = new Set<LogoutHook>();
/** Services (location, push, realtime) register teardown here to avoid import cycles. */
export function onLogout(hook: LogoutHook): () => void {
  logoutHooks.add(hook);
  return () => {
    logoutHooks.delete(hook);
  };
}

interface AuthState {
  token: string | null;
  user: AuthUser | null;
  role: PartnerRole | null;
  profile: JobProfile | null;
  initialized: boolean;
  initialize: () => Promise<void>;
  startSession: (session: Session, preferred: PartnerRole) => Promise<PartnerRole>;
  refreshProfile: () => Promise<JobProfile | null>;
  switchRole: () => Promise<void>;
  setOnline: (online: boolean) => void;
  logout: () => Promise<void>;
}

export const useAuthStore = create<AuthState>()((set, get) => ({
  token: null,
  user: null,
  role: null,
  profile: null,
  initialized: false,

  initialize: async () => {
    const [token, storedRole] = await Promise.all([loadToken(), loadRole()]);
    const role = storedRole === 'driver' || storedRole === 'delivery_partner' ? storedRole : null;
    if (!token || !role) {
      set({ initialized: true });
      return;
    }
    try {
      const [profile, user] = await Promise.all([fetchProfile(role), authApi.me().catch(() => null)]);
      set({ token, role, profile, user, initialized: true });
    } catch (err) {
      // Only a rejected token ends the session; offline boots keep it and retry later.
      if (err instanceof ApiError && (err.status === 401 || err.status === 403)) {
        await persistToken(null);
        set({ token: null, role: null, profile: null, user: null, initialized: true });
      } else {
        set({ token, role, profile: null, user: null, initialized: true });
      }
    }
  },

  startSession: async (session, preferred) => {
    const roles = rolesOf(session.user);
    const role = roles.includes(preferred) ? preferred : roles[0];
    if (!role) throw new Error('This account is not registered as a delivery partner or driver.');
    await persistToken(session.token);
    await persistRole(role);
    const profile = await fetchProfile(role);
    set({ token: session.token, user: session.user, role, profile, initialized: true });
    return role;
  },

  refreshProfile: async () => {
    const { role, token } = get();
    if (!role || !token) return null;
    const profile = await fetchProfile(role);
    set({ profile });
    return profile;
  },

  switchRole: async () => {
    const { user, role } = get();
    const roles = rolesOf(user);
    const next = roles.find((r) => r !== role);
    if (!next) return;
    for (const hook of logoutHooks) await Promise.resolve(hook()).catch(() => undefined);
    const profile = await fetchProfile(next);
    await persistRole(next);
    set({ role: next, profile });
  },

  setOnline: (online) => {
    const { profile } = get();
    if (profile) set({ profile: { ...profile, is_online: online } });
  },

  logout: async () => {
    if (loggingOut) return;
    loggingOut = true;
    try {
      await doLogout();
    } finally {
      loggingOut = false;
    }
  },
}));

let loggingOut = false;

async function doLogout(): Promise<void> {
  for (const hook of logoutHooks) await Promise.resolve(hook()).catch(() => undefined);
  await authApi.logout().catch(() => undefined);
  await persistToken(null);
  await persistRole(null);
  useAuthStore.setState({ token: null, user: null, role: null, profile: null, initialized: true });
}
