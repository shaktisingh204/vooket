/**
 * Semantic colour tokens for the two appearances, plus the small colour-math
 * helpers (parsing, WCAG luminance / contrast) the dark adapter is built on.
 *
 * Tokens: background (page canvas), surface (cards, sheets), surfaceAlt
 * (chips, inputs, pressed rows), surfaceRaised, text, muted, subtle, border,
 * borderStrong, brand (links / accents on a surface), onBrand (text on a brand
 * fill), overlay (modal scrim).
 *
 * The light values are the existing palette, unchanged. Every dark text token
 * clears WCAG AA (4.5:1) on both dark background and surface; the unit test
 * `__tests__/dark-mode.test.ts` enforces it.
 */
import type { ColorScheme } from './appearance';

export interface ThemeTokens {
  background: string;
  surface: string;
  surfaceAlt: string;
  surfaceRaised: string;
  surfaceStrong: string;
  text: string;
  muted: string;
  subtle: string;
  border: string;
  borderStrong: string;
  brand: string;
  onBrand: string;
  overlay: string;
}

export const lightTokens: ThemeTokens = {
  background: '#f7f6f4', // ink-50
  surface: '#ffffff',
  surfaceAlt: '#f3f2ef',
  surfaceRaised: '#ffffff',
  surfaceStrong: '#eceae5',
  text: '#17140f', // ink-900
  muted: '#6b675f', // ink-500
  subtle: '#a29e96', // neutral-400
  border: '#e9e7e3', // ink-100
  borderStrong: '#d6d3cc', // neutral-200
  brand: '#1b66f5', // brand-600
  onBrand: '#ffffff',
  overlay: 'rgba(0, 0, 0, 0.45)',
};

export const darkTokens: ThemeTokens = {
  // Zomato-style dark: warm brown-black canvas with brown-tinted surfaces so
  // the food photography and brand red sit naturally; grey-blue darks fight
  // food imagery.
  background: '#0a0908',
  surface: '#1a1715',
  surfaceAlt: '#231f1c',
  surfaceRaised: '#2d2925',
  surfaceStrong: '#3f4049',
  text: '#f2f1ee',
  muted: '#b7b2a8',
  subtle: '#9d988f',
  border: '#34343c',
  borderStrong: '#636370',
  brand: '#ff5a4a',
  onBrand: '#ffffff',
  overlay: 'rgba(0, 0, 0, 0.65)',
};

export const THEME_TOKENS: Record<ColorScheme, ThemeTokens> = {
  light: lightTokens,
  dark: darkTokens,
};

/* ------------------------------------------------------------------------ */
/* Colour math                                                              */
/* ------------------------------------------------------------------------ */

export interface Rgba {
  r: number; // 0..255
  g: number;
  b: number;
  a: number; // 0..1
}

const NAMED: Record<string, Rgba> = {
  white: { r: 255, g: 255, b: 255, a: 1 },
  black: { r: 0, g: 0, b: 0, a: 1 },
  transparent: { r: 0, g: 0, b: 0, a: 0 },
};

/** Parse #rgb, #rgba, #rrggbb, #rrggbbaa, rgb(), rgba() and a few names. */
export function parseColor(input: string): Rgba | null {
  const value = input.trim().toLowerCase();
  if (NAMED[value]) return { ...NAMED[value] };
  if (value.startsWith('#')) {
    let hex = value.slice(1);
    if (!/^[0-9a-f]+$/.test(hex)) return null;
    if (hex.length === 3 || hex.length === 4) hex = hex.split('').map((c) => c + c).join('');
    if (hex.length !== 6 && hex.length !== 8) return null;
    return {
      r: parseInt(hex.slice(0, 2), 16),
      g: parseInt(hex.slice(2, 4), 16),
      b: parseInt(hex.slice(4, 6), 16),
      a: hex.length === 8 ? parseInt(hex.slice(6, 8), 16) / 255 : 1,
    };
  }
  const fn = /^rgba?\(([^)]+)\)$/.exec(value);
  if (fn) {
    const parts = fn[1].split(/[\s,/]+/).filter(Boolean);
    if (parts.length < 3) return null;
    const channel = (p: string) => (p.endsWith('%') ? (parseFloat(p) / 100) * 255 : parseFloat(p));
    const alpha = parts[3] === undefined ? 1 : parts[3].endsWith('%') ? parseFloat(parts[3]) / 100 : parseFloat(parts[3]);
    const out = { r: channel(parts[0]), g: channel(parts[1]), b: channel(parts[2]), a: alpha };
    if ([out.r, out.g, out.b, out.a].some((n) => Number.isNaN(n))) return null;
    return out;
  }
  return null;
}

export function formatColor({ r, g, b, a }: Rgba): string {
  const c = (n: number) => Math.max(0, Math.min(255, Math.round(n)));
  if (a >= 1) return `#${[r, g, b].map((n) => c(n).toString(16).padStart(2, '0')).join('')}`;
  return `rgba(${c(r)}, ${c(g)}, ${c(b)}, ${Math.round(Math.max(0, a) * 1000) / 1000})`;
}

export interface Hsl {
  h: number; // 0..360
  s: number; // 0..1
  l: number; // 0..1
}

export function toHsl({ r, g, b }: Rgba): Hsl {
  const rn = r / 255;
  const gn = g / 255;
  const bn = b / 255;
  const max = Math.max(rn, gn, bn);
  const min = Math.min(rn, gn, bn);
  const l = (max + min) / 2;
  const d = max - min;
  if (d === 0) return { h: 0, s: 0, l };
  const s = d / (1 - Math.abs(2 * l - 1));
  let h: number;
  if (max === rn) h = ((gn - bn) / d) % 6;
  else if (max === gn) h = (bn - rn) / d + 2;
  else h = (rn - gn) / d + 4;
  h *= 60;
  if (h < 0) h += 360;
  return { h, s: Math.min(1, s), l };
}

export function fromHsl({ h, s, l }: Hsl, a = 1): Rgba {
  const c = (1 - Math.abs(2 * l - 1)) * s;
  const x = c * (1 - Math.abs(((h / 60) % 2) - 1));
  const m = l - c / 2;
  let rgb: [number, number, number];
  if (h < 60) rgb = [c, x, 0];
  else if (h < 120) rgb = [x, c, 0];
  else if (h < 180) rgb = [0, c, x];
  else if (h < 240) rgb = [0, x, c];
  else if (h < 300) rgb = [x, 0, c];
  else rgb = [c, 0, x];
  return { r: (rgb[0] + m) * 255, g: (rgb[1] + m) * 255, b: (rgb[2] + m) * 255, a };
}

/** WCAG relative luminance (alpha ignored). */
export function luminance({ r, g, b }: Rgba): number {
  const lin = (v: number) => {
    const n = v / 255;
    return n <= 0.03928 ? n / 12.92 : Math.pow((n + 0.055) / 1.055, 2.4);
  };
  return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
}

/** WCAG contrast ratio between two opaque colours (strings or parsed). */
export function contrastRatio(a: string | Rgba, b: string | Rgba): number {
  const pa = typeof a === 'string' ? parseColor(a) : a;
  const pb = typeof b === 'string' ? parseColor(b) : b;
  if (!pa || !pb) return 1;
  const la = luminance(pa);
  const lb = luminance(pb);
  const [hi, lo] = la > lb ? [la, lb] : [lb, la];
  return (hi + 0.05) / (lo + 0.05);
}
