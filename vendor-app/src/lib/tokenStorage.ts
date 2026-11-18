import { Platform } from 'react-native';
import * as SecureStore from 'expo-secure-store';

const TOKEN_KEY = 'sv_vendor_token';
let memoryToken: string | null = null;
let loaded = false;

const webStorage = (): Storage | null => {
  try {
    return typeof window !== 'undefined' && window.localStorage ? window.localStorage : null;
  } catch {
    return null;
  }
};

/** Read the bearer token (cached in memory after first read). */
export async function getToken(): Promise<string | null> {
  if (loaded) return memoryToken;
  try {
    memoryToken =
      Platform.OS === 'web' ? webStorage()?.getItem(TOKEN_KEY) ?? null : await SecureStore.getItemAsync(TOKEN_KEY);
  } catch {
    memoryToken = null;
  }
  loaded = true;
  return memoryToken;
}

/** Synchronous read of the in-memory token (null until getToken/setToken ran). */
export function getCachedToken(): string | null {
  return memoryToken;
}

export async function setToken(token: string | null): Promise<void> {
  memoryToken = token;
  loaded = true;
  try {
    if (Platform.OS === 'web') {
      const s = webStorage();
      if (token) s?.setItem(TOKEN_KEY, token);
      else s?.removeItem(TOKEN_KEY);
      return;
    }
    if (token) await SecureStore.setItemAsync(TOKEN_KEY, token);
    else await SecureStore.deleteItemAsync(TOKEN_KEY);
  } catch {
    // Storage failures leave the in-memory token in place for this session.
  }
}
