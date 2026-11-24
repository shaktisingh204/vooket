import React, { useEffect, useRef, useState } from 'react';
import { Alert, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import * as ImagePicker from 'expo-image-picker';
import { errorMessage, type LocalFile } from '@/api/client';
import { partnerApi } from '@/api/partner';
import { isActiveBatchJob, type ActiveBatchJob, type DeliveryOrder, type DeliveryPaymentState } from '@/api/types';
import { formatAddress, formatEta, money, titleCase, toNum } from '@/lib/format';
import { callPhone, openNavigation } from '@/services/navigation';
import { CustomerLiveLocationRow } from './CustomerLiveLocation';
import { Badge, Button, Card, ErrorText, Field, KV, Label, Muted, Row, colors } from './ui';

const POST_PICKUP = ['PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED', 'DELIVERED', 'CANCELLED'];

/**
 * Whether the vendor has finished the order so it can be collected. Mirrors
 * the backend pickup gate: trust its `ready_for_pickup` flag, otherwise fall
 * back to the READY / PACKED stamps (a partner-held order stays
 * PARTNER_ASSIGNED and only records ready_at / packed_at).
 */
function isReadyForPickup(order: DeliveryOrder): boolean {
  if (typeof order.ready_for_pickup === 'boolean') return order.ready_for_pickup;
  const status = (order.status ?? '').toUpperCase();
  if (status === 'READY' || order.ready_at) return true;
  return (order.order_type ?? '').toLowerCase() === 'grocery' && (status === 'PACKED' || Boolean(order.packed_at));
}

/** The stop the partner has to act on now: the batch's current stop, else the first open one. */
function currentOrder(job: DeliveryOrder | ActiveBatchJob): DeliveryOrder | null {
  if (!isActiveBatchJob(job)) return job;
  const id = job.current_stop?.order_id;
  const byId = id ? job.stops.find((s) => s.order_id === id)?.order : undefined;
  return byId ?? job.stops.find((s) => !['DELIVERED', 'CANCELLED'].includes(s.status.toUpperCase()))?.order ?? job.order ?? null;
}

function vendorCoords(order: DeliveryOrder): { lat?: number | string | null; lng?: number | string | null } {
  const v = order.vendor as (DeliveryOrder['vendor'] & { latitude?: string | number | null; longitude?: string | number | null }) | null;
  return { lat: v?.latitude, lng: v?.longitude };
}

export function DeliveryJob({ job, onChanged }: { job: DeliveryOrder | ActiveBatchJob; onChanged: () => void }) {
  const order = currentOrder(job);
  const batch = isActiveBatchJob(job) ? job : null;
  if (!order) return null;
  return (
    <View>
      {batch ? (
        <Card>
          <Label>Grocery trip {batch.batch_number ?? ''}</Label>
          <Muted>
            Stop {(batch.completed_stops ?? 0) + 1} of {batch.stop_count}
            {batch.route ? ` · ${batch.route.total_distance_km.toFixed(1)} km total` : ''}
          </Muted>
        </Card>
      ) : null}
      <OrderStop key={order.id} order={order} onChanged={onChanged} />
    </View>
  );
}

function OrderStop({ order, onChanged }: { order: DeliveryOrder; onChanged: () => void }) {
  const qc = useQueryClient();
  const [current, setCurrent] = useState(order);
  const [otp, setOtp] = useState('');
  const [payment, setPayment] = useState<DeliveryPaymentState | null>(null);
  const [proof, setProof] = useState<LocalFile | null>(null);
  const [error, setError] = useState<string | null>(null);
  const otpRequested = useRef(false);

  useEffect(() => setCurrent(order), [order]);

  const status = (current.status ?? '').toUpperCase();
  const isCod = ['cash_on_delivery', 'cod', 'cash'].includes((current.payment_method ?? '').toLowerCase());
  const cashCollected = Boolean(current.delivery_payment_collected_at);
  // Collecting cash also marks the order paid on the server, so "paid" only
  // means paid online when the partner has not collected cash for it.
  const paidOnline = current.payment_status === 'paid' && !cashCollected;
  const cashSettled = Boolean(current.delivery_payment_settled_at);
  const cashDue = isCod && !paidOnline && !cashCollected;
  const settlementPending = cashCollected && !cashSettled;
  const otpVerified = Boolean(current.delivery_otp_verified_at);
  const paymentOk = cashCollected ? cashSettled : paidOnline;
  const codAmount = toNum(current.total_amount);

  const done = () => {
    void qc.invalidateQueries({ queryKey: ['earnings'] });
    void qc.invalidateQueries({ queryKey: ['wallet'] });
    onChanged();
  };

  const statusM = useMutation({
    mutationFn: (next: 'picked_up' | 'out_for_delivery' | 'arrived' | 'delivered') => partnerApi.updateOrderStatus(current.id, next),
    onSuccess: (updated) => {
      setCurrent((c) => ({ ...c, ...updated }));
      setError(null);
      if ((updated.status ?? '').toUpperCase() === 'DELIVERED') {
        Alert.alert('Delivered', 'Order completed. Great job!');
        done();
      } else onChanged();
    },
    onError: (e) => setError(errorMessage(e, 'Update failed')),
  });

  const collectM = useMutation({
    mutationFn: () => partnerApi.confirmPayment(current.id),
    onSuccess: ({ order: o, payment: p }) => {
      setCurrent((c) => ({ ...c, ...o }));
      setPayment(p);
      setError(null);
    },
    onError: (e) => setError(errorMessage(e, 'Cash collection failed')),
  });

  const settleM = useMutation({
    mutationFn: () => partnerApi.settleCash(current.id),
    onSuccess: ({ order: o, payment: p, settled }) => {
      setCurrent((c) => ({ ...c, ...o }));
      setPayment(p);
      setError(settled ? null : 'Wallet balance is short of the settlement amount. Top up your wallet and retry.');
    },
    onError: (e) => setError(errorMessage(e, 'Cash settlement failed')),
  });

  const otpSendM = useMutation({
    mutationFn: () => partnerApi.requestDeliveryOtp(current.id),
    onError: (e) => setError(errorMessage(e, 'Could not send OTP')),
  });

  const otpVerifyM = useMutation({
    mutationFn: () => partnerApi.verifyDeliveryOtp(current.id, otp.trim()),
    onSuccess: (o) => {
      setCurrent((c) => ({ ...c, ...o }));
      setOtp('');
      setError(null);
    },
    onError: (e) => setError(errorMessage(e, 'Incorrect OTP')),
  });

  // The backend sends the delivery OTP on arrival; request once so a fresh code exists.
  useEffect(() => {
    if (status === 'ARRIVED' && !otpVerified && !otpRequested.current) {
      otpRequested.current = true;
      partnerApi.requestDeliveryOtp(current.id).catch(() => undefined);
    }
  }, [status, otpVerified, current.id]);

  const pickProof = async () => {
    const perm = await ImagePicker.requestCameraPermissionsAsync();
    const res = perm.granted
      ? await ImagePicker.launchCameraAsync({ quality: 0.6 })
      : await ImagePicker.launchImageLibraryAsync({ quality: 0.6, mediaTypes: ['images'] });
    const a = res.assets?.[0];
    if (!res.canceled && a) setProof({ uri: a.uri, name: a.fileName ?? `proof-${current.id}.jpg`, type: a.mimeType ?? 'image/jpeg' });
  };

  const complete = async () => {
    setError(null);
    if (proof) {
      try {
        await partnerApi.uploadProof(current.id, proof);
      } catch (e) {
        setError(errorMessage(e, 'Proof upload failed'));
        return;
      }
    }
    statusM.mutate('delivered');
  };

  const vendor = current.vendor;
  const customerAddress = formatAddress(current.address);
  const toStore = !POST_PICKUP.includes(status);
  // Partners are assigned while the vendor is still preparing; pickup only
  // opens once the vendor marks the order ready (packed for grocery).
  const awaitingVendor = toStore && !isReadyForPickup(current);
  const vendorKind = (current.order_type ?? '').toLowerCase() === 'grocery' ? 'store' : 'restaurant';

  return (
    <Card style={{ borderColor: colors.brand, borderWidth: 2 }}>
      <Row style={{ justifyContent: 'space-between' }}>
        <Label>Active delivery</Label>
        <Badge text={titleCase(status)} tone="brand" />
      </Row>
      <Text style={{ fontSize: 18, fontWeight: '800', marginBottom: 8 }}>#{current.order_number}</Text>

      <KV k="Store" v={vendor?.business_name ?? '—'} />
      {vendor?.address ? <Muted>{vendor.address}</Muted> : null}
      <View style={{ height: 8 }} />
      <KV k="Customer" v={current.user?.name ?? current.address?.contact_name ?? '—'} />
      <Muted>{customerAddress}</Muted>
      {/* Freshest server ETA from the last poll (the same number the customer sees). */}
      {formatEta(order.live_eta) ? <KV k="ETA" v={formatEta(order.live_eta)} strong /> : null}
      {current.customer_note ? <Muted style={{ marginTop: 4 }}>Note: {current.customer_note}</Muted> : null}

      <View style={{ marginTop: 12, padding: 12, borderRadius: 12, backgroundColor: cashDue || settlementPending ? colors.warnSoft : colors.okSoft }}>
        {isCod && !paidOnline ? (
          <>
            <Text style={{ fontWeight: '800', fontSize: 20, color: colors.ink }}>Collect {money(codAmount)} cash</Text>
            <Muted>
              {cashCollected ? (cashSettled ? 'Collected and settled' : 'Collected — settle to complete') : 'Cash on delivery'}
            </Muted>
          </>
        ) : (
          <Text style={{ fontWeight: '700', color: colors.ok }}>Paid online — do not collect cash</Text>
        )}
      </View>

      {current.items?.length ? (
        <View style={{ marginTop: 12 }}>
          <Muted>Items</Muted>
          {current.items.map((it, i) => {
            const opts = (it.customizations ?? [])
              .map((c) => (c.group_name ? `${c.group_name}: ${c.option_name}` : c.option_name))
              .join(' · ');
            return (
              <View key={it.id ?? i} style={{ marginTop: 4 }}>
                <View style={{ flexDirection: 'row', justifyContent: 'space-between', gap: 8 }}>
                  <Text style={{ color: colors.ink, flex: 1 }}>
                    {it.quantity} × {it.product_name}
                    {it.variant_name ? ` (${it.variant_name})` : ''}
                  </Text>
                  {it.line_total != null ? <Text style={{ color: colors.ink }}>{money(it.line_total)}</Text> : null}
                </View>
                {opts ? <Muted>{opts}</Muted> : null}
              </View>
            );
          })}
        </View>
      ) : null}

      <ErrorText>{error}</ErrorText>

      {toStore ? (
        <>
          <Button
            title="Navigate to store"
            variant="secondary"
            onPress={() => openNavigation({ ...vendorCoords(current), address: vendor?.address ?? vendor?.business_name })}
          />
          {vendor?.phone ? <Button title="Call store" variant="ghost" onPress={() => callPhone(vendor.phone)} /> : null}
          {awaitingVendor ? <Muted>Waiting for the {vendorKind} to mark the order ready.</Muted> : null}
          <Button
            title={awaitingVendor ? 'Waiting for order to be ready' : 'Confirm pickup'}
            loading={statusM.isPending}
            disabled={awaitingVendor}
            onPress={() => statusM.mutate('picked_up')}
          />
        </>
      ) : null}

      {['PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED'].includes(status) ? (
        <>
          {/* From the latest poll: shared only with consent and while fresh. */}
          <CustomerLiveLocationRow live={order.customer_live_location} fallbackLabel="delivery address" />
          <Button
            title="Navigate to customer"
            variant="secondary"
            onPress={() =>
              openNavigation({ lat: current.address?.latitude, lng: current.address?.longitude, address: customerAddress })
            }
          />
          {current.address?.contact_phone || current.user?.phone ? (
            <Button title="Call customer" variant="ghost" onPress={() => callPhone(current.address?.contact_phone ?? current.user?.phone)} />
          ) : null}
        </>
      ) : null}

      {status === 'PICKED_UP' ? (
        <Button title="Start delivery" loading={statusM.isPending} onPress={() => statusM.mutate('out_for_delivery')} />
      ) : null}
      {status === 'OUT_FOR_DELIVERY' ? (
        <Button title="I've arrived" loading={statusM.isPending} onPress={() => statusM.mutate('arrived')} />
      ) : null}

      {status === 'ARRIVED' ? (
        <View style={{ marginTop: 12 }}>
          {cashDue ? (
            <Button title={`Cash ${money(codAmount)} collected`} loading={collectM.isPending} onPress={() => collectM.mutate()} />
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

          {!otpVerified ? (
            <View style={{ marginTop: 12 }}>
              <Field
                label="Delivery OTP from customer"
                value={otp}
                onChangeText={(t) => setOtp(t.replace(/\D/g, '').slice(0, 6))}
                keyboardType="number-pad"
                maxLength={6}
                placeholder="6-digit OTP"
              />
              <Row>
                <Button title="Resend" variant="ghost" style={{ flex: 1 }} loading={otpSendM.isPending} onPress={() => otpSendM.mutate()} />
                <Button
                  title="Verify OTP"
                  style={{ flex: 2 }}
                  disabled={otp.length < 4}
                  loading={otpVerifyM.isPending}
                  onPress={() => otpVerifyM.mutate()}
                />
              </Row>
            </View>
          ) : (
            <Badge text="OTP verified" tone="ok" />
          )}

          <Button title={proof ? 'Proof photo attached ✓' : 'Add proof photo (optional)'} variant="ghost" onPress={pickProof} />
          <Button
            title="Complete delivery"
            disabled={!otpVerified || !paymentOk}
            loading={statusM.isPending}
            onPress={complete}
          />
          {!paymentOk ? <Muted style={{ marginTop: 4 }}>Collect and settle cash before completing.</Muted> : null}
        </View>
      ) : null}
    </Card>
  );
}
