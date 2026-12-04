import { View, type ImageStyle, type StyleProp } from 'react-native';
import { SvgXml } from 'react-native-svg';
import { ProductImage } from '@/shared/components/ui/ProductImage';

/* ------------------------------------------------------------------ *
 * CategoryTileImage                                                   *
 *                                                                     *
 * Prefers a bundled brand SVG when the category slug matches one of   *
 * the icons authored in Phase 3 (shipped under assets/category-svgs). *
 * Falls back to the server-hosted image via <ProductImage> otherwise, *
 * so categories without a bundled icon continue to render as before.  *
 *                                                                     *
 * Because the project's Metro config has no SVG asset transformer,    *
 * the SVGs are inlined as XML strings and rendered with react-native- *
 * svg's <SvgXml>. This keeps the component bundler-safe on native and *
 * on web (react-native-svg supports both) without adding a dependency *
 * or changing metro.config.js.                                         *
 * ------------------------------------------------------------------ */

// The keys here are the category `slug` values delivered by the API
// (the Phase 3 SVG files use a `grocery-` prefix on disk, but the slug
// on a Category record is the short form — e.g. `milk`, `fresh-fruits`).
const BUNDLED: Record<string, string> = {
  'milk':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect x="30" y="22" width="36" height="14" rx="3" fill="#1F3A68"/><path d="M28 36h40l-3 42a6 6 0 0 1-6 5.5H37a6 6 0 0 1-6-5.5z" fill="#FAFBFC" stroke="#1F3A68" stroke-width="2"/><rect x="36" y="48" width="24" height="18" rx="4" fill="#CFE3F5"/><circle cx="43" cy="56" r="2.5" fill="#1F3A68"/><rect x="48" y="54" width="10" height="2" rx="1" fill="#1F3A68"/><rect x="48" y="58" width="8" height="2" rx="1" fill="#1F3A68"/></svg>',

  'fresh-fruits':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M48 30c-4-4-12-6-18-2-8 5-10 18-6 30 3 10 11 18 18 18h12c7 0 15-8 18-18 4-12 2-25-6-30-6-4-14-2-18 2z" fill="#F26A4F"/><path d="M36 38c-6 4-8 14-5 22 2 6 6 11 10 13-5-4-8-11-9-18-1-6 1-12 4-17z" fill="#FFD3A8"/><path d="M48 30c0-6 4-12 10-14 2 4 0 10-4 14-3 2-6 2-6 0z" fill="#3E8E4A"/><rect x="46" y="22" width="4" height="10" rx="2" fill="#3E8E4A"/></svg>',

  'vegetables':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><circle cx="32" cy="36" r="14" fill="#4CAF50"/><circle cx="52" cy="30" r="12" fill="#4CAF50"/><circle cx="64" cy="42" r="13" fill="#4CAF50"/><circle cx="42" cy="46" r="12" fill="#4CAF50"/><circle cx="58" cy="50" r="11" fill="#4CAF50"/><circle cx="38" cy="32" r="4" fill="#1E5631" opacity=".55"/><circle cx="56" cy="38" r="4" fill="#1E5631" opacity=".55"/><circle cx="46" cy="44" r="3" fill="#1E5631" opacity=".55"/><path d="M38 52h20l-4 22a6 6 0 0 1-6 5h-0a6 6 0 0 1-6-5z" fill="#FFF4D6"/><rect x="42" y="56" width="12" height="4" rx="2" fill="#1E5631" opacity=".3"/></svg>',

  'rice':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M18 60h60l-4 16a8 8 0 0 1-8 6H30a8 8 0 0 1-8-6z" fill="#E8D7B5"/><ellipse cx="48" cy="60" rx="30" ry="8" fill="#FFF8EC"/><ellipse cx="38" cy="54" rx="3" ry="6" fill="#FFF8EC" stroke="#C8911F" stroke-width="1"/><ellipse cx="46" cy="50" rx="3" ry="6" fill="#FFF8EC" stroke="#C8911F" stroke-width="1"/><ellipse cx="54" cy="54" rx="3" ry="6" fill="#FFF8EC" stroke="#C8911F" stroke-width="1"/><ellipse cx="42" cy="46" rx="3" ry="6" fill="#FFF8EC" stroke="#C8911F" stroke-width="1"/><ellipse cx="50" cy="42" rx="3" ry="6" fill="#FFF8EC" stroke="#C8911F" stroke-width="1"/><ellipse cx="58" cy="48" rx="3" ry="6" fill="#FFF8EC" stroke="#C8911F" stroke-width="1"/><rect x="24" y="76" width="48" height="4" rx="2" fill="#C8911F"/></svg>',

  'pulses-dal':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M20 50c0-14 12-24 28-24s28 10 28 24v16a8 8 0 0 1-8 8H28a8 8 0 0 1-8-8z" fill="#FBF2DC"/><ellipse cx="34" cy="58" rx="6" ry="5" fill="#E6B325"/><ellipse cx="50" cy="56" rx="6" ry="5" fill="#C65D3B"/><ellipse cx="64" cy="60" rx="6" ry="5" fill="#E6B325"/><ellipse cx="42" cy="66" rx="6" ry="5" fill="#C65D3B"/><ellipse cx="58" cy="68" rx="6" ry="5" fill="#E6B325"/><ellipse cx="36" cy="72" rx="5" ry="4" fill="#C65D3B"/><ellipse cx="52" cy="74" rx="5" ry="4" fill="#E6B325"/><path d="M30 50c0-10 8-16 18-16s18 6 18 16" fill="none" stroke="#C65D3B" stroke-width="3" stroke-linecap="round"/></svg>',

  'atta-flours':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M24 40h48l-4 36a8 8 0 0 1-8 7H36a8 8 0 0 1-8-7z" fill="#FFF8EC" stroke="#8A6A3B" stroke-width="2"/><rect x="28" y="34" width="40" height="12" rx="4" fill="#E6CFA1"/><path d="M48 14v22" stroke="#8A6A3B" stroke-width="3" stroke-linecap="round"/><ellipse cx="44" cy="18" rx="3" ry="5" fill="#8A6A3B" transform="rotate(-25 44 18)"/><ellipse cx="52" cy="18" rx="3" ry="5" fill="#8A6A3B" transform="rotate(25 52 18)"/><ellipse cx="42" cy="24" rx="3" ry="5" fill="#8A6A3B" transform="rotate(-25 42 24)"/><ellipse cx="54" cy="24" rx="3" ry="5" fill="#8A6A3B" transform="rotate(25 54 24)"/><ellipse cx="40" cy="30" rx="3" ry="5" fill="#8A6A3B" transform="rotate(-25 40 30)"/><ellipse cx="56" cy="30" rx="3" ry="5" fill="#8A6A3B" transform="rotate(25 56 30)"/><rect x="38" y="56" width="20" height="4" rx="2" fill="#8A6A3B"/><rect x="36" y="64" width="24" height="3" rx="1.5" fill="#E6CFA1"/></svg>',

  'oils-ghee':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect x="30" y="22" width="36" height="12" rx="4" fill="#6B5A1E"/><path d="M34 34h28v44a8 8 0 0 1-8 8H42a8 8 0 0 1-8-8z" fill="#E2A32B"/><rect x="40" y="46" width="16" height="20" rx="3" fill="#FFF3D4"/><rect x="43" y="50" width="3" height="12" rx="1.2" fill="#E2A32B"/></svg>',

  'chips-namkeen':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M20 30h56a0 0 0 0 1 0 0v8a28 28 0 0 1-28 28 28 28 0 0 1-28-28v-8z" fill="#F08A3C"/><rect x="20" y="22" width="56" height="12" rx="6" fill="#C94021"/><ellipse cx="38" cy="50" rx="7" ry="5" fill="#FFE6B8"/><ellipse cx="56" cy="54" rx="6" ry="4.5" fill="#FFE6B8"/><ellipse cx="48" cy="60" rx="5" ry="4" fill="#FFE6B8"/></svg>',

  'soft-drinks':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect x="32" y="20" width="32" height="8" rx="3" fill="#1E6B4A"/><path d="M34 28h28l-2 52a10 10 0 0 1-10 10h-4a10 10 0 0 1-10-10z" fill="#4A2A1A"/><path d="M38 34h20l-1 10H39z" fill="#FFF2DD"/><circle cx="44" cy="58" r="2.5" fill="#FFF2DD"/><circle cx="52" cy="66" r="2" fill="#FFF2DD"/><circle cx="46" cy="74" r="1.8" fill="#FFF2DD"/></svg>',

  'chocolates':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect x="18" y="26" width="60" height="44" rx="8" fill="#FFF1DB"/><rect x="24" y="32" width="48" height="32" rx="6" fill="#5A2A17"/><rect x="28" y="36" width="18" height="12" rx="3" fill="#B07040"/><rect x="50" y="36" width="18" height="12" rx="3" fill="#B07040"/><rect x="28" y="52" width="18" height="12" rx="3" fill="#B07040"/><rect x="50" y="52" width="18" height="12" rx="3" fill="#B07040"/></svg>',

  'biscuits-cookies':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><circle cx="48" cy="48" r="32" fill="#D9A567"/><circle cx="48" cy="48" r="26" fill="#FFF3D8"/><circle cx="38" cy="38" r="4" fill="#3B2316"/><circle cx="56" cy="40" r="3.5" fill="#3B2316"/><circle cx="60" cy="56" r="4.5" fill="#3B2316"/><circle cx="42" cy="58" r="3" fill="#3B2316"/><circle cx="48" cy="48" r="2.5" fill="#3B2316"/></svg>',

  'eggs':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><ellipse cx="30" cy="68" rx="18" ry="8" fill="#C8B596"/><path d="M34 16c12 0 20 18 20 32s-9 22-20 22S14 60 14 48 22 16 34 16z" fill="#F2E2C4"/><circle cx="60" cy="52" r="20" fill="#F2E2C4"/><circle cx="60" cy="52" r="10" fill="#F2B134"/></svg>',

  'breads':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path fill="#6B3F1D" d="M16 44c0-11 9-20 20-20h24c11 0 20 9 20 20v4c0 5-4 10-10 10H26c-6 0-10-5-10-10z"/><path fill="#D9A05A" d="M20 42c0-9 8-16 18-16h20c10 0 18 7 18 16v4c0 4-3 8-8 8H28c-5 0-8-4-8-8z"/><path fill="#6B3F1D" d="M20 60h56c2 0 4 2 4 4v4c0 4-3 8-8 8H24c-5 0-8-4-8-8v-4c0-2 2-4 4-4z"/><path fill="#FFF2DB" d="M30 36c0-2 2-4 4-4s4 2 4 4-2 4-4 4-4-2-4-4zm14-4c0-2 2-4 4-4s4 2 4 4-2 4-4 4-4-2-4-4zm14 4c0-2 2-4 4-4s4 2 4 4-2 4-4 4-4-2-4-4z"/></svg>',

  'cheese-butter':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path fill="#C98A2B" d="M12 56c0-4 2-7 5-9l40-22c4-2 9-2 13 1l14 10c3 2 4 6 3 10l-3 10c-1 4-5 7-9 7H20c-4 0-8-3-8-7z"/><path fill="#F6D15A" d="M14 58c0-3 2-6 5-7l38-20c3-2 7-2 10 0l12 8c3 2 4 5 3 8l-2 8c-1 3-4 5-7 5H20c-3 0-6-2-6-5z"/><path fill="#FFF6DD" d="M30 48c0-2 2-4 4-4s4 2 4 4-2 4-4 4-4-2-4-4zm16 6c0-2 2-4 4-4s4 2 4 4-2 4-4 4-4-2-4-4zm14-10c0-2 2-4 4-4s4 2 4 4-2 4-4 4-4-2-4-4z"/></svg>',

  'bath-body':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect x="14" y="30" width="68" height="44" rx="12" fill="#C9BEE6"/><rect x="18" y="34" width="60" height="36" rx="10" fill="#F7D3D1"/><rect x="28" y="40" width="40" height="22" rx="8" fill="#FFF8F5"/><circle cx="34" cy="22" r="6" fill="#FFF8F5"/><circle cx="50" cy="16" r="5" fill="#FFF8F5"/><circle cx="64" cy="22" r="7" fill="#FFF8F5"/><circle cx="74" cy="14" r="4" fill="#FFF8F5"/></svg>',

  'baby-care':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect x="38" y="10" width="20" height="10" rx="4" fill="#F6D2DA"/><rect x="34" y="18" width="28" height="10" rx="5" fill="#CFE3F5"/><path fill="#CFE3F5" d="M30 32c0-3 3-6 6-6h24c3 0 6 3 6 6v44c0 6-5 10-10 10H40c-6 0-10-4-10-10z"/><rect x="36" y="38" width="24" height="34" rx="8" fill="#FFFBF7"/><circle cx="48" cy="52" r="3" fill="#F6D2DA"/><path d="M42 62c2 3 10 3 12 0" stroke="#F6D2DA" stroke-width="2" stroke-linecap="round" fill="none"/></svg>',

  'cleaning-supplies':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect x="14" y="36" width="68" height="44" rx="12" fill="#1F3A68"/><rect x="18" y="40" width="60" height="22" rx="8" fill="#F4D35E"/><rect x="18" y="58" width="60" height="22" rx="8" fill="#8FD5B8"/><circle cx="30" cy="51" r="3" fill="#FFF8F5"/><circle cx="44" cy="51" r="3" fill="#FFF8F5"/><circle cx="58" cy="51" r="3" fill="#FFF8F5"/><circle cx="30" cy="69" r="3" fill="#FFF8F5"/><circle cx="44" cy="69" r="3" fill="#FFF8F5"/><circle cx="58" cy="69" r="3" fill="#FFF8F5"/></svg>',

  'detergents':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><rect x="36" y="8" width="24" height="12" rx="4" fill="#1A3860"/><path fill="#1A3860" d="M24 30c0-4 3-8 8-8h32c5 0 8 4 8 8v48c0 6-4 10-10 10H34c-6 0-10-4-10-10z"/><rect x="30" y="38" width="36" height="24" rx="6" fill="#FFFFFF"/><rect x="34" y="42" width="28" height="16" rx="4" fill="#6FB3E0"/><circle cx="42" cy="72" r="4" fill="#FFFFFF"/><circle cx="54" cy="76" r="3" fill="#FFFFFF"/><circle cx="48" cy="82" r="3" fill="#FFFFFF"/></svg>',

  'tea-coffee':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M30 70 Q24 50 26 36 Q27 30 33 30 L63 30 Q69 30 70 36 Q72 50 66 70 Q64 76 58 76 L38 76 Q32 76 30 70 Z" fill="#F8ECD5"/><path d="M30 70 Q24 50 26 36 Q27 30 33 30 L63 30 Q69 30 70 36 Q72 50 66 70 Q64 76 58 76 L38 76 Q32 76 30 70 Z" fill="#4A2A17" opacity="0.15"/><path d="M70 38 Q82 38 82 50 Q82 60 70 60" fill="none" stroke="#4A2A17" stroke-width="4" stroke-linecap="round"/><path d="M34 42 Q48 36 62 42 Q60 58 48 60 Q36 58 34 42 Z" fill="#3E7A4A"/><path d="M48 42 Q48 52 48 60" stroke="#F8ECD5" stroke-width="2" stroke-linecap="round"/><path d="M40 46 L44 52 M56 46 L52 52" stroke="#F8ECD5" stroke-width="2" stroke-linecap="round"/><path d="M38 22 Q40 16 38 10 M48 22 Q50 16 48 10 M58 22 Q60 16 58 10" fill="none" stroke="#F8ECD5" stroke-width="3" stroke-linecap="round"/></svg>',

  'coffee':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M38 20 Q40 14 38 8 M48 20 Q50 14 48 8 M58 20 Q60 14 58 8" fill="none" stroke="#D8B384" stroke-width="3" stroke-linecap="round"/><path d="M22 30 L70 30 Q74 30 74 34 L72 66 Q71 78 59 78 L33 78 Q21 78 20 66 L18 34 Q18 30 22 30 Z" fill="#2E1B10"/><path d="M74 38 Q86 38 86 52 Q86 64 74 64 L74 58 Q80 58 80 52 Q80 44 74 44 Z" fill="#2E1B10"/><ellipse cx="46" cy="38" rx="22" ry="6" fill="#FFF2DD"/><ellipse cx="46" cy="38" rx="14" ry="3" fill="#D8B384"/><circle cx="46" cy="38" r="2" fill="#2E1B10" opacity="0.4"/></svg>',

  'spices':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M46 20 Q44 14 48 10 Q52 14 50 20 Q54 18 56 22 Q50 26 48 28 Q46 26 40 22 Q42 18 46 20 Z" fill="#6B3D1F"/><path d="M48 26 Q60 32 64 50 Q66 70 56 80 Q50 84 44 82 Q34 78 32 62 Q32 44 42 32 Q46 28 48 26 Z" fill="#C8321F"/><path d="M46 32 Q54 40 56 56 Q56 70 50 76" fill="none" stroke="#E6A222" stroke-width="3" stroke-linecap="round" opacity="0.7"/><circle cx="20" cy="70" r="5" fill="#E6A222"/><circle cx="28" cy="80" r="4" fill="#C8321F"/><circle cx="74" cy="22" r="4" fill="#E6A222"/><circle cx="82" cy="34" r="5" fill="#6B3D1F"/><circle cx="14" cy="50" r="3" fill="#6B3D1F"/></svg>',

  'nuts-dry-fruits':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M18 54 Q14 42 22 32 Q32 22 44 26 Q48 28 48 32 Q48 36 44 38 Q34 42 32 52 Q30 62 22 60 Q18 58 18 54 Z" fill="#8A5A2B"/><path d="M26 36 Q34 32 40 34 M24 46 Q32 44 36 48" stroke="#FFF0D4" stroke-width="2" stroke-linecap="round" fill="none" opacity="0.6"/><path d="M50 70 Q46 58 54 50 Q64 42 76 48 Q82 52 80 60 Q78 70 68 74 Q58 78 52 74 Q50 72 50 70 Z" fill="#FFF0D4"/><path d="M58 56 Q66 52 74 56 M56 64 Q64 62 72 66" stroke="#8A5A2B" stroke-width="2" stroke-linecap="round" fill="none" opacity="0.5"/><circle cx="68" cy="24" r="10" fill="#7A2E2E"/><circle cx="68" cy="24" r="4" fill="#FFF0D4" opacity="0.4"/><circle cx="30" cy="76" r="8" fill="#7A2E2E"/><circle cx="30" cy="76" r="3" fill="#FFF0D4" opacity="0.4"/></svg>',

  'yogurt-curd':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M22 28 L74 28 Q78 28 77 32 L72 76 Q71 82 65 82 L31 82 Q25 82 24 76 L19 32 Q18 28 22 28 Z" fill="#FFFDF6"/><path d="M19 32 L77 32 L76 40 L20 40 Z" fill="#CDE4F0"/><path d="M28 44 Q48 40 68 44 Q66 58 48 60 Q30 58 28 44 Z" fill="#CDE4F0" opacity="0.6"/><ellipse cx="48" cy="48" rx="12" ry="8" fill="#F39BA8"/><circle cx="44" cy="46" r="3" fill="#FFFDF6" opacity="0.6"/><path d="M24 20 Q24 12 32 12 L64 12 Q72 12 72 20 L72 26 L24 26 Z" fill="#CDE4F0"/><ellipse cx="48" cy="20" rx="20" ry="4" fill="#FFFDF6"/></svg>',

  'frozen-foods':
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><path d="M48 8 L48 88 M14 28 L82 68 M14 68 L82 28" stroke="#4F8AB4" stroke-width="7" stroke-linecap="round"/><path d="M48 8 L48 88 M14 28 L82 68 M14 68 L82 28" stroke="#B9E0E8" stroke-width="3" stroke-linecap="round"/><path d="M42 16 L48 22 L54 16 M42 80 L48 74 L54 80" stroke="#4F8AB4" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" fill="none"/><path d="M20 24 L24 30 L18 34 M76 62 L72 66 L78 70 M20 72 L24 66 L18 62 M76 34 L72 30 L78 26" stroke="#4F8AB4" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" fill="none"/><circle cx="48" cy="48" r="8" fill="#FFFFFF"/><circle cx="48" cy="48" r="4" fill="#B9E0E8"/></svg>',
};

