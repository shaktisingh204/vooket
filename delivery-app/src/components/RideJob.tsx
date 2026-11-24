import React, { useEffect, useState } from 'react';
import { Alert, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { driverApi } from '@/api/driver';
import type { DeliveryPaymentState, Ride } from '@/api/types';
import { formatEta, money, titleCase, toNum } from '@/lib/format';
import { callPhone, openNavigation } from '@/services/navigation';
import { CustomerLiveLocationRow } from './CustomerLiveLocation';
import { Badge, Button, Card, ErrorText, Field, KV, Label, Muted, Row, colors } from './ui';

export function RideJob({ ride: initial, onChanged }: { ride: Ride; onChanged: () => void }) {
  const qc = useQueryClient();
  const [ride, setRide] = useState(initial);
  const [otp, setOtp] = useState('');
  const [payment, setPayment] = useState<DeliveryPaymentState | null>(initial.payment ?? null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => setRide(initial), [initial]);
  // A reload (e.g. after completion was refused) brings the server's payment state.
  useEffect(() => {
    if (initial.payment) setPayment(initial.payment);
  }, [initial]);

  const status = (ride.status ?? '').toUpperCase();
  const fare = toNum(ride.final_fare ?? ride.estimated_fare);
  const paid = (ride.payment_status ?? '').toLowerCase() === 'paid';
  const walletRide = ride.payment_method === 'wallet';
  const cashRide = !walletRide && (ride.payment_method ?? 'cash') === 'cash';
  const cashCollected = Boolean(ride.cash_collected);
  const cashSettled = Boolean(ride.cash_settled);
  const settlementPending = cashCollected && !cashSettled;
  const onlineRide = ride.payment_method === 'online';
  // Server figure of what the rider still owes on the fare, when known.
  const amountDue = payment?.amount_due;
  // An online ride the rider has not paid: the driver may collect cash
  // instead, or complete and the rider pays the amount due in the app.
  const onlineUnpaid = onlineRide && !paid && !cashCollected;
  // The final fare came out above the cash already collected and settled.
  const cashDifference = cashCollected && cashSettled && (amountDue ?? 0) > 0;
  const canComplete =
    !cashDifference && ((paid && (!cashCollected || cashSettled)) || (walletRide && !cashCollected) || onlineUnpaid);
  const showCollect =
    ['DRIVER_ARRIVED', 'IN_PROGRESS'].includes(status) &&
    ((!paid && !cashCollected && (cashRide || onlineRide)) || (cashDifference && status === 'IN_PROGRESS'));
  const collectAmount = cashDifference ? (amountDue ?? 0) : (amountDue ?? fare);

  const statusM = useMutation({
    mutationFn: (next: 'arriving' | 'arrived' | 'in_progress' | 'completed') => driverApi.updateTripStatus(ride.id, next),
    onSuccess: (updated) => {
      setRide((r) => ({ ...r, ...updated }));
      setError(null);
      if ((updated.status ?? '').toUpperCase() === 'COMPLETED') {
        Alert.alert('Trip completed', `Fare ${money(updated.final_fare ?? fare)}`);
        void qc.invalidateQueries({ queryKey: ['earnings'] });
        void qc.invalidateQueries({ queryKey: ['wallet'] });
      }
      onChanged();
    },
    onError: (e) => {
      setError(errorMessage(e, 'Update failed'));
      // The server may have changed the ride (e.g. a short wallet switched it
      // to cash collection), so reload it.
      onChanged();
    },
  });

  const otpM = useMutation({
    mutationFn: async () => {
      const verified = await driverApi.verifyOtp(ride.id, otp.trim());
      // Verification normally starts the trip; nudge it if the backend left it at ARRIVED.
      if ((verified.status ?? '').toUpperCase() === 'DRIVER_ARRIVED') {
        return driverApi.updateTripStatus(ride.id, 'in_progress');
      }
      return verified;
    },
    onSuccess: (updated) => {
      setRide((r) => ({ ...r, ...updated }));
      setOtp('');
      setError(null);
      onChanged();
    },
    onError: (e) => setError(errorMessage(e, 'Incorrect OTP')),
  });

  const collectM = useMutation({
    mutationFn: () => driverApi.cashCollect(ride.id),
    onSuccess: ({ ride: r, payment: p }) => {
      setRide((x) => ({ ...x, ...r }));
      setPayment(p);
      setError(null);
    },
    onError: (e) => setError(errorMessage(e, 'Cash collection failed')),
  });

  const settleM = useMutation({
    mutationFn: () => driverApi.settleCash(ride.id),
    onSuccess: ({ ride: r, payment: p, settled }) => {
      setRide((x) => ({ ...x, ...r }));
      setPayment(p);
      setError(settled ? null : 'Wallet balance is short of the settlement amount. Top up your wallet and retry.');
    },
    onError: (e) => setError(errorMessage(e, 'Cash settlement failed')),
  });

  const beforePickup = ['DRIVER_ASSIGNED', 'DRIVER_ARRIVING', 'ACCEPTED'].includes(status);

  return (
    <Card style={{ borderColor: colors.brand, borderWidth: 2 }}>
      <Row style={{ justifyContent: 'space-between' }}>
        <Label>Active ride</Label>
        <Badge text={titleCase(status)} tone="brand" />
      </Row>
      <Text style={{ fontSize: 18, fontWeight: '800', marginBottom: 8 }}>#{ride.ride_number}</Text>
      <KV k="Rider" v={ride.user?.name ?? '—'} />
      <KV k="Pickup" v={ride.pickup_address ?? '—'} />
      <KV k="Drop" v={ride.destination_address ?? '—'} />
      {ride.distance_km != null ? <KV k="Distance" v={`${toNum(ride.distance_km).toFixed(1)} km`} /> : null}
      {/* Freshest server ETA from the last poll (the same number the rider sees). */}
      {formatEta(initial.live_eta) ? <KV k="ETA" v={formatEta(initial.live_eta)} strong /> : null}

      <View style={{ marginTop: 12, padding: 12, borderRadius: 12, backgroundColor: paid ? colors.okSoft : colors.warnSoft }}>
        <Text style={{ fontWeight: '800', fontSize: 20, color: colors.ink }}>
          {cashDifference
            ? `Collect ${money(collectAmount)} more cash`
            : paid
              ? `Paid ${money(fare)}`
              : cashRide
                ? `Collect ${money(fare)} cash`
                : `Fare ${money(fare)}`}
        </Text>
        <Muted>
          {titleCase(ride.payment_method ?? 'cash')}
          {cashCollected ? (cashSettled ? ' · collected & settled' : ' · collected, settle pending') : ''}
        </Muted>
        {onlineUnpaid ? (
          <Muted>Not paid online yet. Collect cash, or complete the trip and the rider pays in the app.</Muted>
        ) : null}
        {cashDifference ? <Muted>The final fare is {money(fare)}. Collect the difference before completing.</Muted> : null}
      </View>

      <ErrorText>{error}</ErrorText>

      {beforePickup || status === 'DRIVER_ARRIVED' ? (
        // Where the rider actually is, from the latest poll: shared only
        // with consent and while fresh, else the pickup point is the target.
        <CustomerLiveLocationRow live={initial.customer_live_location} who="Rider" fallbackLabel="pickup point" />
      ) : null}

      {beforePickup ? (
        <>
          <Button
            title="Navigate to pickup"
            variant="secondary"
            onPress={() => openNavigation({ lat: ride.pickup_latitude, lng: ride.pickup_longitude, address: ride.pickup_address })}
          />
          {ride.user?.phone ? <Button title="Call rider" variant="ghost" onPress={() => callPhone(ride.user?.phone)} /> : null}
          {status !== 'DRIVER_ARRIVING' ? (
            <Button title="Head to pickup" variant="ghost" loading={statusM.isPending} onPress={() => statusM.mutate('arriving')} />
          ) : null}
          <Button
            title="Arrived at pickup"
            loading={statusM.isPending}
            onPress={async () => {
              setError(null);
              try {
                if (status !== 'DRIVER_ARRIVING') await driverApi.updateTripStatus(ride.id, 'arriving').catch(() => undefined);
                statusM.mutate('arrived');
              } catch (e) {
                setError(errorMessage(e));
              }
            }}
          />
        </>
      ) : null}

      {status === 'DRIVER_ARRIVED' ? (
        <View style={{ marginTop: 12 }}>
          <Field
            label="Ride OTP from customer"
            value={otp}
            onChangeText={(t) => setOtp(t.replace(/\D/g, '').slice(0, 6))}
            keyboardType="number-pad"
            maxLength={6}
            placeholder="Enter OTP"
          />
          <Button title="Verify OTP & start trip" disabled={otp.length < 4} loading={otpM.isPending} onPress={() => otpM.mutate()} />
        </View>
      ) : null}

      {status === 'IN_PROGRESS' ? (
        <Button
          title="Navigate to drop"
          variant="secondary"
          onPress={() =>
            openNavigation({ lat: ride.destination_latitude, lng: ride.destination_longitude, address: ride.destination_address })
          }
        />
      ) : null}

      {showCollect ? (
        <Button
          title={cashDifference ? `Extra cash ${money(collectAmount)} collected` : `Cash ${money(collectAmount)} collected`}
          variant={onlineUnpaid ? 'secondary' : undefined}
          loading={collectM.isPending}
          onPress={() => collectM.mutate()}
        />
      ) : null}
      {settlementPending ? (
        <>
          {payment?.settlement === 'pending' && payment.shortfall > 0 ? (
            <>
              <Muted>Wallet short by {money(payment.shortfall)} for settlement.</Muted>
              <Button
                title={`Add ${money(Math.ceil(payment.shortfall))} to wallet`}
                variant="secondary"
                onPress={() =>
                  router.push({
                    pathname: '/wallet-topup',
                    params: {
                      amount: String(Math.ceil(payment.shortfall)),
                      reason: 'Add money to settle the cash you collected, then tap Settle cash from wallet.',
                    },
                  })
                }
              />
            </>
          ) : null}
          <Button title="Settle cash from wallet" loading={settleM.isPending} onPress={() => settleM.mutate()} />
        </>
      ) : null}

      {status === 'IN_PROGRESS' ? (
        <>
          <Button title="Complete trip" disabled={!canComplete} loading={statusM.isPending} onPress={() => statusM.mutate('completed')} />
          {!canComplete ? (
            <Muted style={{ marginTop: 4 }}>
              {cashDifference ? 'Collect and settle the fare difference before completing.' : 'Collect and settle the fare before completing.'}
            </Muted>
          ) : null}
        </>
      ) : null}
    </Card>
  );
}
