import { create } from 'zustand';
import { authApi } from '@/api/auth';
import { ApiError } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import {
  loadProfileSnapshot,
  loadRole,
  loadToken,
  persistProfileSnapshot,
  persistRole,
  persistToken,
} from '@/api/token';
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

/** Keep a minimal copy of the last known profile for offline boots. */
function rememberProfile(role: PartnerRole, profile: JobProfile | null): void {
  if (!profile) return;
  const p = profile as JobProfile & { service_type?: string | null };
  void persistProfileSnapshot({
    role,
    profile: { id: p.id, user_id: p.user_id, status: p.status ?? null, is_online: p.is_online ?? null, service_type: p.service_type ?? null },
  });
}

function isAuthRejection(err: unknown): boolean {
  return err instanceof ApiError && (err.status === 401 || err.status === 403);
}

let profileRetryTimer: ReturnType<typeof setTimeout> | null = null;

function cancelProfileRetry(): void {
  if (profileRetryTimer) clearTimeout(profileRetryTimer);
  profileRetryTimer = null;
}

/** Offline boot: keep retrying the profile in the background until it loads. */
function scheduleProfileRetry(attempt = 0): void {
  cancelProfileRetry();
  const delay = Math.min(5000 * 2 ** attempt, 60000);
  profileRetryTimer = setTimeout(() => {
    profileRetryTimer = null;
    const { token, role, user } = useAuthStore.getState();
    if (!token || !role) return;
    fetchProfile(role)
      .then(async (profile) => {
        if (useAuthStore.getState().role !== role) return;
        const me = user ?? (await authApi.me().catch(() => null));
        rememberProfile(role, profile);
        useAuthStore.setState({ profile, user: me, profileStale: false });
      })
      .catch((err) => {
        // A rejected token is handled by the API client (refresh, then logout).
        if (!isAuthRejection(err)) scheduleProfileRetry(attempt + 1);
      });
  }, delay);
}

/** Take the outgoing role offline on the server (idempotent set, never a toggle). */
function setOffline(role: PartnerRole): Promise<unknown> {
  return role === 'driver' ? driverApi.setAvailability(false) : partnerApi.setAvailability(false);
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
  /** True while `profile` is the cached snapshot from an offline boot. */
  profileStale: boolean;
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
  profileStale: false,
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
      rememberProfile(role, profile);
      set({ token, role, profile, user, profileStale: false, initialized: true });
    } catch (err) {
      // Only a rejected token ends the session; offline boots keep it and retry later.
      if (isAuthRejection(err)) {
        await persistToken(null);
        await persistProfileSnapshot(null);
        set({ token: null, role: null, profile: null, user: null, initialized: true });
      } else {
        // Use the last known profile so an approved partner still reaches
        // Home (active job, OTP) instead of a "Pending" status screen.
        const snapshot = await loadProfileSnapshot();
        const cached = snapshot?.role === role ? (snapshot.profile as JobProfile) : null;
        set({ token, role, profile: cached, user: null, profileStale: true, initialized: true });
        scheduleProfileRetry();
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
    rememberProfile(role, profile);
    set({ token: session.token, user: session.user, role, profile, profileStale: false, initialized: true });
    return role;
  },

  refreshProfile: async () => {
    const { role, token } = get();
    if (!role || !token) return null;
    const profile = await fetchProfile(role);
    rememberProfile(role, profile);
    cancelProfileRetry();
    set({ profile, profileStale: false });
    return profile;
  },

  switchRole: async () => {
    const { user, role, profile: current } = get();
    const roles = rolesOf(user);
    const next = roles.find((r) => r !== role);
    if (!next) return;
    // The app stops serving this role: take it offline on the server first so
    // it is not offered work it can no longer answer. Throws (and aborts the
    // switch) e.g. when a ride is still active.
    if (role && current?.is_online) await setOffline(role);
    for (const hook of logoutHooks) await Promise.resolve(hook()).catch(() => undefined);
    cancelProfileRetry();
    const profile = await fetchProfile(next);
    await persistRole(next);
    rememberProfile(next, profile);
    set({ role: next, profile, profileStale: false });
  },

  setOnline: (online) => {
    const { profile, role } = get();
    if (profile) {
      const updated = { ...profile, is_online: online };
      if (role) rememberProfile(role, updated);
      set({ profile: updated });
    }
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
  cancelProfileRetry();
  for (const hook of logoutHooks) await Promise.resolve(hook()).catch(() => undefined);
  // The server takes the driver / partner profile offline on logout.
  await authApi.logout().catch(() => undefined);
  await persistToken(null);
  await persistRole(null);
  await persistProfileSnapshot(null);
  useAuthStore.setState({ token: null, user: null, role: null, profile: null, profileStale: false, initialized: true });
}