/** Aliases: alternate category slugs that should resolve to a bundled icon. */
const SLUG_ALIAS: Record<string, string> = {
  dairy: 'milk',
  'dairy-milk': 'milk',
  fruits: 'fresh-fruits',
  'fruits-vegetables': 'fresh-fruits',
  'fresh-vegetables': 'vegetables',
  veggies: 'vegetables',
  rice: 'rice',
  dal: 'pulses-dal',
  pulses: 'pulses-dal',
  atta: 'atta-flours',
  flours: 'atta-flours',
  oil: 'oils-ghee',
  oils: 'oils-ghee',
  ghee: 'oils-ghee',
  chips: 'chips-namkeen',
  namkeen: 'chips-namkeen',
  snacks: 'chips-namkeen',
  'cold-drinks': 'soft-drinks',
  beverages: 'soft-drinks',
  chocolate: 'chocolates',
  biscuits: 'biscuits-cookies',
  cookies: 'biscuits-cookies',
  bread: 'breads',
  'dairy-bread': 'breads',
  cheese: 'cheese-butter',
  butter: 'cheese-butter',
  'bath-and-body': 'bath-body',
  bath: 'bath-body',
  personalcare: 'bath-body',
  'personal-care': 'bath-body',
  baby: 'baby-care',
  'household-cleaning': 'cleaning-supplies',
  cleaning: 'cleaning-supplies',
  detergent: 'detergents',
  laundry: 'detergents',
  tea: 'tea-coffee',
  coffee: 'coffee',
  masala: 'spices',
  'masala-spices': 'spices',
  nuts: 'nuts-dry-fruits',
  'dry-fruits': 'nuts-dry-fruits',
  curd: 'yogurt-curd',
  yogurt: 'yogurt-curd',
  frozen: 'frozen-foods',
  'ice-cream': 'frozen-foods',
};

