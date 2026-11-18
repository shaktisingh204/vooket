import * as SecureStore from 'expo-secure-store';

const TOKEN_KEY = 'sbp-token';
const ROLE_KEY = 'sbp-role';

/**
 * Bearer token lives in the OS keychain/keystore (expo-secure-store) and is
 * mirrored in memory so the request layer and the background location task can
 * read it synchronously after the first load.
 */
let cachedToken: string | null = null;

export async function loadToken(): Promise<string | null> {
  try {
    cachedToken = await SecureStore.getItemAsync(TOKEN_KEY);
  } catch {
    cachedToken = null;
  }
  return cachedToken;
}

export function getCachedToken(): string | null {
  return cachedToken;
}

export async function persistToken(token: string | null): Promise<void> {
  cachedToken = token;
  try {
    if (token) await SecureStore.setItemAsync(TOKEN_KEY, token);
    else await SecureStore.deleteItemAsync(TOKEN_KEY);
  } catch {
    // keychain unavailable — keep the in-memory value
  }
}

export async function loadRole(): Promise<string | null> {
  try {
    return await SecureStore.getItemAsync(ROLE_KEY);
  } catch {
    return null;
  }
}

export async function persistRole(role: string | null): Promise<void> {
  try {
    if (role) await SecureStore.setItemAsync(ROLE_KEY, role);
    else await SecureStore.deleteItemAsync(ROLE_KEY);
  } catch {
    // ignore
  }
}

const PROFILE_KEY = 'sbp-profile';

/**
 * Minimal snapshot of the last profile the server returned (no documents,
 * bank or ID numbers), so an offline boot can still route an approved
 * partner to Home instead of the application-status screen.
 */
export interface ProfileSnapshot {
  role: string;
  profile: { id: number; user_id: number; status?: string | null; is_online?: boolean | null; service_type?: string | null };
}

export async function loadProfileSnapshot(): Promise<ProfileSnapshot | null> {
  try {
    const raw = await SecureStore.getItemAsync(PROFILE_KEY);
    return raw ? (JSON.parse(raw) as ProfileSnapshot) : null;
  } catch {
    return null;
  }
}

export async function persistProfileSnapshot(snapshot: ProfileSnapshot | null): Promise<void> {
  try {
    if (snapshot) await SecureStore.setItemAsync(PROFILE_KEY, JSON.stringify(snapshot));
    else await SecureStore.deleteItemAsync(PROFILE_KEY);
  } catch {
    // ignore
  }
}
