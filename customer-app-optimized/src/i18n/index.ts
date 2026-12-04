/**
 * R4-10: tiny locale layer for the customer app. On sign-in (or any time the
 * app has an auth token) it pulls GET /translations?locale=… once, keeps the
 * namespaced bag in memory, and exposes a `t()` wrapper that falls back to
 * the English string that was passed as the template default.
 *
 * External i18n engines (i18next/react-i18next) are intentionally not
 * imported here — the backend already returns the resolved bag per locale,
 * so a single resource object is all the apps need. Keeping it in-house also
 * avoids adding a web-only dependency to a React Native bundle.
 */
import { apiClient } from '@/shared/services/client';
import { NativeModules, Platform } from 'react-native';

export const SUPPORTED_LOCALES = ['en', 'hi', 'mr', 'ta', 'gu', 'bn'] as const;
export type Locale = (typeof SUPPORTED_LOCALES)[number];
export const DEFAULT_LOCALE: Locale = 'en';

type TranslationBag = Record<string, Record<string, string>>;

let activeLocale: Locale = DEFAULT_LOCALE;
let resources: Record<string, TranslationBag> = {};
let loadInFlight: Promise<void> | null = null;
type Listener = () => void;
const listeners = new Set<Listener>();

interface NativeSettings {
  AppleLanguages?: readonly string[];
  AppleLocale?: string;
}
interface I18nManagerShim {
  localeIdentifier?: string;
}

/** Best-effort read of the device language without pulling in expo-localization. */
function detectDeviceLocale(): Locale {
  let raw: string | undefined;
  if (Platform.OS === 'ios') {
    const settings = (NativeModules as { SettingsManager?: { settings?: NativeSettings } })
      .SettingsManager?.settings;
    raw = settings?.AppleLanguages?.[0] ?? settings?.AppleLocale;
  } else if (Platform.OS === 'android') {
    raw = (NativeModules as { I18nManager?: I18nManagerShim }).I18nManager?.localeIdentifier;
  }
  const code = (raw ?? '').replace('_', '-').split('-')[0]?.toLowerCase();
  return (SUPPORTED_LOCALES as readonly string[]).includes(code) ? (code as Locale) : DEFAULT_LOCALE;
}

function notify(): void {
  listeners.forEach((l) => {
    try {
      l();
    } catch {
      /* listener error must not break the i18n loop */
    }
  });
}

/**
 * Pull the translation bag for `locale` and keep it under `resources[locale]`.
 * Concurrent calls share one HTTP request.
 */
export async function loadTranslations(locale: Locale): Promise<void> {
  if (resources[locale]) {
    activeLocale = locale;
    notify();
    return;
  }
  if (loadInFlight) {
    await loadInFlight;
    if (resources[locale]) {
      activeLocale = locale;
      notify();
      return;
    }
  }
  loadInFlight = (async () => {
    try {
      const payload = await apiClient.get<TranslationBag>(`/translations?locale=${encodeURIComponent(locale)}`);
      resources = { ...resources, [locale]: payload ?? {} };
      activeLocale = locale;
      notify();
    } catch {
      // Keep the current bag; `t()` will fall back to the default string.
    } finally {
      loadInFlight = null;
    }
  })();
  await loadInFlight;
}

/**
 * Initialise the module from the signed-in user's preferred locale, falling
 * back to the device locale, then English.
 */
export async function initI18n(preferredLocale?: string | null): Promise<void> {
  const target = (SUPPORTED_LOCALES as readonly string[]).includes(preferredLocale ?? '')
    ? ((preferredLocale as Locale) ?? DEFAULT_LOCALE)
    : detectDeviceLocale();
  await loadTranslations(target);
}

/**
 * Persist the user's locale choice server-side, then swap the in-memory bag.
 */
export async function setLocale(locale: Locale): Promise<void> {
  await apiClient.patch<null>('/profile/locale', { locale });
  await loadTranslations(locale);
}

export function getLocale(): Locale {
  return activeLocale;
}

/** React to locale/resource changes. Used by a small `useTranslation()` hook. */
export function subscribe(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

interface TOptions {
  defaultValue?: string;
  values?: Record<string, string | number>;
}

/** `t('notification', 'order.placed', { defaultValue: 'Order placed' })`. */
export function t(namespace: string, key: string, options: TOptions = {}): string {
  const template = resources[activeLocale]?.[namespace]?.[key] ?? options.defaultValue ?? key;
  if (!options.values) return template;
  return Object.entries(options.values).reduce(
    (out, [k, v]) => out.split(`{${k}}`).join(String(v)),
    template,
  );
}

/** Test-only reset. */
export function __resetI18nForTests(): void {
  activeLocale = DEFAULT_LOCALE;
  resources = {};
  loadInFlight = null;
  listeners.clear();
}
