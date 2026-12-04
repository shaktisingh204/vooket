/**
 * Dark-mode colour adapter.
 *
 * The app's ~100 style sheets were written against one light palette, with
 * colours expressed as raw palette steps (`colors.ink[900]`, `'#fff'`,
 * `colors.food[50]`). Rather than fork every sheet, each colour is mapped to a
 * dark equivalent by the ROLE it plays, which the style property tells us:
 *
 *   background  white -> surface, warm canvas -> background, light greys ->
 *               raised greys, pastel tints -> deep tints of the same hue, bright
 *               saturated fills (yellows, light greens) -> darkened so light
 *               text on them passes AA. Brand fills (food red, brand blue,
 *               veg green) and photo scrims are kept.
 *   text        dark neutrals -> light neutrals (order preserved: primary text
 *               stays brighter than muted), saturated text is lifted until it
 *               clears 4.5:1 on the dark surface, white text is kept (it sits
 *               on a brand fill or a photo).
 *   border      hairlines -> dark hairlines, white cut-out rings -> surface.
 *
 * In light mode every function here is the identity, so light mode cannot
 * change. `themedStyles` is a drop-in for `StyleSheet.create` that serves the
 * light or dark variant of each style at lookup time.
 */
import { StyleSheet } from 'react-native';
import { getColorScheme, type ColorScheme } from './appearance';
import {
  contrastRatio,
  darkTokens,
  formatColor,
  fromHsl,
  luminance,
  parseColor,
  THEME_TOKENS,
  toHsl,
  type Rgba,
  type ThemeTokens,
} from './palette';

export type ColorRole = 'background' | 'text' | 'border';

const TEXT_PROPS = new Set(['color', 'tintColor', 'textDecorationColor', 'placeholderTextColor']);
const BORDER_PROPS = new Set([
  'borderColor',
  'borderTopColor',
  'borderBottomColor',
  'borderLeftColor',
  'borderRightColor',
  'borderStartColor',
  'borderEndColor',
  'borderBlockColor',
  'borderBlockStartColor',
  'borderBlockEndColor',
  'outlineColor',
]);
const BACKGROUND_PROPS = new Set(['backgroundColor', 'overlayColor']);

export function roleForProp(prop: string): ColorRole | null {
  if (BACKGROUND_PROPS.has(prop)) return 'background';
  if (TEXT_PROPS.has(prop)) return 'text';
  if (BORDER_PROPS.has(prop)) return 'border';
  return null;
}

/** Outputs of the adapter, so adapting an already-dark value is a no-op. */
const produced = new Set<string>();
const cache = new Map<string, string>();

function rgba(c: Rgba, a = c.a): Rgba {
  return { r: c.r, g: c.g, b: c.b, a };
}

function hex(value: string, a: number): Rgba {
  const parsed = parseColor(value) as Rgba;
  return rgba(parsed, a);
}

function isNeutral(c: Rgba): boolean {
  const { s, l } = toHsl(c);
  const chroma = (Math.max(c.r, c.g, c.b) - Math.min(c.r, c.g, c.b)) / 255;
  return s < 0.2 || chroma < 0.04 || (chroma < 0.12 && l < 0.3);
}

/** Lighten (HSL) until the colour clears `ratio` against `against`. */
function liftForContrast(c: Rgba, against: string, ratio: number): Rgba {
  const hsl = toHsl(c);
  let out = c;
  for (let l = hsl.l; l <= 0.92 && contrastRatio(out, against) < ratio; l += 0.02) {
    out = fromHsl({ ...hsl, l }, c.a);
  }
  return out;
}

/** Darken (HSL) until luminance is at or below `target`. */
function darkenToLuminance(c: Rgba, target: number): Rgba {
  const hsl = toHsl(c);
  let out = c;
  for (let l = hsl.l; l >= 0.08 && luminance(out) > target; l -= 0.02) {
    out = fromHsl({ ...hsl, l }, c.a);
  }
  return out;
}

