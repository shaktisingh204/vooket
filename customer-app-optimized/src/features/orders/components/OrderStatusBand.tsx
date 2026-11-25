import { ActivityIndicator, Pressable, Text, View } from 'react-native';
import { RefreshCw } from 'lucide-react-native';
import { colors } from '@/shared/theme';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

interface OrderStatusBandProps {
  tone: 'brand' | 'food' | 'grocery';
  restaurantName: string;
  title: string;
  subtitle: string;
  /** Real, backend-derived ETA copy (e.g. "~12 min"); omitted when unknown. */
  etaLabel?: string | null;
  refreshing?: boolean;
  onRefresh?: () => void;
}

/** Band colours per service: Food red, Grocery gold (dark text), brand blue. */
export function bandColors(tone: 'brand' | 'food' | 'grocery') {
  if (tone === 'grocery') {
    return { bg: colors.grocery[500], fg: colors.ink[900], muted: 'rgba(23,20,15,0.65)', chip: 'rgba(23,20,15,0.10)' };
  }
  if (tone === 'food') {
    return { bg: colors.food[600], fg: '#fff', muted: 'rgba(255,255,255,0.75)', chip: 'rgba(0,0,0,0.16)' };
  }
  return { bg: colors.brand[600], fg: '#fff', muted: 'rgba(255,255,255,0.75)', chip: 'rgba(0,0,0,0.16)' };
}

/**
 * Status header band at the top of the order tracking screen. It continues
 * the service-coloured app header above it, so the two read as one band:
 * outlet name, the short live status ("Preparing your order", "On the way"),
 * a one-line explanation with a refresh control, and the live ETA when the
 * backend has one.
 */
export function OrderStatusBand({ tone, restaurantName, title, subtitle, etaLabel, refreshing = false, onRefresh }: OrderStatusBandProps) {
  const c = bandColors(tone);

  return (
    <View style={[styles.wrap, { backgroundColor: bg(c.bg) }]}>
      <Text style={[styles.outlet, { color: fg(c.muted) }]} numberOfLines={1}>
        {restaurantName}
      </Text>
      <Text style={[styles.title, { color: fg(c.fg) }]} numberOfLines={2} accessibilityRole="header">
        {title}
      </Text>
      <View style={styles.row}>
        <View style={[styles.subtitlePill, { backgroundColor: bg(c.chip) }]}>
          <Text style={[styles.subtitle, { color: fg(c.fg) }]} numberOfLines={1}>
            {subtitle}
          </Text>
        </View>
        {onRefresh ? (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Refresh order status"
            onPress={onRefresh}
            disabled={refreshing}
            hitSlop={6}
            style={[styles.refresh, { backgroundColor: bg(c.chip) }]}
          >
            {refreshing ? <ActivityIndicator size="small" color={fg(c.fg)} /> : <RefreshCw size={16} color={fg(c.fg)} />}
          </Pressable>
        ) : null}
      </View>
      {etaLabel ? (
        <View style={styles.etaPill}>
          <Text style={[styles.etaText, { color: fg(tone === 'grocery' ? colors.grocery[800] : tone === 'food' ? colors.food[700] : colors.brand[700]) }]}>
            Arriving in {etaLabel}
          </Text>
        </View>
      ) : null}
    </View>
  );
}

const styles = themedStyles({
  wrap: {
    width: '100%',
    paddingHorizontal: 16,
    paddingTop: 6,
    paddingBottom: 16,
    alignItems: 'center',
    gap: 8,
  },
  outlet: {
    fontFamily: 'Outfit_600SemiBold',
    fontSize: 13,
  },
  title: {
    fontFamily: 'Outfit_800ExtraBold',
    fontSize: 22,
    textAlign: 'center',
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'stretch',
    gap: 8,
  },
  subtitlePill: {
    flex: 1,
    minHeight: 38,
    borderRadius: 12,
    paddingHorizontal: 12,
    alignItems: 'center',
    justifyContent: 'center',
  },
  subtitle: {
    fontFamily: 'Outfit_500Medium',
    fontSize: 13,
    textAlign: 'center',
  },
  refresh: {
    width: 38,
    height: 38,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
  },
  etaPill: {
    borderRadius: 999,
    backgroundColor: '#fff',
    paddingHorizontal: 14,
    paddingVertical: 5,
  },
  etaText: {
    fontFamily: 'Outfit_800ExtraBold',
    fontSize: 13,
  },
});
