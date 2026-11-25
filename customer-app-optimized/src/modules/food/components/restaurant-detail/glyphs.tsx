/**
 * Small drawn glyphs for the restaurant page: the veg / non-veg food marks,
 * the chilli, the filled carets of collapsible sections, the dashed underline
 * of the rating count and the alarm clock on the status banners. They are
 * drawn here (react-native-svg) so no third-party artwork is shipped.
 */
import { View } from 'react-native';
import Svg, { Circle, Line, Path, Polygon, Rect } from 'react-native-svg';
import { colors } from '@/modules/food/styles/theme';
import { bd, themedStyles } from '@/shared/theme/adapt';

export const NON_VEG_BROWN = '#8b4a2b';

/** Green square with a filled dot (veg). */
export function VegIcon({ size = 16 }: { size?: number }) {
  return (
    <Svg width={size} height={size} viewBox="0 0 16 16" accessibilityLabel="Veg">
      <Rect x={1} y={1} width={14} height={14} rx={3} stroke={colors.zGreen} strokeWidth={1.6} fill="#fff" />
      <Circle cx={8} cy={8} r={3.6} fill={colors.zGreen} />
    </Svg>
  );
}

/** Brown square with a filled triangle (non-veg). */
export function NonVegIcon({ size = 16 }: { size?: number }) {
  return (
    <Svg width={size} height={size} viewBox="0 0 16 16" accessibilityLabel="Non-veg">
      <Rect x={1} y={1} width={14} height={14} rx={3} stroke={NON_VEG_BROWN} strokeWidth={1.6} fill="#fff" />
      <Polygon points="8,3.8 12.2,11.4 3.8,11.4" fill={NON_VEG_BROWN} />
    </Svg>
  );
}

export function FoodMark({ isVeg, size = 16 }: { isVeg: boolean | null | undefined; size?: number }) {
  if (isVeg === null || isVeg === undefined) return null;
  return isVeg ? <VegIcon size={size} /> : <NonVegIcon size={size} />;
}

/** A red chilli with a green stalk. */
export function ChilliIcon({ size = 16 }: { size?: number }) {
  return (
    <Svg width={size} height={size} viewBox="0 0 24 24" accessibilityLabel="Spicy">
      <Path
        d="M15.5 6.5c2.6.6 4.3 3.2 3.6 6.4-.9 4.4-6 8.6-12.6 9.1-.9.1-1.2-1-.4-1.4 3.6-1.9 5.6-4.6 6.4-8.1.6-2.9 1.4-6.6 3-6z"
        fill="#e23b2e"
      />
      <Path d="M15.2 6.6c.2-1.7 1.2-3 2.8-3.6" stroke="#2f8f3a" strokeWidth={1.8} strokeLinecap="round" fill="none" />
      <Path d="M13.6 7.4c1-.9 2.6-1.2 3.9-.6" stroke="#2f8f3a" strokeWidth={1.8} strokeLinecap="round" fill="none" />
    </Svg>
  );
}

/** Filled caret (section headers, the Filters chip). */
export function Caret({ up = false, size = 12, color = colors.ink[800] }: { up?: boolean; size?: number; color?: string }) {
  return (
    <Svg width={size} height={size} viewBox="0 0 12 12">
      <Polygon points={up ? '1.5,8.5 10.5,8.5 6,3' : '1.5,3.5 10.5,3.5 6,9'} fill={color} />
    </Svg>
  );
}

/** One-pixel dashed rule (Android cannot dash a single border side). */
export function DashedLine({ color = colors.neutral[300], style }: { color?: string; style?: object }) {
  return (
    <View style={[dash.wrap, style]}>
      <View style={[dash.line, { borderColor: bd(color) }]} />
    </View>
  );
}

const dash = themedStyles({
  wrap: { height: 1, overflow: 'hidden' },
  line: { height: 2, borderWidth: 1, borderStyle: 'dashed', borderRadius: 1 },
});

/** A red twin-bell alarm clock with an exclamation mark on its face. */
export function AlarmClockArt({ size = 64 }: { size?: number }) {
  const red = '#e5484d';
  const dark = '#2b1b17';
  return (
    <Svg width={size} height={size} viewBox="0 0 64 64" accessibilityLabel="Alarm clock">
      {/* bells */}
      <Path d="M8 18a10 10 0 0 1 14-10z" fill={red} stroke={dark} strokeWidth={2} strokeLinejoin="round" />
      <Path d="M56 18a10 10 0 0 0-14-10z" fill={red} stroke={dark} strokeWidth={2} strokeLinejoin="round" />
      {/* legs */}
      <Line x1={17} y1={53} x2={12} y2={60} stroke={dark} strokeWidth={3} strokeLinecap="round" />
      <Line x1={47} y1={53} x2={52} y2={60} stroke={dark} strokeWidth={3} strokeLinecap="round" />
      {/* body + face */}
      <Circle cx={32} cy={35} r={23} fill={red} stroke={dark} strokeWidth={2} />
      <Circle cx={32} cy={35} r={17} fill="#fff" stroke={dark} strokeWidth={1.6} />
      {/* ticks */}
      <Line x1={32} y1={20} x2={32} y2={23} stroke={dark} strokeWidth={1.6} strokeLinecap="round" />
      <Line x1={32} y1={47} x2={32} y2={50} stroke={dark} strokeWidth={1.6} strokeLinecap="round" />
      <Line x1={17} y1={35} x2={20} y2={35} stroke={dark} strokeWidth={1.6} strokeLinecap="round" />
      <Line x1={44} y1={35} x2={47} y2={35} stroke={dark} strokeWidth={1.6} strokeLinecap="round" />
      {/* exclamation */}
      <Line x1={32} y1={27} x2={32} y2={38} stroke={dark} strokeWidth={3.4} strokeLinecap="round" />
      <Circle cx={32} cy={43.5} r={2} fill={dark} />
      {/* top knob */}
      <Rect x={29} y={8} width={6} height={4} rx={1.5} fill={dark} />
    </Svg>
  );
}

const BADGE_POINTS = Array.from({ length: 24 }, (_, i) => {
  const r = i % 2 === 0 ? 8 : 6.9;
  const a = (i * Math.PI) / 12 - Math.PI / 2;
  return `${(8 + r * Math.cos(a)).toFixed(2)},${(8 + r * Math.sin(a)).toFixed(2)}`;
}).join(' ');

/** Blue scalloped offer badge with a white percent sign. */
export function OfferBadge({ size = 18, color = colors.zInfo }: { size?: number; color?: string }) {
  return (
    <Svg width={size} height={size} viewBox="0 0 16 16" accessibilityLabel="Offer">
      <Polygon points={BADGE_POINTS} fill={color} />
      <Line x1={5.6} y1={10.4} x2={10.4} y2={5.6} stroke="#fff" strokeWidth={1.4} strokeLinecap="round" />
      <Circle cx={5.9} cy={5.9} r={1.15} fill="#fff" />
      <Circle cx={10.1} cy={10.1} r={1.15} fill="#fff" />
    </Svg>
  );
}