function adaptNeutralText(c: Rgba): Rgba {
  const { l } = toHsl(c);
  if (l >= 0.93) return c; // white / near-white text sits on a fill or photo
  // Invert while preserving order: ink-900 -> ~0.90, ink-500 -> ~0.70,
  // neutral-400 -> ~0.57, neutral-300 -> ~0.48.
  const next = Math.max(0.42, 0.95 - l * 0.62);
  const v = next * 255;
  return { r: v, g: v + 1, b: v + 4, a: c.a };
}

function adaptBackground(c: Rgba, t: ThemeTokens): Rgba {
  const hsl = toHsl(c);
  if (isNeutral(c)) {
    const { l } = hsl;
    if (l >= 0.5) {
      // Translucent white over a hero/photo is glass, not a surface.
      if (c.a < 0.5 && c.a > 0) return c;
      if (l >= 0.985) return hex(t.surface, c.a);
      if (l >= 0.94) return hex(t.background, c.a);
      if (l >= 0.85) return hex(t.surfaceAlt, c.a);
      if (l >= 0.7) return hex(t.surfaceRaised, c.a);
      return hex(t.surfaceStrong, c.a);
    }
    // Dark neutrals.
    if (c.a > 0 && c.a <= 0.12) return { r: 255, g: 255, b: 255, a: Math.min(0.16, c.a * 1.4) };
    if (c.a < 0.9) return c; // scrims over photos and modals
    if (c.r === 0 && c.g === 0 && c.b === 0) return c; // media letterbox
    if (l < 0.2) return hex(t.surfaceStrong, c.a); // dark CTAs / dark chips lifted off the canvas
    return c;
  }
  // Tinted colours.
  if (hsl.l >= 0.96) return fromHsl({ h: hsl.h, s: Math.min(hsl.s, 0.28), l: 0.1 }, c.a);
  if (hsl.l >= 0.7) return fromHsl({ h: hsl.h, s: Math.min(hsl.s, 0.45), l: hsl.l >= 0.88 ? 0.16 : 0.22 }, c.a);
  // Brand red (food[600]) at 4.47:1 on white fails AA for small white text in
  // dark mode — darken to ~L0.147 so white reads ≥5:1.
  if ((hsl.h >= 350 || hsl.h <= 10) && hsl.s > 0.6 && hsl.l >= 0.4 && hsl.l <= 0.56) {
    return darkenToLuminance(c, 0.15);
  }
  if (luminance(c) > 0.22) return darkenToLuminance(c, 0.14);
  return c;
}

function adaptText(c: Rgba, t: ThemeTokens): Rgba {
  if (isNeutral(c)) {
    if (toHsl(c).l < 0.5 && c.a < 1) return { r: 255, g: 255, b: 255, a: c.a };
    return adaptNeutralText(c);
  }
  if (toHsl(c).l >= 0.9) return c;
  return liftForContrast(c, t.surface, 4.5);
}

function adaptBorder(c: Rgba, t: ThemeTokens): Rgba {
  const hsl = toHsl(c);
  if (isNeutral(c)) {
    if (hsl.l >= 0.5) {
      if (c.a < 0.5 && c.a > 0) return c;
      if (hsl.l >= 0.985) return hex(t.surface, c.a); // cut-out rings
      if (hsl.l >= 0.8) return hex(t.border, c.a);
      return hex(t.borderStrong, c.a);
    }
    if (c.a > 0 && c.a < 0.5) return { r: 255, g: 255, b: 255, a: Math.min(0.2, c.a * 1.5) };
    return adaptNeutralText(c);
  }
  if (hsl.l >= 0.7) return fromHsl({ h: hsl.h, s: Math.min(hsl.s, 0.45), l: 0.3 }, c.a);
  return c;
}

/**
 * Map one colour to its value for `scheme` (default: the current scheme).
 * Non-colour strings pass through untouched.
 */
