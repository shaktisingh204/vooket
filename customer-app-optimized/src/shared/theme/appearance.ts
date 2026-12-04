/**
 * Day / night appearance.
 *
 * The customer picks Light, Dark or "Use device setting" (the default) in
 * Settings. The choice is stored on this device only (AsyncStorage), never on
 * the account, so a phone and a laptop can differ.
 *
 * The resolved scheme lives in a tiny module-level store rather than React
 * state because the app's style sheets are module-level objects: a themed
 * sheet (`themedStyles`) reads `getColorScheme()` when a style is looked up
 * during render, so the scheme has to be readable outside React.
 */
import { useSyncExternalStore } from 'react';
import { Appearance } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';

export type AppearancePreference = 'light' | 'dark' | 'system';
export type ColorScheme = 'light' | 'dark';

export const APPEARANCE_STORAGE_KEY = 'settings.appearance';

export const APPEARANCE_OPTIONS: { value: AppearancePreference; label: string }[] = [
  { value: 'light', label: 'Light' },
  { value: 'dark', label: 'Dark' },
  { value: 'system', label: 'Use device setting' },
];

let preference: AppearancePreference = 'system';
let scheme: ColorScheme = readSystemScheme();
let hydrated = false;
const listeners = new Set<() => void>();

function readSystemScheme(): ColorScheme {
  try {
    return Appearance.getColorScheme() === 'dark' ? 'dark' : 'light';
  } catch {
    return 'light';
  }
}

function isPreference(value: unknown): value is AppearancePreference {
  return value === 'light' || value === 'dark' || value === 'system';
}

function emit() {
  listeners.forEach((listener) => listener());
}

/**
 * Tell native UI (Switch, alerts, keyboard, date pickers) which scheme to use.
 * `null` hands control back to the OS for "Use device setting".
 */
function applyNativeOverride(pref: AppearancePreference) {
  try {
    if (typeof Appearance.setColorScheme === 'function') {
      Appearance.setColorScheme(pref === 'system' ? null : pref);
    }
  } catch {
    /* Older OS versions ignore the override; the app palette still follows. */
  }
}

function resolve() {
  const next: ColorScheme = preference === 'system' ? readSystemScheme() : preference;
  if (next !== scheme) {
    scheme = next;
    emit();
  }
}

try {
  Appearance.addChangeListener(() => {
    if (preference === 'system') resolve();
  });
} catch {
  /* Test environments without a native Appearance module. */
}

export function getColorScheme(): ColorScheme {
  return scheme;
}

/**
 * Synchronous device-scheme read for the boot splash: lets `app/_layout.tsx`
 * paint the right background before `hydrateAppearance()` resolves (no cream
 * flash on a dark phone). Reflects only the OS setting, not a stored
 * preference.
 */
export function readInitialScheme(): ColorScheme {
  return readSystemScheme();
}

export function getAppearancePreference(): AppearancePreference {
  return preference;
}

export function isAppearanceHydrated(): boolean {
  return hydrated;
}

export function subscribeColorScheme(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** Change the preference, persist it on this device and re-theme the app. */
export function setAppearancePreference(next: AppearancePreference): void {
  if (!isPreference(next)) return;
  const changed = next !== preference;
  preference = next;
  applyNativeOverride(next);
  AsyncStorage.setItem(APPEARANCE_STORAGE_KEY, next).catch(() => undefined);
  resolve();
  // The preference can change without the scheme changing (e.g. "Dark" ->
  // "Use device setting" on a dark phone); the Settings radio still updates.
  if (changed) emit();
}

/** Load the stored preference. Resolves once; later calls are no-ops. */
export async function hydrateAppearance(): Promise<void> {
  if (hydrated) return;
  try {
    const stored = await AsyncStorage.getItem(APPEARANCE_STORAGE_KEY);
    if (isPreference(stored)) preference = stored;
  } catch {
    /* Fall back to the device setting. */
  }
  hydrated = true;
  applyNativeOverride(preference);
  resolve();
  emit();
}

/** The resolved scheme ('light' | 'dark'); re-renders when it changes. */
export function useColorScheme(): ColorScheme {
  return useSyncExternalStore(subscribeColorScheme, getColorScheme, getColorScheme);
}

/** The stored preference ('light' | 'dark' | 'system'). */
export function useAppearancePreference(): AppearancePreference {
  return useSyncExternalStore(subscribeColorScheme, getAppearancePreference, getAppearancePreference);
}

/** Test-only: reset the store between cases. */
export function __resetAppearanceForTests(pref: AppearancePreference = 'system', forced?: ColorScheme) {
  preference = pref;
  hydrated = false;
  scheme = forced ?? (pref === 'system' ? readSystemScheme() : pref);
  emit();
}
