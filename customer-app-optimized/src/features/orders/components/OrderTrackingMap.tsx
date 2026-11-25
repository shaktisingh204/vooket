import { Text, View, type StyleProp, type ViewStyle } from 'react-native';
import { Bike, Home, Store } from 'lucide-react-native';
import MapView, { Marker, Polyline, PROVIDER_DEFAULT } from 'react-native-maps';
import { nativeMapsAvailable } from '@/shared/utils/nativeMaps';
import { decodePolyline } from '@/shared/utils/polyline';
import { colors } from '@/shared/theme';
import type { OrderTracking } from '@/shared/types/models';
import { bd, bg, fg, themedStyles } from '@/shared/theme/adapt';
import { mapThemeProps } from '@/shared/theme/mapStyle';

interface OrderTrackingMapProps {
  tracking: OrderTracking;
  mapsApiKey: string | null;
  tone: 'brand' | 'food' | 'grocery';
  /** Sizing/placement is owned by the caller (compact mini-map vs expanded map). */
  style?: StyleProp<ViewStyle>;
  /** Disabled for the compact card so it never steals the card's tap gestures. */
  interactive?: boolean;
}

/**
 * The live-tracking map. Pure renderer with no chrome: the caller decides its
 * size (compact mini-map inside the tracking card, or the expanded full-width
 * map) and owns the expand/collapse affordance. Renders real pickup/drop-off/
 * partner markers and the real route only when valid data exists; otherwise a
 * graceful inline fallback is shown. Never fabricates a location.
 */
export function OrderTrackingMap({ tracking, mapsApiKey, tone, style, interactive = true }: OrderTrackingMapProps) {
  // Service accent for the partner marker and the route line. Grocery uses the
  // darker gold so the line stays legible on the map surface.
  const accent = tone === 'food' ? colors.food[600] : tone === 'grocery' ? colors.grocery[600] : colors.brand[600];

  const pickup =
    tracking.order?.pickup && tracking.order.pickup.latitude !== null
      ? { latitude: tracking.order.pickup.latitude, longitude: tracking.order.pickup.longitude, name: tracking.order.pickup.name }
      : null;
  const drop =
    tracking.order?.dropoff && tracking.order.dropoff.latitude !== null
      ? { latitude: tracking.order.dropoff.latitude, longitude: tracking.order.dropoff.longitude }
      : null;
  const partnerLoc =
    tracking.location && tracking.location.lat !== null && tracking.location.lng !== null
      ? { latitude: tracking.location.lat, longitude: tracking.location.lng }
      : null;
  const routePoints = decodePolyline(tracking.route?.polyline);
  // Without a server route (provider off / idle stage) draw the straight
  // pickup -> drop leg so the customer still sees where the order travels.
  const fallbackLeg = routePoints.length < 2 && pickup && drop ? [pickup, drop] : null;
  const focus = partnerLoc ?? pickup ?? drop;

  if (!mapsApiKey || !focus || !nativeMapsAvailable()) {
    return (
      <View style={[styles.fallback, style]}>
        <Text style={styles.fallbackText}>Live map is unavailable right now.</Text>
      </View>
    );
  }

  return (
    <MapView
      {...mapThemeProps()}
      provider={PROVIDER_DEFAULT}
      style={style}
      initialRegion={{ latitude: focus.latitude, longitude: focus.longitude, latitudeDelta: 0.05, longitudeDelta: 0.05 }}
      scrollEnabled={interactive}
      zoomEnabled={interactive}
      rotateEnabled={interactive}
      pitchEnabled={interactive}
      toolbarEnabled={false}
    >
      {pickup ? (
        <Marker coordinate={pickup} title={pickup.name || 'Restaurant'} tracksViewChanges={false} anchor={{ x: 0.5, y: 0.5 }}>
          <MapPin icon="store" color={fg(colors.ink[900])} />
        </Marker>
      ) : null}
      {drop ? (
        <Marker coordinate={drop} title="Your location" tracksViewChanges={false} anchor={{ x: 0.5, y: 0.5 }}>
          <MapPin icon="home" color={fg(colors.ink[900])} />
        </Marker>
      ) : null}
      {partnerLoc ? (
        <Marker coordinate={partnerLoc} title="Delivery partner" tracksViewChanges={false} anchor={{ x: 0.5, y: 0.5 }}>
          <MapPin icon="partner" color={fg(accent)} filled />
        </Marker>
      ) : null}
      {routePoints.length > 1 ? <Polyline coordinates={routePoints} strokeColor={accent} strokeWidth={4} /> : null}
      {fallbackLeg ? (
        <Polyline
          coordinates={fallbackLeg.map((p) => ({ latitude: p.latitude, longitude: p.longitude }))}
          strokeColor={accent}
          strokeWidth={3}
          lineDashPattern={[8, 6]}
        />
      ) : null}
    </MapView>
  );
}

/** Round white marker badge with the restaurant / home / partner glyph. */
function MapPin({ icon, color, filled = false }: { icon: 'store' | 'home' | 'partner'; color: string; filled?: boolean }) {
  const Icon = icon === 'store' ? Store : icon === 'home' ? Home : Bike;
  return (
    <View style={[styles.pin, filled && { backgroundColor: bg(color), borderColor: bd('#fff') }]}>
      <Icon size={16} color={fg(filled ? '#fff' : color)} />
    </View>
  );
}

const styles = themedStyles({
  pin: {
    width: 34,
    height: 34,
    borderRadius: 12,
    backgroundColor: '#fff',
    borderWidth: 1,
    borderColor: colors.neutral[200],
    alignItems: 'center',
    justifyContent: 'center',
    shadowColor: '#000',
    shadowOpacity: 0.18,
    shadowRadius: 6,
    shadowOffset: { width: 0, height: 2 },
    elevation: 4,
  },
  fallback: {
    minHeight: 120,
    backgroundColor: colors.neutral[100],
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 16,
  },
  fallbackText: {
    fontSize: 13,
    color: colors.neutral[500],
    textAlign: 'center',
  },
});
