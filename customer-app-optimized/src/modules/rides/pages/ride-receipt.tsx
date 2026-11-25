import { useQuery } from '@tanstack/react-query';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { Pressable, ScrollView, Share, Text, View } from 'react-native';
import { ArrowLeft, MapPin, Navigation, RefreshCw, Share2, XCircle } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { Loader as Spinner } from '@/shared/components/ui/primitives';
import { formatCurrency } from '@/shared/utils/utils';
import { colors, withAlpha } from '@/modules/rides/styles/theme';
import type { Ride, RideReceipt } from '@/shared/types/models';
import { fg, themedStyles } from '@/shared/theme/adapt';

type Amount = number | string | null | undefined;

const num = (v: Amount): number => {
  const n = typeof v === 'number' ? v : parseFloat(v ?? '');
  return Number.isFinite(n) ? n : 0;
};

/** Builds a receipt from the ride itself when the receipt endpoint is unavailable. */
function receiptFromRide(ride: Ride): RideReceipt {
  const r = ride as Ride & { tax_amount?: string | null };
  return {
    ride,
    fare_breakdown: {
      base: num(ride.base_fare) + num(ride.booking_fee) + num(ride.platform_fee),
      distance: ride.distance_charge,
      time: ride.time_charge,
      surge: ride.surge_amount ?? 0,
      tax: r.tax_amount ?? 0,
      discount: ride.discount_amount ?? 0,
      total: ride.final_fare ?? ride.estimated_fare,
    },
    payment: { method: ride.payment_method, status: ride.payment_status },
    driver: ride.driver
      ? { name: ride.driver.name ?? ride.driver.user?.name ?? null, vehicle: ride.vehicle_type?.name ?? null }
      : null,
    pickup: { address: ride.pickup_address },
    drop: { address: ride.destination_address },
    distance_km: ride.distance_km,
    duration_min: ride.duration_min,
  };
}

function addressOf(v: RideReceipt['pickup']): string | null {
  if (!v) return null;
  return typeof v === 'string' ? v : v.address ?? null;
}

function vehicleOf(v: NonNullable<RideReceipt['driver']>['vehicle']): string | null {
  if (!v) return null;
  if (typeof v === 'string') return v;
  return [v.model ?? v.type, v.number].filter(Boolean).join(' · ') || null;
}

