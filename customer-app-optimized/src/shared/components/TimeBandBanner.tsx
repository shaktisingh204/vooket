import { Text, View } from 'react-native';
import { themedStyles } from '@/shared/theme/adapt';

/**
 * Payload for a zone's currently-active time band (R4-1). Mirrors the shape
 * {@link ../../../backend/app/Services/Maps/ZoneTimeBandService.php} exposes
 * through the serviceability APIs.
 */
export interface TimeBandBannerPayload {
  label: string | null;
  ends_at: string | null;
  cod_enabled: boolean;
  online_enabled: boolean;
}

interface TimeBandBannerProps {
  /**
   * The band currently in force for the customer's zone + service. Pass
   * `null`/`undefined` when the serviceability response reports no band — the
   * component then renders nothing.
   *
   * The UI squad wires this one-line JSX into the Food and Grocery home
   * screens next to the serviceability notice:
   *
   * ```tsx
   * <TimeBandBanner timeBand={serviceability?.time_band ?? null} />
   * ```
   */
  timeBand: TimeBandBannerPayload | null | undefined;
}

/**
 * Yellow banner surfaced when the customer's zone has a time-of-day band
 * active that narrows the delivery radius or blocks a payment method. It is
 * purely presentational: callers decide where it sits in the layout.
 */
export function TimeBandBanner({ timeBand }: TimeBandBannerProps) {
  if (!timeBand) return null;

  const label = timeBand.label ?? 'Zone restricted';
  const endsAt = timeBand.ends_at;
  const headline = endsAt ? `${label} until ${endsAt}` : label;

  const restrictions: string[] = [];
  if (!timeBand.cod_enabled) restrictions.push('Cash on delivery is unavailable.');
  if (!timeBand.online_enabled) restrictions.push('Online payment is unavailable.');

  return (
    <View style={styles.banner} accessibilityRole="alert">
      <Text style={styles.bannerTitle}>{headline}</Text>
      {restrictions.length > 0 && (
        <Text style={styles.bannerText}>{restrictions.join(' ')}</Text>
      )}
    </View>
  );
}

export default TimeBandBanner;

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