function resolveBundledXml(slug?: string | null): string | null {
  if (!slug) return null;
  const key = slug.trim().toLowerCase();
  if (!key) return null;
  if (BUNDLED[key]) return BUNDLED[key];
  const aliased = SLUG_ALIAS[key];
  if (aliased && BUNDLED[aliased]) return BUNDLED[aliased];
  // Tolerate slugs that still carry the `grocery-` prefix from legacy data.
  if (key.startsWith('grocery-')) {
    const stripped = key.slice('grocery-'.length);
    if (BUNDLED[stripped]) return BUNDLED[stripped];
  }
  return null;
}

export interface CategoryTileImageProps {
  /** Category slug delivered by the API — used to look up a bundled SVG. */
  slug?: string | null;
  /** Server-hosted fallback image (rendered when no bundled icon matches). */
  image?: string | null;
  /** Rendered edge length in pixels (bundled SVGs are square). */
  size?: number;
  /** Extra style applied to the wrapper (bundled) or image (fallback). */
  style?: StyleProp<ImageStyle>;
}

/**
 * Render a category's tile artwork, preferring a bundled brand SVG when the
 * category `slug` matches one authored in Phase 3. When no match exists, fall
 * back to the server-hosted image via <ProductImage> so legacy categories keep
 * working.
 */
export function CategoryTileImage({ slug, image, size, style }: CategoryTileImageProps) {
  const xml = resolveBundledXml(slug);

  if (xml) {
    // The SVG viewBox is 96x96; `width/height="100%"` lets it scale to the
    // wrapper the caller provides (or to `size` when set).
    const dim = size ? { width: size, height: size } : { width: '100%', height: '100%' };
    return (
      <View style={[{ alignItems: 'center', justifyContent: 'center' }, style as any, dim as any]}>
        <SvgXml xml={xml} width="100%" height="100%" />
      </View>
    );
  }

  return <ProductImage src={image} size={size} style={style} rounded={false} resizeMode="contain" />;
}

export default CategoryTileImage;
