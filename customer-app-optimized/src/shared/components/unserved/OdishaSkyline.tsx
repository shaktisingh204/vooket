import Svg, { Circle, G, Line, Path } from 'react-native-svg';
import { UNSERVED_COLORS } from './palette';

/**
 * Decorative Odisha line-art in Vooket pink: a Kalinga-style temple spire, a
 * smaller shrine, an arch bridge over the river, palms and birds. Drawn from
 * simple vector shapes (no imagery) and purely decorative.
 */
export function OdishaSkyline({ width = 360, height = 90, opacity = 0.35 }: { width?: number; height?: number; opacity?: number }) {
  const stroke = UNSERVED_COLORS.pink;
  return (
    <Svg width={width} height={height} viewBox="0 0 360 90" accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <G stroke={stroke} strokeWidth={1.4} fill="none" opacity={opacity} strokeLinecap="round" strokeLinejoin="round">
        {/* River line */}
        <Line x1={0} y1={86} x2={360} y2={86} />
        {/* Arch bridge (left) */}
        <Path d="M4 70 L120 70" />
        <Path d="M10 70 Q36 40 62 70 Q88 40 114 70" />
        {[22, 36, 50, 74, 88, 102].map((x) => (
          <Line key={x} x1={x} y1={70} x2={x} y2={x < 62 ? 52 + Math.abs(36 - x) * 0.9 : 52 + Math.abs(88 - x) * 0.9} />
        ))}
        <Line x1={10} y1={70} x2={10} y2={86} />
        <Line x1={62} y1={70} x2={62} y2={86} />
        <Line x1={114} y1={70} x2={114} y2={86} />
        {/* Palms */}
        <Path d="M138 86 Q140 70 136 58" />
        <Path d="M136 58 Q128 54 122 58 M136 58 Q142 50 150 52 M136 58 Q130 48 124 48 M136 58 Q146 58 150 64" />
        <Path d="M330 86 Q332 72 328 62" />
        <Path d="M328 62 Q320 58 314 62 M328 62 Q334 54 342 56 M328 62 Q322 52 316 52 M328 62 Q338 62 342 68" />
        {/* Small shrine */}
        <Path d="M160 86 L160 66 L196 66 L196 86" />
        <Path d="M164 66 Q178 44 192 66" />
        <Line x1={178} y1={50} x2={178} y2={42} />
        <Path d="M172 86 L172 76 Q178 70 184 76 L184 86" />
        {/* Main temple spire (rekha deula) */}
        <Path d="M208 86 L208 70 L300 70 L300 86" />
        <Path d="M222 70 L222 54 Q226 20 254 8 Q282 20 286 54 L286 70" />
        <Path d="M232 54 Q236 28 254 18 Q272 28 276 54" />
        <Line x1={222} y1={54} x2={286} y2={54} />
        <Line x1={226} y1={40} x2={282} y2={40} />
        <Line x1={234} y1={26} x2={274} y2={26} />
        <Circle cx={254} cy={6} r={3} />
        <Line x1={254} y1={3} x2={254} y2={0} />
        <Path d="M244 86 L244 76 Q254 66 264 76 L264 86" />
        {/* Birds */}
        <Path d="M150 20 q4 -4 8 0 q4 -4 8 0" />
        <Path d="M172 30 q3 -3 6 0 q3 -3 6 0" />
        <Path d="M306 18 q3 -3 6 0 q3 -3 6 0" />
      </G>
    </Svg>
  );
}
