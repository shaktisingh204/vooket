import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, Text, TextInput, View } from 'react-native';
import { router } from 'expo-router';
import { useMutation, useQuery } from '@tanstack/react-query';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { ArrowLeft, Banknote, Check, CreditCard, MapPin, Navigation, Pencil, TicketPercent, Wallet as WalletIcon } from 'lucide-react-native';
import { repositories } from '@/shared/repositories';
import type { MapPoint } from '@/modules/rides/components/RideMap';
import { RideMap } from '@/modules/rides/components/RideMap';
import { useRidesDraftStore } from '@/modules/rides/store/ridesDraftStore';
import { Screen } from '@/shared/components/Screen';
import { toast } from '@/shared/stores/toastStore';
import { ONLINE_PAYMENT_UNAVAILABLE_MESSAGE, useOnlinePayments } from '@/shared/hooks/useOnlinePayments';
import { COD_DISABLED_MESSAGE, useCodAvailability } from '@/shared/hooks/useCodAvailability';
import { formatCurrency } from '@/shared/utils/utils';
import { colors, withAlpha } from '@/modules/rides/styles/theme';
import { bg, fg, themedStyles } from '@/shared/theme/adapt';

function newIdempotencyKey(): string {
  try {
    const cryptoObj = (globalThis as { crypto?: { randomUUID?: () => string } }).crypto;
    if (cryptoObj?.randomUUID) return cryptoObj.randomUUID();
  } catch {
    // fall through to the random fallback
  }
  return `ride-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

type RidePaymentMethod = 'cash' | 'wallet' | 'online';

const PAYMENT_OPTIONS: { key: RidePaymentMethod; label: string; hint: string }[] = [
  { key: 'cash', label: 'Cash', hint: 'Pay the driver at drop' },
  { key: 'wallet', label: 'Wallet', hint: 'Deducted on completion' },
  { key: 'online', label: 'Online', hint: 'UPI / card after the ride' },
];

function coordLabel(p: MapPoint | null): string {
  if (!p) return '';
  return `${p.latitude.toFixed(4)}, ${p.longitude.toFixed(4)}`;
}

/**
 * The last step before a ride is published. The user reviews the pickup on a
 * large map, can drag the pin to correct it (the address reverse-geocodes as
 * they go), and only presses "Confirm pickup" once. The ride is created here —
 * never on the destination or vehicle-selection screens.
 */
export default function RideConfirmPickupScreen() {
  const insets = useSafeAreaInsets();
  const pickup = useRidesDraftStore((s) => s.pickup);
  const drop = useRidesDraftStore((s) => s.drop);
  const selectedVehicle = useRidesDraftStore((s) => s.selectedVehicle);

  const [pickupDraft, setPickupDraft] = useState<MapPoint | null>(pickup);
  const [resolving, setResolving] = useState(false);
  const [confirmError, setConfirmError] = useState<string | null>(null);
  const [paymentMethod, setPaymentMethod] = useState<RidePaymentMethod>('cash');
  const onlinePayments = useOnlinePayments();
  // Cash is switched off on accounts with repeated cancellations.
  const cod = useCodAvailability();
  const cashMessage = cod.message ?? COD_DISABLED_MESSAGE;
  useEffect(() => {
    if (!cod.codAllowed && paymentMethod === 'cash') setPaymentMethod('wallet');
  }, [cod.codAllowed, paymentMethod]);
  // A coupon picked from an offer card on the rides home arrives via the draft.
  const draftCoupon = useRidesDraftStore((s) => s.couponCode);
  const [couponCode, setCouponCode] = useState<string | null>(draftCoupon);
  const [couponInput, setCouponInput] = useState('');
  // An offer picked while this screen is already mounted still lands here.
  useEffect(() => {
    if (draftCoupon) setCouponCode(draftCoupon);
  }, [draftCoupon]);
  const geocodeRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const idempotencyRef = useRef<string>(newIdempotencyKey());

  useEffect(() => {
    idempotencyRef.current = newIdempotencyKey();
  }, [pickupDraft?.latitude, pickupDraft?.longitude, drop?.latitude, drop?.longitude, selectedVehicle?.id, couponCode]);

  useEffect(() => {
    if (!pickup || !drop || !selectedVehicle) {
      router.replace('/rides' as never);
    }
  }, [pickup, drop, selectedVehicle]);

  const routeQuery = useQuery({
    queryKey: ['ride-route-confirm', pickupDraft?.latitude, pickupDraft?.longitude, drop?.latitude, drop?.longitude],
    queryFn: () =>
      repositories.rides.getRoute({
        pickup_latitude: pickupDraft!.latitude,
        pickup_longitude: pickupDraft!.longitude,
        destination_latitude: drop!.latitude,
        destination_longitude: drop!.longitude,
      }),
    enabled: !!pickupDraft && !!drop,
    staleTime: 60 * 1000,
  });

  // The server prices the coupon into the quote (service, zone, payment
  // method, usage limits), so the payment method is part of the key.
  const estimateQuery = useQuery({
    queryKey: [
      'ride-estimate-confirm',
      pickupDraft?.latitude,
      pickupDraft?.longitude,
      drop?.latitude,
      drop?.longitude,
      couponCode,
      couponCode ? paymentMethod : null,
    ],
    queryFn: () =>
      repositories.rides.estimate({
        pickup_latitude: pickupDraft!.latitude,
        pickup_longitude: pickupDraft!.longitude,
        destination_latitude: drop!.latitude,
        destination_longitude: drop!.longitude,
        ...(couponCode ? { coupon_code: couponCode, payment_method: paymentMethod } : {}),
      }),
    enabled: !!pickupDraft && !!drop,
    staleTime: 60 * 1000,
  });

  const walletQuery = useQuery({
    queryKey: ['wallet'],
    queryFn: () => repositories.wallet.getWallet(),
    staleTime: 30 * 1000,
    retry: false,
  });
  const walletBalance = Number(walletQuery.data?.balance ?? 0);

  const fare = useMemo(() => {
    const list = estimateQuery.data ?? [];
    return list.find((e) => e.vehicle_type.id === selectedVehicle?.id) ?? null;
  }, [estimateQuery.data, selectedVehicle?.id]);

  const couponPreview = couponCode ? fare?.coupon ?? null : null;
  const couponApplied = Boolean(couponPreview?.applied);

  const applyCouponCode = () => {
    const code = couponInput.trim().toUpperCase();
    if (!code) return;
    setCouponCode(code);
    setCouponInput('');
  };

  const removeCoupon = () => {
    setCouponCode(null);
    useRidesDraftStore.getState().setCouponCode(null);
  };

  const handlePendingChange = useCallback((point: MapPoint) => {
    setPickupDraft({ ...point, label: undefined });
    setResolving(true);
    if (geocodeRef.current) clearTimeout(geocodeRef.current);
    geocodeRef.current = setTimeout(() => {
      repositories.user
        .reverseGeocode(point.latitude, point.longitude)
        .then((rg) => {
          if (rg?.address) {
            setPickupDraft((prev) =>
              prev && prev.latitude === point.latitude && prev.longitude === point.longitude
                ? { ...prev, label: rg.address }
                : prev
            );
          }
        })
        .catch(() => {})
        .finally(() => setResolving(false));
    }, 400);
  }, []);

  useEffect(() => {
    return () => {
      if (geocodeRef.current) clearTimeout(geocodeRef.current);
    };
  }, []);

  const bookMutation = useMutation({
    mutationFn: () => {
      if (!pickupDraft || !drop || !selectedVehicle) throw new Error('Incomplete booking');
      return repositories.rides.book({
        pickup_latitude: pickupDraft.latitude,
        pickup_longitude: pickupDraft.longitude,
        destination_latitude: drop.latitude,
        destination_longitude: drop.longitude,
        vehicle_type_id: selectedVehicle.id,
        pickup_address: pickupDraft.label ?? coordLabel(pickupDraft),
        destination_address: drop.label ?? 'Destination',
        payment_method: paymentMethod,
        idempotency_key: idempotencyRef.current,
        // Only a coupon the server accepted for this quote is redeemed.
        ...(couponApplied && couponPreview ? { coupon_code: couponPreview.code } : {}),
      });
    },
    onSuccess: (ride) => {
      useRidesDraftStore.getState().setPickup(pickupDraft);
      useRidesDraftStore.getState().setCouponCode(null);
      toast('Ride requested — finding a driver');
      router.replace(`/ride/${ride.id}` as never);
    },
    onError: (err) => {
      const message = err instanceof Error && err.message ? err.message : 'Could not confirm your pickup. Please try again.';
      setConfirmError(message);
      toast(message, 'error');
    },
  });

  const onConfirm = () => {
    setConfirmError(null);
    if (!pickupDraft || !drop || !selectedVehicle) {
      setConfirmError('Please choose a pickup, destination and vehicle first.');
      return;
    }
    if (paymentMethod === 'online' && !onlinePayments.available) {
      setConfirmError(ONLINE_PAYMENT_UNAVAILABLE_MESSAGE);
      return;
    }
    if (paymentMethod === 'cash' && !cod.codAllowed) {
      setConfirmError(cashMessage);
      return;
    }
    if (paymentMethod === 'wallet' && fare && walletBalance < Number(fare.estimated_fare)) {
      setConfirmError('Your wallet balance is lower than the estimated fare. Top up or pick another method.');
      return;
    }
    if (bookMutation.isPending) return;
    bookMutation.mutate();
  };

  const pickupLabel = pickupDraft?.label ?? (pickupDraft ? coordLabel(pickupDraft) : 'Set your pickup');
  const route = routeQuery.data?.polyline ?? null;

  return (
    <Screen header={null} scroll={false} padded={false} bottomNav={false}>
      <View style={styles.root}>
        <View style={styles.header}>
          <Pressable onPress={() => router.back()} hitSlop={8} style={styles.backBtn}>
            <ArrowLeft size={20} color={fg(colors.ink[900])} />
          </Pressable>
          <Text style={styles.headerTitle}>Confirm pickup</Text>
          <View style={{ width: 40 }} />
        </View>

        <View style={styles.mapWrap}>
          <RideMap
            currentLocation={null}
            pickup={pickupDraft}
            drop={drop}
            mode="pickup"
            route={route}
            hidePickOverlay
            onPendingChange={handlePendingChange}
            onPick={() => {}}
          />
          <View style={styles.pickupChip}>
            <MapPin size={13} color={fg(colors.accent[500])} />
            <Text style={styles.pickupChipText}>Pickup Point</Text>
          </View>
        </View>

        <ScrollView style={styles.panel} contentContainerStyle={styles.panelContent}>
          <View style={styles.card}>
            <View style={styles.row}>
              <View style={[styles.iconDot, { backgroundColor: bg(withAlpha(colors.success, 0.12)) }]}>
                <MapPin size={16} color={fg(colors.success)} />
              </View>
              <View style={styles.rowText}>
                <Text style={styles.rowLabel}>Pickup Point</Text>
                <View style={styles.valueRow}>
                  <Text style={styles.rowValue} numberOfLines={1}>
                    {pickupLabel}
                  </Text>
                  {resolving && <ActivityIndicator size="small" color={fg(colors.neutral[400])} />}
                </View>
                <Text style={styles.rowHint}>Tap the map or drag the pin to adjust your pickup.</Text>
              </View>
              <Pressable
                onPress={() => router.push('/rides/destination?field=pickup' as never)}
                hitSlop={8}
                style={styles.editBtn}
              >
                <Pencil size={12} color={fg(colors.neutral[500])} />
                <Text style={styles.editBtnText}>Edit</Text>
              </Pressable>
            </View>

            <View style={styles.separator} />

            <View style={styles.row}>
              <View style={[styles.iconDot, { backgroundColor: bg(withAlpha(colors.accent[500], 0.12)) }]}>
                <Navigation size={16} color={fg(colors.accent[500])} />
              </View>
              <View style={styles.rowText}>
                <Text style={styles.rowLabel}>Destination</Text>
                <Text style={styles.rowValue} numberOfLines={1}>
                  {drop?.label ?? 'Destination'}
                </Text>
                {routeQuery.data && (
                  <Text style={styles.rowHint}>
                    {routeQuery.data.distance_km} km · ~{routeQuery.data.duration_min} min
                  </Text>
                )}
              </View>
            </View>
          </View>

          {selectedVehicle && (
            <View style={styles.fareCard}>
              <View style={styles.rowText}>
                <Text style={styles.rowLabel}>Your ride</Text>
                <Text style={styles.rowValue} numberOfLines={1}>
                  {selectedVehicle.name}
                </Text>
              </View>
              {fare ? (
                <View style={{ alignItems: 'flex-end' }}>
                  <Text style={styles.fareValue}>{formatCurrency(fare.estimated_fare)}</Text>
                  {couponApplied && couponPreview ? (
                    <Text style={styles.fareSaving}>You save {formatCurrency(couponPreview.discount)}</Text>
                  ) : null}
                </View>
              ) : (
                <ActivityIndicator size="small" color={fg(colors.neutral[400])} />
              )}
            </View>
          )}

          <View style={styles.card}>
            <Text style={[styles.rowLabel, { marginBottom: 10 }]}>Coupon</Text>
            {couponCode ? (
              <View style={styles.couponRow}>
                <View style={[styles.iconDot, { backgroundColor: bg(withAlpha(couponApplied ? colors.success : colors.danger, 0.12)) }]}>
                  <TicketPercent size={16} color={fg(couponApplied ? colors.success : colors.danger)} />
                </View>
                <View style={styles.rowText}>
                  <Text style={styles.rowValue}>{couponCode}</Text>
                  <Text style={[styles.rowHint, !couponApplied && couponPreview ? { color: fg(colors.danger) } : null]} numberOfLines={2}>
                    {estimateQuery.isFetching && !couponPreview
                      ? 'Checking coupon…'
                      : couponApplied && couponPreview
                        ? `Applied · ${formatCurrency(couponPreview.discount)} off this ride`
                        : couponPreview?.message ?? 'This coupon can’t be used for this ride'}
                  </Text>
                </View>
                <Pressable onPress={removeCoupon} hitSlop={8} style={styles.editBtn}>
                  <Text style={styles.editBtnText}>Remove</Text>
                </Pressable>
              </View>
            ) : (
              <View style={styles.couponRow}>
                <TextInput
                  value={couponInput}
                  onChangeText={setCouponInput}
                  placeholder="Enter coupon code"
                  placeholderTextColor={fg(colors.neutral[400])}
                  autoCapitalize="characters"
                  returnKeyType="done"
                  onSubmitEditing={applyCouponCode}
                  style={styles.couponInput}
                />
                <Pressable
                  onPress={applyCouponCode}
                  disabled={!couponInput.trim()}
                  style={[styles.couponApplyBtn, !couponInput.trim() && styles.confirmBtnDisabled]}
                >
                  <Text style={styles.couponApplyText}>Apply</Text>
                </Pressable>
              </View>
            )}
          </View>

          <View style={styles.card}>
            <Text style={[styles.rowLabel, { marginBottom: 10 }]}>Payment method</Text>
            <View style={styles.payRow}>
              {PAYMENT_OPTIONS.map((opt) => {
                const active = paymentMethod === opt.key;
                const Icon = opt.key === 'cash' ? Banknote : opt.key === 'wallet' ? WalletIcon : CreditCard;
                const cashOff = opt.key === 'cash' && !cod.codAllowed;
                const disabled = (opt.key === 'online' && !onlinePayments.available) || cashOff;
                return (
                  <Pressable
                    key={opt.key}
                    accessibilityRole="radio"
                    accessibilityState={{ selected: active, disabled }}
                    onPress={() =>
                      disabled
                        ? toast(cashOff ? cashMessage : ONLINE_PAYMENT_UNAVAILABLE_MESSAGE, 'error')
                        : setPaymentMethod(opt.key)
                    }
                    style={[styles.payOption, active && styles.payOptionActive, disabled && { opacity: 0.5 }]}
                  >
                    <Icon size={18} color={fg(active ? colors.brand[600] : colors.neutral[500])} />
                    <Text style={[styles.payLabel, active && { color: fg(colors.brand[600]) }]}>{opt.label}</Text>
                    <Text style={styles.payHint} numberOfLines={2}>
                      {opt.key === 'wallet' && walletQuery.data
                        ? `Balance ${formatCurrency(walletBalance)}`
                        : cashOff
                          ? 'Disabled'
                          : disabled
                            ? 'Not configured'
                            : opt.hint}
                    </Text>
                  </Pressable>
                );
              })}
            </View>
            {!cod.codAllowed && (
              <Text style={[styles.payHint, { marginTop: 8 }]} testID="cash-disabled-notice">
                {cashMessage}
              </Text>
            )}
          </View>

          {confirmError && <Text style={styles.errorText}>{confirmError}</Text>}
        </ScrollView>

        <View style={[styles.footer, { paddingBottom: Math.max(insets.bottom, 12) }]}>
          <Pressable
            testID="confirm-pickup"
            onPress={onConfirm}
            disabled={bookMutation.isPending || !pickupDraft || !drop || !selectedVehicle}
            style={[styles.confirmBtn, (bookMutation.isPending || !pickupDraft || !drop || !selectedVehicle) && styles.confirmBtnDisabled]}
          >
            {bookMutation.isPending ? (
              <ActivityIndicator size="small" color={fg('#fff')} />
            ) : (
              <>
                <Check size={18} color={fg('#fff')} strokeWidth={3} />
                <Text style={styles.confirmBtnText}>Confirm pickup</Text>
              </>
            )}
          </Pressable>
        </View>
      </View>
    </Screen>
  );
}

const styles = themedStyles({
  root: {
    flex: 1,
    backgroundColor: '#fff',
  },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingHorizontal: 16,
    paddingVertical: 12,
    borderBottomWidth: 1,
    borderBottomColor: colors.neutral[100],
  },
  backBtn: {
    width: 40,
    height: 40,
    borderRadius: 20,
    alignItems: 'center',
    justifyContent: 'center',
  },
  headerTitle: {
    fontSize: 16,
    fontWeight: '800',
    color: colors.ink[900],
  },
  mapWrap: {
    height: 280,
    backgroundColor: colors.ink[100],
  },
  pickupChip: {
    position: 'absolute',
    top: 12,
    alignSelf: 'center',
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    backgroundColor: withAlpha(colors.ink[900], 0.9),
    paddingHorizontal: 12,
    paddingVertical: 6,
    borderRadius: 999,
  },
  pickupChipText: {
    color: '#fff',
    fontSize: 11,
    fontWeight: '700',
  },
  panel: {
    flex: 1,
  },
  panelContent: {
    padding: 16,
    gap: 12,
  },
  card: {
    borderWidth: 1,
    borderColor: colors.neutral[200],
    borderRadius: 18,
    backgroundColor: '#fff',
    padding: 14,
  },
  fareCard: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    borderWidth: 1,
    borderColor: colors.neutral[200],
    borderRadius: 18,
    backgroundColor: '#fff',
    padding: 14,
  },
  row: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 12,
  },
  iconDot: {
    width: 32,
    height: 32,
    borderRadius: 16,
    alignItems: 'center',
    justifyContent: 'center',
  },
  rowText: {
    flex: 1,
    minWidth: 0,
    gap: 2,
  },
  rowLabel: {
    fontSize: 10,
    fontWeight: '700',
    letterSpacing: 0.6,
    textTransform: 'uppercase',
    color: colors.neutral[400],
  },
  rowValue: {
    fontSize: 14,
    fontWeight: '600',
    color: colors.ink[900],
    flexShrink: 1,
  },
  valueRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
  },
  rowHint: {
    fontSize: 11,
    color: colors.neutral[500],
  },
  editBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    borderRadius: 10,
    paddingHorizontal: 10,
    paddingVertical: 6,
  },
  editBtnText: {
    fontSize: 11,
    fontWeight: '700',
    color: colors.neutral[500],
  },
  separator: {
    height: 1,
    backgroundColor: colors.neutral[100],
    marginVertical: 12,
  },
  fareValue: {
    fontSize: 16,
    fontWeight: '800',
    color: colors.ink[900],
  },
  fareSaving: {
    fontSize: 11,
    fontWeight: '700',
    color: colors.success,
    marginTop: 2,
  },
  couponRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
  },
  couponInput: {
    flex: 1,
    height: 44,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    borderRadius: 12,
    paddingHorizontal: 12,
    fontSize: 14,
    fontWeight: '600',
    color: colors.ink[900],
  },
  couponApplyBtn: {
    height: 44,
    paddingHorizontal: 18,
    borderRadius: 12,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: colors.brand[600],
  },
  couponApplyText: {
    color: '#fff',
    fontSize: 14,
    fontWeight: '800',
  },
  payRow: {
    flexDirection: 'row',
    gap: 8,
  },
  payOption: {
    flex: 1,
    alignItems: 'center',
    gap: 4,
    borderWidth: 1,
    borderColor: colors.neutral[200],
    borderRadius: 14,
    paddingVertical: 10,
    paddingHorizontal: 6,
  },
  payOptionActive: {
    borderColor: colors.brand[600],
    backgroundColor: withAlpha(colors.brand[600], 0.06),
  },
  payLabel: {
    fontSize: 13,
    fontWeight: '700',
    color: colors.ink[900],
  },
  payHint: {
    fontSize: 10,
    color: colors.neutral[500],
    textAlign: 'center',
  },
  errorText: {
    fontSize: 12,
    fontWeight: '600',
    color: colors.danger,
    backgroundColor: withAlpha(colors.danger, 0.08),
    borderRadius: 12,
    paddingHorizontal: 12,
    paddingVertical: 8,
  },
  footer: {
    paddingHorizontal: 16,
    paddingTop: 10,
    borderTopWidth: 1,
    borderTopColor: colors.ink[100],
    backgroundColor: '#fff',
  },
  confirmBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
    height: 52,
    borderRadius: 16,
    backgroundColor: colors.brand[600],
  },
  confirmBtnDisabled: {
    opacity: 0.5,
  },
  confirmBtnText: {
    color: '#fff',
    fontSize: 16,
    fontWeight: '800',
  },
});
