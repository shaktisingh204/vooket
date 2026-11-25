/**
 * Decorative Odisha line-art in Vooket pink: a Kalinga-style temple spire, a
 * smaller shrine, an arch bridge over the river, palms and birds. Simple
 * vector shapes only; purely decorative.
 */
export function OdishaSkyline({ className, opacity = 0.35 }: { className?: string; opacity?: number }) {
  return (
    <svg viewBox="0 0 360 90" className={className} aria-hidden="true" focusable="false">
      <g
        stroke="currentColor"
        strokeWidth={1.4}
        fill="none"
        opacity={opacity}
        strokeLinecap="round"
        strokeLinejoin="round"
      >
        <line x1={0} y1={86} x2={360} y2={86} />
        <path d="M4 70 L120 70" />
        <path d="M10 70 Q36 40 62 70 Q88 40 114 70" />
        {[22, 36, 50, 74, 88, 102].map((x) => (
          <line key={x} x1={x} y1={70} x2={x} y2={x < 62 ? 52 + Math.abs(36 - x) * 0.9 : 52 + Math.abs(88 - x) * 0.9} />
        ))}
        <line x1={10} y1={70} x2={10} y2={86} />
        <line x1={62} y1={70} x2={62} y2={86} />
        <line x1={114} y1={70} x2={114} y2={86} />
        <path d="M138 86 Q140 70 136 58" />
        <path d="M136 58 Q128 54 122 58 M136 58 Q142 50 150 52 M136 58 Q130 48 124 48 M136 58 Q146 58 150 64" />
        <path d="M330 86 Q332 72 328 62" />
        <path d="M328 62 Q320 58 314 62 M328 62 Q334 54 342 56 M328 62 Q322 52 316 52 M328 62 Q338 62 342 68" />
        <path d="M160 86 L160 66 L196 66 L196 86" />
        <path d="M164 66 Q178 44 192 66" />
        <line x1={178} y1={50} x2={178} y2={42} />
        <path d="M172 86 L172 76 Q178 70 184 76 L184 86" />
        <path d="M208 86 L208 70 L300 70 L300 86" />
        <path d="M222 70 L222 54 Q226 20 254 8 Q282 20 286 54 L286 70" />
        <path d="M232 54 Q236 28 254 18 Q272 28 276 54" />
        <line x1={222} y1={54} x2={286} y2={54} />
        <line x1={226} y1={40} x2={282} y2={40} />
        <line x1={234} y1={26} x2={274} y2={26} />
        <circle cx={254} cy={6} r={3} />
        <line x1={254} y1={3} x2={254} y2={0} />
        <path d="M244 86 L244 76 Q254 66 264 76 L264 86" />
        <path d="M150 20 q4 -4 8 0 q4 -4 8 0" />
        <path d="M172 30 q3 -3 6 0 q3 -3 6 0" />
        <path d="M306 18 q3 -3 6 0 q3 -3 6 0" />
      </g>
    </svg>
  );
}
