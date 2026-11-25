import { useEffect, useMemo, useRef, useState } from 'react';
import { Animated, Easing, Text, View, useWindowDimensions } from 'react-native';
import { colors } from '@/shared/theme';
import { formatCurrency } from '@/shared/utils/utils';
import { bg, themedStyles } from '@/shared/theme/adapt';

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
    // Until the cart has loaded there is nothing to compare against.
    if (!ready) return;
    const before = previous.current;
    previous.current = savings;
    if (before === null) return;
    if (savings > 0.009 && savings > before + 0.009) setBurst((n) => n + 1);
  }, [savings, ready]);

  return burst;
}

const CONFETTI_COLORS = [
  colors.food[600],
  colors.grocery[500],
  colors.brand[500],
  colors.zGreen,
  '#a855f7',
  '#ec4899',
  '#22d3ee',
];

const PIECES = 36;
const DURATION_MS = 2200;

interface Piece {
  x: number;
  drift: number;
  fall: number;
  delay: number;
  spin: number;
  size: number;
  color: string;
  shape: 'rect' | 'dot' | 'streamer';
}

/** Deterministic pseudo-random so each burst looks different but renders stably. */
function rand(seed: number): number {
  const v = Math.sin(seed * 9301 + 49297) * 233280;
  return v - Math.floor(v);
}

/**
 * Short confetti burst over the cart (pure RN Animated, no extra library).
 * Mount it in the screen overlay; it plays once per `burstKey` change and
 * never takes touches.
 */
export function ConfettiBurst({ burstKey }: { burstKey: number }) {
  const { width, height } = useWindowDimensions();
  const progress = useRef(new Animated.Value(0)).current;
  const [visible, setVisible] = useState(false);

  const pieces = useMemo<Piece[]>(() => {
    if (burstKey <= 0) return [];
    return Array.from({ length: PIECES }, (_, i) => {
      const r = (k: number) => rand(burstKey * 1000 + i * 17 + k);
      const shapeRoll = r(7);
      return {
        x: r(1) * width,
        drift: (r(2) - 0.5) * 160,
        fall: height * (0.45 + r(3) * 0.45),
        delay: r(4) * 0.25,
        spin: (r(5) - 0.5) * 900,
        size: 6 + r(6) * 7,
        color: CONFETTI_COLORS[i % CONFETTI_COLORS.length],
        shape: shapeRoll < 0.5 ? 'rect' : shapeRoll < 0.8 ? 'dot' : 'streamer',
      };
    });
  }, [burstKey, width, height]);

  useEffect(() => {
    if (burstKey <= 0) return;
    setVisible(true);
    progress.setValue(0);
    const anim = Animated.timing(progress, {
      toValue: 1,
      duration: DURATION_MS,
      easing: Easing.out(Easing.quad),
      useNativeDriver: true,
    });
    anim.start();
    // Unmount the layer on a timer rather than on the animation callback, so
    // it also clears when the native driver finishes early or is skipped.
    const hide = setTimeout(() => setVisible(false), DURATION_MS + 150);
    return () => {
      anim.stop();
      clearTimeout(hide);
    };
  }, [burstKey, progress]);

  if (!visible || pieces.length === 0) return null;

  return (
    <View pointerEvents="none" style={[styles.layer, { width, height }]} testID="coupon-confetti">
      {pieces.map((p, i) => {
        const start = p.delay;
        const local = progress.interpolate({
          inputRange: [0, start, 1],
          outputRange: [0, 0, 1],
          extrapolate: 'clamp',
        });
        const translateY = local.interpolate({ inputRange: [0, 1], outputRange: [-30, p.fall] });
        const translateX = local.interpolate({ inputRange: [0, 1], outputRange: [0, p.drift] });
        const rotate = local.interpolate({ inputRange: [0, 1], outputRange: ['0deg', `${p.spin}deg`] });
        const opacity = local.interpolate({ inputRange: [0, 0.05, 0.75, 1], outputRange: [0, 1, 1, 0] });
        const dims =
          p.shape === 'dot'
            ? { width: p.size, height: p.size, borderRadius: p.size / 2 }
            : p.shape === 'streamer'
              ? { width: 3, height: p.size * 2.4, borderRadius: 2 }
              : { width: p.size, height: p.size * 0.6, borderRadius: 1 };
        return (
          <Animated.View
            key={i}
            style={[
              styles.piece,
              dims,
              { left: p.x, backgroundColor: bg(p.color), opacity, transform: [{ translateX }, { translateY }, { rotate }] },
            ]}
          />
        );
      })}
    </View>
  );
}

/**
 * "You saved ₹X on this order 🎉" strip at the top of the cart. Stays for as
 * long as the coupon / Gold saving applies; pops in when the saving changes.
 */
export function SavingsBanner({ savings, burstKey }: { savings: number; burstKey: number }) {
  const scale = useRef(new Animated.Value(1)).current;

  useEffect(() => {
    if (burstKey <= 0) return;
    scale.setValue(0.92);
    Animated.spring(scale, { toValue: 1, friction: 4, tension: 140, useNativeDriver: true }).start();
  }, [burstKey, scale]);

  if (savings <= 0) return null;

  return (
    <Animated.View style={[styles.banner, { transform: [{ scale }] }]} accessibilityRole="summary">
      <Text style={styles.bannerText}>
        You saved {formatCurrency(savings)} on this order 🎉
      </Text>
    </Animated.View>
  );
}

const styles = themedStyles({
  layer: {
    position: 'absolute',
    top: 0,
    left: 0,
    overflow: 'hidden',
  },
  piece: {
    position: 'absolute',
    top: 0,
  },
  banner: {
    flexDirection: 'row',
    alignItems: 'center',
    borderRadius: 14,
    backgroundColor: colors.brand[50],
    borderWidth: 1,
    borderColor: colors.brand[100],
    paddingHorizontal: 14,
    paddingVertical: 11,
  },
  bannerText: {
    flex: 1,
    fontFamily: 'Outfit_700Bold',
    fontSize: 14,
    color: colors.brand[700],
  },
});
