import { useEffect, useRef } from 'react';
import { Animated, Easing, Pressable, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { Bike, Car, CarTaxiFront, ChevronRight } from 'lucide-react-native';
import { ViewCartBar } from '@/shared/components/cards';
import { ProductImage } from '@/shared/components/ui/ProductImage';
import { pickActiveOrder, trackingRoute, useActiveOrders } from '@/shared/hooks/useActiveOrders';
import { colors } from '@/shared/theme';
import type { ActiveOrderCard as ActiveOrder } from '@/shared/types/models';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

type HomeService = 'food' | 'grocery' | 'rides';

function rideIcon(code?: string | null) {
  if (code === 'bike') return Bike;
  if (code === 'auto') return CarTaxiFront;
  return Car;
}

/** A soft pulsing dot that reads as "live". */
function LiveDot() {
  const scale = useRef(new Animated.Value(1)).current;
  const halo = useRef(new Animated.Value(1)).current;

  useEffect(() => {
    const curve = Easing.inOut(Easing.quad);
    const loop = Animated.loop(
      Animated.sequence([
        Animated.timing(scale, { toValue: 1.25, duration: 550, easing: curve, useNativeDriver: true }),
        Animated.timing(scale, { toValue: 1, duration: 550, easing: curve, useNativeDriver: true }),
      ])
    );
    const haloLoop = Animated.loop(
      Animated.sequence([
        Animated.timing(halo, { toValue: 2.2, duration: 1100, easing: curve, useNativeDriver: true }),
        Animated.timing(halo, { toValue: 1, duration: 0, useNativeDriver: true }),
      ])
    );
    loop.start();
    haloLoop.start();
    return () => {
      loop.stop();
      haloLoop.stop();
    };
  }, [scale, halo]);

  return (
    <View style={styles.liveDotWrap}>
      <Animated.View style={[styles.liveHalo, { transform: [{ scale: halo }] }]} />
      <Animated.View style={[styles.liveDot, { transform: [{ scale }] }]} />
    </View>
  );
}

/**
 * Floating "Track order" card for a live order or ride: thumbnail, outlet name,
 * the API's status line and a button that opens tracking.
 */
export function ActiveOrderCard({ order, more = 0 }: { order: ActiveOrder; more?: number }) {
  const router = useRouter();
  const open = () => router.push(trackingRoute(order) as never);
  const isRide = order.kind === 'ride';
  const RideIcon = rideIcon(order.vehicle_code);
  const accent = order.kind === 'grocery' ? colors.grocery[700] : isRide ? colors.brand[600] : colors.food[600];

  return (
    <Pressable
      onPress={open}
      style={({ pressed }) => [styles.card, pressed && { opacity: 0.95 }]}
      accessibilityRole="button"
      accessibilityLabel={`${order.title}, ${order.status_text}. Track ${isRide ? 'ride' : 'order'}`}
      testID="active-order-card"
    >
      <View style={styles.thumb}>
        {isRide ? (
          <View style={[styles.thumbIcon, { backgroundColor: bg(colors.brand[50]) }]}>
            <RideIcon size={22} color={fg(colors.brand[600])} />
          </View>
        ) : order.image ? (
          <ProductImage src={order.image} style={styles.thumbImg} rounded={false} />
        ) : (
          <View style={[styles.thumbIcon, { backgroundColor: bg(colors.food[50]) }]}>
            <Text style={[styles.thumbInitial, { color: fg(accent) }]}>{order.title.slice(0, 1).toUpperCase()}</Text>
          </View>
        )}
      </View>

      <View style={styles.body}>
        <Text style={styles.title} numberOfLines={1}>
          {order.title}
        </Text>
        <View style={styles.statusRow}>
          <LiveDot />
          <Text style={styles.status} numberOfLines={1}>
            {order.status_text}
          </Text>
        </View>
        {more > 0 ? <Text style={styles.more}>+{more} more in progress</Text> : null}
      </View>

      <Pressable
        onPress={open}
        style={({ pressed }) => [
          styles.trackBtn,
          { backgroundColor: bg(accent) },
          pressed && { transform: [{ scale: 0.97 }], opacity: 0.94 },
        ]}
      >
        <Text style={styles.trackText}>{isRide ? 'Track ride' : 'Track order'}</Text>
        <ChevronRight size={16} color={fg('#fff')} />
      </Pressable>
    </Pressable>
  );
}

/**
 * Everything that floats above the home bottom navigation: the existing
 * "View cart" pill (Food / Grocery) stacked above the live order card, so the
 * two never overlap. Renders nothing when there is no cart and nothing live.
 */
export function HomeDock({ service }: { service: HomeService }) {
  const { data } = useActiveOrders();
  const active = pickActiveOrder(data, service);

  return (
    <View style={styles.dock} pointerEvents="box-none">
      {service !== 'rides' ? <ViewCartBar type={service} /> : null}
      {active ? <ActiveOrderCard order={active.card} more={active.more} /> : null}
    </View>
  );
}

const styles = themedStyles({
  dock: {
    gap: 8,
  },
  card: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    padding: 10,
    borderRadius: 18,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: colors.neutral[100],
    shadowColor: '#000',
    shadowOpacity: 0.14,
    shadowRadius: 14,
    shadowOffset: { width: 0, height: 6 },
    elevation: 8,
  },
  thumb: {
    width: 46,
    height: 46,
    borderRadius: 12,
    overflow: 'hidden',
  },
  thumbImg: {
    width: '100%',
    height: '100%',
  },
  thumbIcon: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
  thumbInitial: {
    fontSize: 18,
    fontWeight: '800',
  },
  body: {
    flex: 1,
    minWidth: 0,
  },
  title: {
    fontSize: 14,
    fontWeight: '800',
    color: colors.ink[900],
  },
  statusRow: {
    marginTop: 2,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
  },
  liveDotWrap: {
    width: 7,
    height: 7,
    alignItems: 'center',
    justifyContent: 'center',
  },
  liveDot: {
    width: 7,
    height: 7,
    borderRadius: 4,
    backgroundColor: colors.success,
  },
  liveHalo: {
    position: 'absolute',
    width: 7,
    height: 7,
    borderRadius: 4,
    backgroundColor: colors.success,
    opacity: 0.18,
  },
  status: {
    flexShrink: 1,
    fontSize: 12,
    fontWeight: '600',
    color: colors.neutral[700],
  },
  more: {
    marginTop: 2,
    fontSize: 11,
    color: colors.neutral[400],
  },
  trackBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    borderRadius: 999,
    paddingHorizontal: 14,
    paddingVertical: 10,
  },
  trackText: {
    color: '#fff',
    fontSize: 13,
    fontWeight: '800',
  },
});
