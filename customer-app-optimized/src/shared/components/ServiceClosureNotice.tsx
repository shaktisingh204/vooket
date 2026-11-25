import { Text, View } from 'react-native';
import { EmptyState } from '@/shared/components/ui/primitives';
import type { ServiceClosure } from '@/shared/types/api';
import { themedStyles } from '@/shared/theme/adapt';

/**
 * Closed state for a service an admin has temporarily paused in the
 * customer's zone (riot, festival, bad weather...). The backend refuses cart,
 * checkout, order and ride requests while the pause is active; this only
 * explains why and when the service is expected back.
 *
 * `variant="page"` replaces a listing; `variant="banner"` sits at the top of
 * the cart / checkout.
 */
export function ServiceClosureNotice({
  closure,
  variant = 'page',
  onChangeLocation,
}: {
  closure?: ServiceClosure | null;
  variant?: 'page' | 'banner';
  onChangeLocation?: () => void;
}) {
  if (!closure) return null;

  const note = closure.message && closure.reason_code !== 'other' ? closure.message : null;

  if (variant === 'banner') {
    return (
      <View style={styles.banner} accessibilityRole="alert">
        <Text style={styles.bannerTitle}>{closure.customer_message}</Text>
        <Text style={styles.bannerText}>
          {note ? `${note} ` : ''}
          {"You can't place this order until the service is back."}
        </Text>
      </View>
    );
  }

  return (
    <EmptyState
      title="Temporarily unavailable in your area"
      message={note ? `${closure.customer_message}\n${note}` : closure.customer_message}
      actionLabel={onChangeLocation ? 'Change location' : undefined}
      onAction={onChangeLocation}
    />
  );
}

const styles = themedStyles({
  banner: {
    backgroundColor: '#fffbeb',
    borderColor: '#fcd34d',
    borderWidth: 1,
    borderRadius: 14,
    paddingHorizontal: 14,
    paddingVertical: 12,
    marginBottom: 12,
  },
  bannerTitle: { color: '#78350f', fontSize: 14, fontWeight: '700' },
  bannerText: { color: '#92400e', fontSize: 12, marginTop: 2 },
});
