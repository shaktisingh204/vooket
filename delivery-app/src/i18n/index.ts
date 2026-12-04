/**
 * R4-10: tiny locale layer for the delivery-partner app. Mirrors the module
 * in customer-app-optimized / vendor-app — pulls GET /translations once on
 * sign-in, exposes `t()`, and PATCHes /profile/locale on language change.
 */
import { NativeModules, Platform } from 'react-native';

import { api } from '@/api/client';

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
      const payload = await api<TranslationBag>(`/translations?locale=${encodeURIComponent(locale)}`);
      resources = { ...resources, [locale]: payload ?? {} };
      activeLocale = locale;
      notify();
    } catch {
      // Keep whatever is cached; `t()` falls back to the default string.
    } finally {
      loadInFlight = null;
    }
  })();
  await loadInFlight;
}

export async function initI18n(preferredLocale?: string | null): Promise<void> {
  const target = (SUPPORTED_LOCALES as readonly string[]).includes(preferredLocale ?? '')
    ? ((preferredLocale as Locale) ?? DEFAULT_LOCALE)
    : detectDeviceLocale();
  await loadTranslations(target);
}

export async function setLocale(locale: Locale): Promise<void> {
  await api<null>('/profile/locale', { method: 'PATCH', body: { locale } });
  await loadTranslations(locale);
}

export function getLocale(): Locale {
  return activeLocale;
}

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

export function t(namespace: string, key: string, options: TOptions = {}): string {
  const template = resources[activeLocale]?.[namespace]?.[key] ?? options.defaultValue ?? key;
  if (!options.values) return template;
  return Object.entries(options.values).reduce(
    (out, [k, v]) => out.split(`{${k}}`).join(String(v)),
    template,
  );
}

export function __resetI18nForTests(): void {
  activeLocale = DEFAULT_LOCALE;
  resources = {};
  loadInFlight = null;
  listeners.clear();
}
