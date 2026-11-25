import { useEffect, useMemo, useRef, useState, type CSSProperties } from 'react';
import { createPortal } from 'react-dom';
import { formatCurrency } from '@/shared/utils/utils';

/** What the cart saves the customer: coupon discount plus the Vooket Gold saving. */
export function cartSavings(cart: { discount?: string | null; gold_discount?: string | null } | null | undefined): number {
  if (!cart) return 0;
  const coupon = parseFloat(cart.discount ?? '0') || 0;
  const gold = parseFloat(cart.gold_discount ?? '0') || 0;
  return Math.max(0, coupon + gold);
}

/**
 * Everything the "You saved" banner counts: coupon + Gold + the customer rank
 * member discount. The confetti still keys off cartSavings (coupon / Gold) so a
 * rank discount growing with the basket does not celebrate on every item add.
 */
export function cartBannerSavings(
  cart: { discount?: string | null; gold_discount?: string | null; rank_discount?: string | null } | null | undefined,
): number {
  if (!cart) return 0;
  const rank = parseFloat(cart.rank_discount ?? '0') || 0;
  return Math.max(0, cartSavings(cart) + rank);
}

/**
 * Returns a counter that increases every time the saving goes up while the
 * cart is open (a coupon was applied, or Gold kicked in). The first value seen
 * once the cart has loaded never celebrates, so re-opening a cart with an old
 * coupon is quiet.
 */
export function useSavingsCelebration(savings: number, ready = true): number {
  const previous = useRef<number | null>(null);
  const [burst, setBurst] = useState(0);

  useEffect(() => {
    if (!ready) return;
    const before = previous.current;
    previous.current = savings;
    if (before === null) return;
    if (savings > 0.009 && savings > before + 0.009) setBurst((n) => n + 1);
  }, [savings, ready]);

  return burst;
}

const CONFETTI_COLORS = ['#e23242', '#f5b921', '#3386ff', '#05893e', '#a855f7', '#ec4899', '#22d3ee'];
const PIECES = 42;
const DURATION_MS = 2200;

function rand(seed: number): number {
  const v = Math.sin(seed * 9301 + 49297) * 233280;
  return v - Math.floor(v);
}

/**
 * Short confetti burst over the page (CSS keyframes `vk-confetti-fall`, no
 * library). Plays once per `burstKey` change, never takes clicks and is
 * hidden for people who prefer reduced motion.
 */
export function ConfettiBurst({ burstKey }: { burstKey: number }) {
  const [visible, setVisible] = useState(false);

  useEffect(() => {
    if (burstKey <= 0) return;
    setVisible(true);
    const hide = window.setTimeout(() => setVisible(false), DURATION_MS + 400);
    return () => window.clearTimeout(hide);
  }, [burstKey]);

  const pieces = useMemo(() => {
    if (burstKey <= 0) return [];
    return Array.from({ length: PIECES }, (_, i) => {
      const r = (k: number) => rand(burstKey * 1000 + i * 17 + k);
      const size = 6 + r(6) * 7;
      const shape = r(7);
      const style: CSSProperties & Record<`--${string}`, string> = {
        left: `${r(1) * 100}%`,
        top: 0,
        width: shape > 0.8 ? 3 : size,
        height: shape > 0.8 ? size * 2.4 : shape > 0.5 ? size : size * 0.6,
        borderRadius: shape > 0.5 && shape <= 0.8 ? '9999px' : '2px',
        backgroundColor: CONFETTI_COLORS[i % CONFETTI_COLORS.length],
        animation: `vk-confetti-fall ${DURATION_MS}ms cubic-bezier(0.2, 0.6, 0.4, 1) ${Math.round(r(4) * 350)}ms forwards`,
        opacity: 0,
        '--confetti-x': `${Math.round((r(2) - 0.5) * 220)}px`,
        '--confetti-y': `${Math.round(45 + r(3) * 45)}vh`,
        '--confetti-r': `${Math.round((r(5) - 0.5) * 1080)}deg`,
      };
      return style;
    });
  }, [burstKey]);

  if (!visible || pieces.length === 0 || typeof document === 'undefined') return null;

  return createPortal(
    <div aria-hidden className="vk-confetti-layer pointer-events-none fixed inset-0 z-[70] overflow-hidden" data-testid="coupon-confetti">
      {pieces.map((style, i) => (
        <span key={`${burstKey}-${i}`} className="absolute block" style={style} />
      ))}
    </div>,
    document.body
  );
}

/**
 * "You saved ₹X on this order 🎉" strip at the top of the cart. Stays for as
 * long as the coupon / Gold saving applies and pops when the saving changes.
 */
export function SavingsBanner({ savings, burstKey }: { savings: number; burstKey: number }) {
  if (savings <= 0) return null;
  return (
    <p
      key={burstKey}
      role="status"
      className="flex items-center gap-2 rounded-xl border border-brand-100 bg-brand-50 px-3.5 py-2.5 text-[13px] font-bold text-brand-700 animate-pop"
    >
      You saved {formatCurrency(savings)} on this order <span aria-hidden>🎉</span>
    </p>
  );
}
