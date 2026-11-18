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
