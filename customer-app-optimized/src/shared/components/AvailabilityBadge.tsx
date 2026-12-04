import { StyleSheet, Text, View, type ViewStyle, type StyleProp } from 'react-native';
import { Clock } from 'lucide-react-native';
import { colors } from '@/shared/theme';
import { bg, bd, fg } from '@/shared/theme/adapt';

/**
 * "Available at HH:mm" pill (R4-5).
 *
 * The backend evaluates a product's scheduled availability windows and
 * either emits `product.availability.next_available_at` on
 * `/food/products/{id}` or `product.next_available_at` on the grocery
 * detail/listings. When either is set the item is out of its window — the
 * card renders this stateless pill so the shopper knows when it returns
 * instead of seeing a generic "unavailable".
 */
export interface AvailabilityBadgeProps {
  /** The shape food/productDetail returns under `product.availability`. */
  availability?: {
    available?: boolean;
    next_available_at?: string | null;
    reason?: string | null;
  } | null;
  /** Flat form the grocery listings surface alongside `in_stock`. */
  next_available_at?: string | null;
  style?: StyleProp<ViewStyle>;
}

function formatWhen(iso: string): string {
  const when = new Date(iso);
  if (Number.isNaN(when.getTime())) {
    return '';
  }

  const now = new Date();
  const sameDay =
    when.getFullYear() === now.getFullYear() &&
    when.getMonth() === now.getMonth() &&
    when.getDate() === now.getDate();

  const time = when.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  if (sameDay) {
    return `Available at ${time}`;
  }

  const day = when.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' });
  return `Available ${day} at ${time}`;
}

export function AvailabilityBadge({ availability, next_available_at, style }: AvailabilityBadgeProps) {
  const iso = availability?.next_available_at ?? next_available_at ?? null;
  if (!iso) {
    return null;
  }

  const label = formatWhen(iso);
  if (!label) {
    return null;
  }

  return (
    <View style={[styles.pill, style]}>
      <Clock size={12} color={fg(colors.ink[900])} />
      <Text style={styles.label} numberOfLines={1}>
        {label}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  pill: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    alignSelf: 'flex-start',
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 999,
    backgroundColor: bg(colors.ink[50]),
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: bd(colors.neutral[200]),
  },
  label: {
    color: fg(colors.ink[900]),
    fontSize: 11,
    fontWeight: '600',
  },
});

export default AvailabilityBadge;
