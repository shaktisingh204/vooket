import { create } from 'zustand';
import { repositories } from '@/shared/repositories';

const STOPPED_KEY = 'vooket.live_location.stopped_scopes';
const MAX_STOPPED = 30;

function readStopped(): string[] {
  try {
    const parsed = JSON.parse(window.localStorage.getItem(STOPPED_KEY) ?? '[]');
    return Array.isArray(parsed) ? parsed.filter((s): s is string => typeof s === 'string') : [];
  } catch {
    return [];
  }
}

function writeStopped(scopes: string[]): void {
  try {
    window.localStorage.setItem(STOPPED_KEY, JSON.stringify(scopes));
  } catch {
    // Private mode / storage blocked: Stop still holds for this page view.
  }
}

/**
 * Live location sharing consent for the signed-in account, plus the orders /
 * rides on which the customer pressed "Stop".
 *
 *   consent  null = not asked yet (the tracking page shows the consent sheet),
 *            true = allowed, false = "Not now" (remembered on the account; it
 *            can be switched on again under Edit profile → Privacy)
 *   enabled  the server-side CUSTOMER_LIVE_LOCATION_ENABLED switch
 *
 * Nothing is reported to the server unless consent is true.
 */
interface LiveLocationState {
  userId: number | null;
  loaded: boolean;
  consent: boolean | null;
  enabled: boolean;
  stoppedScopes: string[];
  load: (userId: number, force?: boolean) => Promise<void>;
  setConsent: (allow: boolean) => Promise<void>;
  stopScope: (scope: string) => void;
}

let loading: Promise<void> | null = null;

export const useLiveLocationStore = create<LiveLocationState>((set, get) => ({
  userId: null,
  loaded: false,
  consent: null,
  enabled: false,
  stoppedScopes: [],

  load: async (userId, force = false) => {
    if (!force && get().userId === userId && get().loaded) return;
    if (loading && !force) return loading;

    loading = (async () => {
      const stoppedScopes = readStopped();
      try {
        const result = await repositories.user.getLocationConsent();
        set({
          userId,
          loaded: true,
          consent: typeof result?.consent === 'boolean' ? result.consent : null,
          enabled: result?.enabled !== false,
          stoppedScopes,
        });
      } catch {
        // Unknown consent: never prompt and never share.
        set({ userId, loaded: true, consent: null, enabled: false, stoppedScopes });
      }
    })().finally(() => {
      loading = null;
    });

    return loading;
  },

  setConsent: async (allow) => {
    const previous = get().consent;
    set({ consent: allow });
    try {
      const result = await repositories.user.updateLocationConsent(allow);
      if (typeof result?.consent === 'boolean') set({ consent: result.consent });
    } catch (error) {
      set({ consent: previous });
      throw error;
    }
  },

  stopScope: (scope) => {
    const next = [scope, ...get().stoppedScopes.filter((s) => s !== scope)].slice(0, MAX_STOPPED);
    set({ stoppedScopes: next });
    writeStopped(next);
    repositories.user.stopLocationSharing().catch(() => undefined);
  },
}));