export function adaptColor(value: string, role: ColorRole, scheme: ColorScheme = getColorScheme()): string {
  if (scheme === 'light' || typeof value !== 'string') return value;
  if (produced.has(value)) return value;
  const key = `${role}|${value}`;
  const hit = cache.get(key);
  if (hit !== undefined) return hit;
  const parsed = parseColor(value);
  if (!parsed) return value;
  const t = THEME_TOKENS.dark;
  // Fully transparent stops keep the hue of what they fade into.
  const source = parsed.a === 0 ? rgba(parsed, 1) : parsed;
  let out =
    role === 'background' ? adaptBackground(source, t) : role === 'text' ? adaptText(source, t) : adaptBorder(source, t);
  if (parsed.a === 0) out = rgba(out, 0);
  const formatted = formatColor(out);
  // An unchanged colour comes back exactly as written ('#fff' stays '#fff').
  const result = formatted === formatColor(parsed) ? value : formatted;
  cache.set(key, result);
  // Only values the adapter actually changed are marked as already-dark; a
  // colour kept for one role (a brand fill) must still adapt for another
  // (the same red as text).
  if (result !== value) produced.add(result);
  return result;
}

function inline<T>(value: T, role: ColorRole): T {
  return (typeof value === 'string' ? adaptColor(value, role) : value) as T;
}

/** Shorthands for inline JSX colours (icons, inputs, inline styles). Non-strings pass through. */
export const fg = <T,>(value: T): T => inline(value, 'text');
export const bg = <T,>(value: T): T => inline(value, 'background');
export const bd = <T,>(value: T): T => inline(value, 'border');

/** Adapt every stop of a gradient (background role); keeps the tuple type. */
export function bgStops<const T extends readonly unknown[]>(stops: T): T {
  if (getColorScheme() === 'light') return stops;
  return stops.map((s) => bg(s)) as unknown as T;
}

type AnyStyle = Record<string, unknown>;

/**
 * Adapt every colour in one style object. When a style sets both a fill and a
 * text colour, the pair is checked together: if the adapted text would read
 * worse on the adapted fill than the original text does, the original wins
 * (e.g. white on a brand fill, dark ink on a yellow that was kept).
 */
export function adaptStyle<S>(style: S, scheme: ColorScheme = getColorScheme()): S {
  if (scheme === 'light' || !style || typeof style !== 'object' || Array.isArray(style)) return style;
  const src = style as unknown as AnyStyle;
  const out: AnyStyle = {};
  for (const [prop, value] of Object.entries(src)) {
    const role = roleForProp(prop);
    out[prop] = role && typeof value === 'string' ? adaptColor(value, role, scheme) : value;
  }
  if (typeof src.color === 'string' && typeof out.backgroundColor === 'string') {
    const fill = parseColor(out.backgroundColor as string);
    if (fill && fill.a >= 0.9) {
      const adapted = contrastRatio(out.color as string, fill);
      const original = contrastRatio(src.color, fill);
      if (original > adapted && adapted < 4.5) out.color = src.color;
    }
  }
  return out as S;
}

export interface ThemedStylesOptions<T> {
  /** Style keys that must look identical in both appearances (brand art, photo overlays). */
  keep?: (keyof T)[];
}

/**
 * Drop-in replacement for `StyleSheet.create`. Each key is a getter that
 * returns the light style or its dark adaptation for the current scheme, so a
 * sheet created at module load still follows a scheme change on the next
 * render. Dark variants are built lazily and cached.
 */
export function themedStyles<T extends StyleSheet.NamedStyles<T> | StyleSheet.NamedStyles<any>>(
  styles: T & StyleSheet.NamedStyles<any>,
  options: ThemedStylesOptions<T> = {},
): T {
  const light = StyleSheet.create(styles) as T;
  const keep = new Set<keyof T>(options.keep ?? []);
  let dark: T | null = null;
  const buildDark = (): T => {
    const out = {} as T;
    for (const key of Object.keys(light) as (keyof T)[]) {
      out[key] = keep.has(key) ? light[key] : adaptStyle(light[key], 'dark');
    }
    return out;
  };
  const themed = {} as T;
  for (const key of Object.keys(light) as (keyof T)[]) {
    Object.defineProperty(themed, key, {
      enumerable: true,
      get: () => {
        if (getColorScheme() === 'light') return light[key];
        dark ??= buildDark();
        return dark[key];
      },
    });
  }
  return themed;
}

/** Current semantic tokens (read at render; screens remount on a scheme change). */
export function themeTokens(scheme: ColorScheme = getColorScheme()): ThemeTokens {
  return THEME_TOKENS[scheme];
}

export { darkTokens };
