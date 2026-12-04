/**
 * Day / night mode: the appearance setting, the dark palette's contrast, and
 * that themed style sheets follow the scheme without touching light mode.
 */
import { StyleSheet } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import {
  __resetAppearanceForTests,
  adaptColor,
  APPEARANCE_STORAGE_KEY,
  colors,
  contrastRatio,
  darkTokens,
  getAppearancePreference,
  getColorScheme,
  hydrateAppearance,
  lightTokens,
  mapThemeProps,
  parseColor,
  setAppearancePreference,
  themedStyles,
} from '../src/shared/theme';
import SettingsScreen from '../src/features/profile/pages/settings';
import { ServiceabilityNotice } from '../src/shared/components/ServiceabilityNotice';
import type { Serviceability } from '../src/shared/types/api';
import { renderScreen } from './support/render';

// eslint-disable-next-line @typescript-eslint/no-require-imports
const { mockApi } = require('./support/mockApi');

const flatPalette = (): [string, string][] => {
  const out: [string, string][] = [];
  const walk = (node: unknown, prefix: string) => {
    for (const [k, v] of Object.entries(node as Record<string, unknown>)) {
      if (typeof v === 'string') out.push([prefix + k, v]);
      else if (v && typeof v === 'object') walk(v, `${prefix}${k}.`);
    }
  };
  walk(colors, '');
  return out;
};

afterEach(async () => {
  __resetAppearanceForTests('system', 'light');
  await AsyncStorage.clear();
});

describe('dark palette contrast (WCAG AA)', () => {
  it('every dark text token clears 4.5:1 on canvas, surface, alt and raised', () => {
    const backgrounds = [
      darkTokens.background,
      darkTokens.surface,
      darkTokens.surfaceAlt,
      darkTokens.surfaceRaised,
    ];
    for (const token of [darkTokens.text, darkTokens.muted, darkTokens.subtle, darkTokens.brand]) {
      for (const bg of backgrounds) {
        expect(contrastRatio(token, bg)).toBeGreaterThanOrEqual(4.5);
      }
    }
    expect(contrastRatio(darkTokens.onBrand, colors.brand[600])).toBeGreaterThanOrEqual(4.5);
    expect(contrastRatio(lightTokens.text, lightTokens.surface)).toBeGreaterThanOrEqual(4.5);
  });

  it('dark strong border clears 3:1 against canvas (WCAG 1.4.11)', () => {
    expect(contrastRatio(darkTokens.borderStrong, darkTokens.background)).toBeGreaterThanOrEqual(3);
  });

  it('any palette colour that is readable text in light mode stays readable in dark mode', () => {
    const failures: string[] = [];
    for (const [name, value] of flatPalette()) {
      if (contrastRatio(value, '#ffffff') < 4.5) continue; // not a text colour on white
      const dark = adaptColor(value, 'text', 'dark');
      const ratio = contrastRatio(dark, darkTokens.surface);
      if (ratio < 4.5) failures.push(`${name} ${value} -> ${dark} (${ratio.toFixed(2)})`);
    }
    expect(failures).toEqual([]);
  });

  it('white text on an adapted fill reads at least as well as it did in light mode', () => {
    for (const fill of [colors.food[600], colors.brand[600], colors.zGreen, colors.ink[900], colors.grocery[500], colors.warning]) {
      const dark = adaptColor(fill, 'background', 'dark');
      expect(contrastRatio('#ffffff', dark)).toBeGreaterThanOrEqual(Math.min(4.5, contrastRatio('#ffffff', fill)));
    }
  });
});