function titleCase(v: string | null | undefined): string {
  if (!v) return '—';
  return v.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

export default function RideReceiptScreen() {
  const params = useLocalSearchParams<{ id?: string }>();
  const rideId = Number(params.id);
  const router = useRouter();

  const query = useQuery({
    queryKey: ['ride-receipt', rideId],
    enabled: Number.isFinite(rideId) && rideId > 0,
    retry: false,
    queryFn: async (): Promise<RideReceipt> => {
      try {
        return await repositories.rides.getReceipt(rideId);
      } catch {
        // Older backends have no receipt endpoint yet — fall back to the ride.
        return receiptFromRide(await repositories.rides.getRide(rideId));
      }
    },
  });

  const header = <AppHeader variant="dark" title="Ride receipt" />;

  if (!query.data) {
    return (
      <Screen header={header}>
        {query.isError ? (
          <View style={styles.center}>
            <XCircle size={40} color={fg(colors.danger)} />
            <Text style={styles.title}>Receipt unavailable</Text>
            <Pressable style={styles.retryBtn} onPress={() => void query.refetch()}>
              <RefreshCw size={16} color={fg('#fff')} />
              <Text style={styles.retryText}>Try again</Text>
            </Pressable>
          </View>
        ) : (
          <Spinner label="Loading receipt…" />
        )}
      </Screen>
    );
  }

  const receipt = query.data;
  const fb = receipt.fare_breakdown ?? ({} as RideReceipt['fare_breakdown']);
  const ride = receipt.ride;
  const pickup = addressOf(receipt.pickup) ?? ride.pickup_address ?? 'Pickup';
  const drop = addressOf(receipt.drop) ?? ride.destination_address ?? 'Drop';
  const total = num(fb.total);
  const when = ride.completed_at ?? ride.trip_completed_at ?? ride.requested_at ?? ride.created_at;
  const vehicleTypeName = typeof ride.vehicle_type === 'string' ? ride.vehicle_type : ride.vehicle_type?.name ?? null;
  const vehicle = receipt.driver ? vehicleOf(receipt.driver.vehicle) : null;

  const lines: { label: string; value: Amount; negative?: boolean }[] = [
    { label: 'Base fare', value: fb.base },
    { label: 'Distance charge', value: fb.distance },
    { label: 'Time charge', value: fb.time },
    { label: 'Surge', value: fb.surge },
    { label: 'Night charge', value: fb.night ?? null },
    { label: 'Waiting charge', value: fb.waiting ?? null },
    { label: 'Booking & platform fee', value: fb.fees ?? null },
    { label: 'Tip', value: fb.tip ?? null },
    { label: 'Taxes', value: fb.tax },
    { label: 'Discount', value: fb.discount, negative: true },
  ];

  const onShare = () => {
    const text = [
      `Ride ${ride.ride_number ?? `#${ride.id}`}`,
      when ? new Date(when).toLocaleString('en-IN') : null,
      `${pickup} → ${drop}`,
      `Total: ${formatCurrency(total)}`,
      `Paid via ${titleCase(receipt.payment?.method)}`,
    ]
      .filter(Boolean)
      .join('\n');
    void Share.share({ message: text }).catch(() => {});
  };

  return (
    <Screen header={header}>
      <ScrollView contentContainerStyle={styles.content} showsVerticalScrollIndicator={false}>
        <View style={styles.topRow}>
          <Pressable style={styles.backRow} onPress={() => router.back()} hitSlop={6}>
            <ArrowLeft size={16} color={fg(colors.brand[700])} />
            <Text style={styles.backText}>Back</Text>
          </Pressable>
          <Pressable style={styles.backRow} onPress={onShare} hitSlop={6} accessibilityLabel="Share receipt">
            <Share2 size={16} color={fg(colors.brand[700])} />
            <Text style={styles.backText}>Share</Text>
          </Pressable>
        </View>

        <View style={styles.card}>
          <Text style={styles.muted}>{ride.ride_number ?? `Ride #${ride.id}`}</Text>
          <Text style={styles.total}>{formatCurrency(total)}</Text>
          {when && <Text style={styles.muted}>{new Date(when).toLocaleString('en-IN')}</Text>}
          <View style={styles.metaRow}>
            {receipt.distance_km != null && <Text style={styles.chip}>{num(receipt.distance_km).toFixed(1)} km</Text>}
            {receipt.duration_min != null && <Text style={styles.chip}>{Math.round(num(receipt.duration_min))} min</Text>}
            {vehicleTypeName && <Text style={styles.chip}>{vehicleTypeName}</Text>}
          </View>
        </View>

        <View style={styles.card}>
          <View style={styles.routeRow}>
            <MapPin size={16} color={fg(colors.success)} />
            <Text style={styles.routeText}>{pickup}</Text>
          </View>
          <View style={styles.routeRow}>
            <Navigation size={16} color={fg(colors.accent[500])} />
            <Text style={styles.routeText}>{drop}</Text>
          </View>
        </View>

        <View style={styles.card}>
          <Text style={styles.cardTitle}>Fare breakdown</Text>
          {lines
            .filter((l) => num(l.value) !== 0 || l.label === 'Base fare')
            .map((l) => (
              <View key={l.label} style={styles.line}>
                <Text style={styles.lineLabel}>{l.label}</Text>
                <Text style={[styles.lineValue, l.negative && { color: fg(colors.success) }]}>
                  {l.negative ? '−' : ''}
                  {formatCurrency(Math.abs(num(l.value)))}
                </Text>
              </View>
            ))}
          <View style={[styles.line, styles.totalLine]}>
            <Text style={styles.totalLabel}>Total</Text>
            <Text style={styles.totalLabel}>{formatCurrency(total)}</Text>
          </View>
        </View>

        <View style={styles.card}>
          <Text style={styles.cardTitle}>Payment</Text>
          <View style={styles.line}>
            <Text style={styles.lineLabel}>Method</Text>
            <Text style={styles.lineValue}>{titleCase(receipt.payment?.method ?? ride.payment_method)}</Text>
          </View>
          <View style={styles.line}>
            <Text style={styles.lineLabel}>Status</Text>
            <Text style={styles.lineValue}>{titleCase(receipt.payment?.status ?? ride.payment_status)}</Text>
          </View>
        </View>

        {receipt.driver && (
          <View style={styles.card}>
            <Text style={styles.cardTitle}>Driver</Text>
            <Text style={styles.lineValue}>{receipt.driver.name ?? 'Your driver'}</Text>
            {vehicle && <Text style={styles.muted}>{vehicle}</Text>}
          </View>
        )}
      </ScrollView>
    </Screen>
  );
}

const styles = themedStyles({
  content: { padding: 16, gap: 12, paddingBottom: 40 },
  center: { alignItems: 'center', gap: 12, paddingVertical: 48 },
  title: { fontSize: 16, fontWeight: '800', color: colors.ink[900] },
  retryBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: colors.brand[600],
    borderRadius: 12,
    paddingHorizontal: 16,
    paddingVertical: 10,
  },
  retryText: { color: '#fff', fontWeight: '700' },
  topRow: { flexDirection: 'row', justifyContent: 'space-between' },
  backRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  backText: { color: colors.brand[700], fontWeight: '700', fontSize: 13 },
  card: {
    backgroundColor: '#fff',
    borderRadius: 18,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    padding: 16,
    gap: 8,
  },
  cardTitle: { fontSize: 14, fontWeight: '800', color: colors.ink[900], marginBottom: 4 },
  muted: { fontSize: 12, color: colors.neutral[500] },
  total: { fontSize: 30, fontWeight: '900', color: colors.ink[900] },
  metaRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 4 },
  chip: {
    fontSize: 11,
    fontWeight: '700',
    color: colors.brand[700],
    backgroundColor: withAlpha(colors.brand[600], 0.08),
    borderRadius: 999,
    paddingHorizontal: 10,
    paddingVertical: 4,
    overflow: 'hidden',
  },
  routeRow: { flexDirection: 'row', alignItems: 'flex-start', gap: 10 },
  routeText: { flex: 1, fontSize: 13, color: colors.ink[900] },
  line: { flexDirection: 'row', justifyContent: 'space-between' },
  lineLabel: { fontSize: 13, color: colors.neutral[500] },
  lineValue: { fontSize: 13, fontWeight: '600', color: colors.ink[900] },
  totalLine: { borderTopWidth: 1, borderTopColor: colors.neutral[100], paddingTop: 10, marginTop: 4 },
  totalLabel: { fontSize: 15, fontWeight: '800', color: colors.ink[900] },
});
