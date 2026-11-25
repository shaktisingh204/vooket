/**
 * Day / night appearance for the customer web app.
 *
 * The customer picks Light, Dark or "Use device setting" (the default) on the
 * Profile screen. The choice is stored in this browser only (localStorage).
 * The resolved scheme is written to `<html data-theme="light|dark">`; the dark
 * palette in `shared/styles/dark.css` keys off that attribute, so every screen
 * follows without per-component changes. `index.html` applies the stored
 * choice before the first paint so a dark-mode visitor never sees a flash.
 */
import { useSyncExternalStore } from 'react';

export type AppearancePreference = 'light' | 'dark' | 'system';
export type ColorScheme = 'light' | 'dark';

/** Keep in sync with the inline boot script in index.html. */
export const APPEARANCE_STORAGE_KEY = 'vooket.appearance';

export const APPEARANCE_OPTIONS: { value: AppearancePreference; label: string }[] = [
  { value: 'light', label: 'Light' },
  { value: 'dark', label: 'Dark' },
  { value: 'system', label: 'Use device setting' },
];

const listeners = new Set<() => void>();

function isPreference(value: unknown): value is AppearancePreference {
  return value === 'light' || value === 'dark' || value === 'system';
}

function readStored(): AppearancePreference {
  try {
    const stored = window.localStorage.getItem(APPEARANCE_STORAGE_KEY);
    return isPreference(stored) ? stored : 'system';
  } catch {
    return 'system';
  }
}

function mediaQuery(): MediaQueryList | null {
  try {
    return typeof window !== 'undefined' && typeof window.matchMedia === 'function'
      ? window.matchMedia('(prefers-color-scheme: dark)')
      : null;
  } catch {
    return null;
  }
}

let preference: AppearancePreference = typeof window === 'undefined' ? 'system' : readStored();

function systemScheme(): ColorScheme {
  return mediaQuery()?.matches ? 'dark' : 'light';
}

function resolve(pref: AppearancePreference): ColorScheme {
  return pref === 'system' ? systemScheme() : pref;
}

let scheme: ColorScheme = typeof window === 'undefined' ? 'light' : resolve(preference);

function apply() {
  if (typeof document === 'undefined') return;
  const root = document.documentElement;
  root.dataset.theme = scheme;
  root.style.colorScheme = scheme;
  const meta = document.querySelector('meta[name="theme-color"]');
  if (meta) meta.setAttribute('content', scheme === 'dark' ? '#0f1115' : '#ffffff');
}

function emit() {
  listeners.forEach((listener) => listener());
}

function update() {
  const next = resolve(preference);
  const changed = next !== scheme;
  scheme = next;
  apply();
  if (changed) emit();
}

/** Call once at startup: applies the scheme and follows OS changes. */
export function initAppearance() {
  apply();
  const mq = mediaQuery();
  const onChange = () => {
    if (preference === 'system') update();
  };
  if (mq?.addEventListener) mq.addEventListener('change', onChange);
  else mq?.addListener?.(onChange);
}

export function getColorScheme(): ColorScheme {
  return scheme;
}

export function getAppearancePreference(): AppearancePreference {
  return preference;
}

export function setAppearancePreference(next: AppearancePreference) {
  if (!isPreference(next)) return;
  const changed = next !== preference;
  preference = next;
  try {
    window.localStorage.setItem(APPEARANCE_STORAGE_KEY, next);
  } catch {
    /* Private mode: the choice lasts for this visit only. */
  }
  update();
  if (changed) emit();
}

export function subscribeColorScheme(listener: () => void) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function useColorScheme(): ColorScheme {
  return useSyncExternalStore(subscribeColorScheme, getColorScheme, () => 'light' as ColorScheme);
}

export function useAppearancePreference(): AppearancePreference {
  return useSyncExternalStore(subscribeColorScheme, getAppearancePreference, () => 'system' as AppearancePreference);
}