describe('dark adapter', () => {
  it('is the identity in light mode', () => {
    for (const [, value] of flatPalette()) {
      expect(adaptColor(value, 'background', 'light')).toBe(value);
      expect(adaptColor(value, 'text', 'light')).toBe(value);
    }
  });

  it('maps surfaces, canvas, hairlines and ink by role', () => {
    expect(adaptColor('#fff', 'background', 'dark')).toBe(darkTokens.surface);
    expect(adaptColor(colors.ink[50], 'background', 'dark')).toBe(darkTokens.background);
    expect(adaptColor(colors.ink[100], 'border', 'dark')).toBe(darkTokens.border);
    expect(contrastRatio(adaptColor(colors.ink[900], 'text', 'dark'), darkTokens.surface)).toBeGreaterThan(12);
    // Brand red fill is darkened for AA on small white text (4.47:1 -> ≥5:1).
    const darkenedBrand = adaptColor(colors.food[600], 'background', 'dark');
    expect(darkenedBrand).not.toBe(colors.food[600]);
    expect(contrastRatio('#ffffff', darkenedBrand)).toBeGreaterThanOrEqual(5);
    // Photo scrims are kept.
    expect(adaptColor('rgba(0,0,0,0.45)', 'background', 'dark')).toBe('rgba(0,0,0,0.45)');
    // Pastel tints become deep tints of the same hue (still reddish).
    const soft = parseColor(adaptColor(colors.zRedSoft, 'background', 'dark'))!;
    expect(soft.r).toBeGreaterThan(soft.g);
    expect(contrastRatio(adaptColor(colors.zRedSoft, 'background', 'dark'), '#000')).toBeLessThan(2);
  });

  it('is idempotent, so a colour that is adapted twice does not flip back', () => {
    const once = adaptColor(colors.ink[900], 'text', 'dark');
    expect(adaptColor(once, 'text', 'dark')).toBe(once);
    const surface = adaptColor('#ffffff', 'background', 'dark');
    expect(adaptColor(surface, 'background', 'dark')).toBe(surface);
  });

  it('themedStyles serves the light sheet unchanged and a dark one when the scheme flips', () => {
    const styles = themedStyles({
      card: { backgroundColor: '#fff', borderColor: colors.ink[100], borderWidth: 1 },
      title: { color: colors.ink[900], fontSize: 16 },
      cta: { backgroundColor: colors.food[600], color: '#fff' },
    });
    expect(StyleSheet.flatten(styles.card)).toEqual({ backgroundColor: '#fff', borderColor: colors.ink[100], borderWidth: 1 });

    __resetAppearanceForTests('dark');
    expect(StyleSheet.flatten(styles.card).backgroundColor).toBe(darkTokens.surface);
    expect(StyleSheet.flatten(styles.card).borderWidth).toBe(1);
    expect(StyleSheet.flatten(styles.title).fontSize).toBe(16);
    // Brand red is darkened for AA; white text is kept.
    const cta = StyleSheet.flatten(styles.cta);
    expect(cta.color).toBe('#fff');
    expect(cta.backgroundColor).not.toBe(colors.food[600]);
    expect(contrastRatio('#ffffff', cta.backgroundColor as string)).toBeGreaterThanOrEqual(5);

    __resetAppearanceForTests('light');
    expect(StyleSheet.flatten(styles.title).color).toBe(colors.ink[900]);
  });

  it('gives maps a dark style only in dark mode', () => {
    expect(mapThemeProps('light')).toEqual({});
    expect(mapThemeProps('dark').userInterfaceStyle).toBe('dark');
    expect(mapThemeProps('dark').customMapStyle?.length).toBeGreaterThan(5);
  });
});

describe('Appearance setting', () => {
  it('defaults to the device setting and persists Light / Dark on this device', async () => {
    mockApi({ 'GET /app-config': {} });
    renderScreen(<SettingsScreen />);

    expect(screen.getByText('Appearance')).toBeOnTheScreen();
    expect(screen.getByTestId('appearance-system').props.accessibilityState).toMatchObject({ selected: true });

    fireEvent.press(screen.getByText('Dark'));
    expect(getColorScheme()).toBe('dark');
    await waitFor(async () => expect(await AsyncStorage.getItem(APPEARANCE_STORAGE_KEY)).toBe('dark'));

    fireEvent.press(screen.getByText('Light'));
    expect(getColorScheme()).toBe('light');
    await waitFor(async () => expect(await AsyncStorage.getItem(APPEARANCE_STORAGE_KEY)).toBe('light'));

    fireEvent.press(screen.getByText('Use device setting'));
    expect(getAppearancePreference()).toBe('system');
  });

  it('restores the stored choice on launch', async () => {
    await AsyncStorage.setItem(APPEARANCE_STORAGE_KEY, 'dark');
    __resetAppearanceForTests('system', 'light');
    await hydrateAppearance();
    expect(getAppearancePreference()).toBe('dark');
    expect(getColorScheme()).toBe('dark');
  });

  it('ignores a corrupt stored value', async () => {
    await AsyncStorage.setItem(APPEARANCE_STORAGE_KEY, 'sepia');
    __resetAppearanceForTests('system', 'light');
    await hydrateAppearance();
    expect(getAppearancePreference()).toBe('system');
  });
});

describe('round-4 screens in dark mode', () => {
  it('the unserved-area vote screen renders with readable dark text', async () => {
    __resetAppearanceForTests('dark');
    mockApi({
      'GET /app-config': {},
      'GET /service-areas/zones': { zones: [], version: 1 },
      'GET /service-area-votes': {
        area: { key: 'pin:751001', label: 'Saheed Nagar (751001)', pincode: '751001', source: 'pincode' },
        votes: 4,
        has_voted: false,
        is_served: false,
      },
    });
    const outside: Serviceability = {
      is_serviceable: false,
      reason: 'OUTSIDE_SERVICE_AREA',
      service: 'food',
      zone_id: null,
      zone_name: null,
      search_radius_km: null,
    };
    renderScreen(<ServiceabilityNotice serviceability={outside} showVote />);

    for (const label of ['Service available', 'Crafted in Odisha', 'Vote now to bring Vooket to your area quickly!']) {
      const text = await screen.findByText(label);
      const color = StyleSheet.flatten(text.props.style).color as string;
      expect(contrastRatio(color, darkTokens.surface)).toBeGreaterThanOrEqual(4.5);
    }
  });
});
