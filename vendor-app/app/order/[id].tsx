import React, { useState } from 'react';
import { Alert, Linking, Modal, Pressable, RefreshControl, ScrollView, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useLocalSearchParams } from 'expo-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Badge, Button, Card, Empty, Field, Loading, Row, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { ORDER_POLL_MS } from '@/lib/config';
import { isNewOrder, money, orderActions, shortDate, statusColor, statusLabel, type OrderAction } from '@/lib/orderStatus';
import { groupedCustomizations, itemCustomizations, itemLineTotal, itemTitle } from '@/lib/orderItems';
import { cancellationPayload, penaltyWarning, REJECT_REASONS, type PenaltyReason } from '@/lib/penalties';
import { ordersApi, penaltiesApi } from '@/repositories/vendor';
import { useAlertStore } from '@/store/alertStore';
import { PrintBillButtons } from '@/components/PrintBillButtons';
import { isDarkStoreStaff, useAuthStore, usesPickPackFlow } from '@/store/authStore';

export default function OrderDetailScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const orderId = Number(id);
  const qc = useQueryClient();
  const user = useAuthStore((s) => s.user);
  const pickPack = usesPickPackFlow(user);
  const staff = isDarkStoreStaff(user);
  // Dark stores are platform-operated and never charged penalties.
  const darkStore = !staff && !!user?.vendor?.is_dark_store;
  const realtime = useAlertStore((s) => s.realtime);
  const dismissAlert = useAlertStore((s) => s.dismiss);
  const [rejectOpen, setRejectOpen] = useState(false);
  const [reasonCode, setReasonCode] = useState<PenaltyReason | null>(null);
  const [details, setDetails] = useState('');

  const q = useQuery({
    queryKey: ['orders', 'detail', orderId],
    queryFn: () => ordersApi.get(orderId),
    enabled: Number.isFinite(orderId),
    refetchInterval: realtime ? false : ORDER_POLL_MS,
  });

  // Penalty rules for the warning in the reject sheet. Money is owner-only:
  // dark-store staff get a generic warning instead.
  const penaltyRules = useQuery({
    queryKey: ['penalties', 1],
    queryFn: () => penaltiesApi.list(1),
    enabled: rejectOpen && !staff && !darkStore,
    staleTime: 5 * 60_000,
  });

  const mutation = useMutation({
    mutationFn: async (action: OrderAction | { kind: 'reject-confirm'; reason: string; reasonCode: PenaltyReason }) => {
      switch (action.kind) {
        case 'accept':
          return ordersApi.accept(orderId);
        case 'picking':
          return ordersApi.picking(orderId);
        case 'packing':
          return ordersApi.packing(orderId);
        case 'status':
          return ordersApi.setStatus(orderId, action.status);
        case 'reject-confirm':
          return ordersApi.reject(orderId, action.reason, action.reasonCode);
        default:
          return undefined;
      }
    },
    onSuccess: () => {
      dismissAlert(orderId);
      setRejectOpen(false);
      setReasonCode(null);
      setDetails('');
      qc.invalidateQueries({ queryKey: ['penalties'] });
      qc.invalidateQueries({ queryKey: ['orders'] });
      qc.invalidateQueries({ queryKey: ['dashboard'] });
    },
    onError: (e) => {
      Alert.alert('Could not update order', errorMessage(e));
      // A 409 means the order moved on (customer/admin cancel, partner pickup): reload it.
      qc.invalidateQueries({ queryKey: ['orders'] });
    },
  });

  if (q.isLoading) return <Screen title="Order" back><Loading /></Screen>;
  if (q.isError || !q.data)
    return (
      <Screen title="Order" back>
        <Empty text={q.error ? errorMessage(q.error) : 'Order not found'} onRetry={() => q.refetch()} />
      </Screen>
    );

  const o = q.data;
  const actions = orderActions(o, pickPack);
  const rejecting = isNewOrder(o.status);
  const partner = o.deliveryPartner ?? o.delivery_partner;
  const history = o.statusHistory ?? o.status_history ?? [];
  const rejectPayload = cancellationPayload(reasonCode, details);

  const labelFor = (a: OrderAction): string => {
    switch (a.kind) {
      case 'accept':
        return 'Accept order';
      case 'reject':
        return rejecting ? 'Reject' : 'Cancel order';
      case 'picking':
        return 'Start picking';
      case 'packing':
        return 'Start packing';
      case 'status':
        return a.label;
    }
  };

  return (
    <Screen title={`#${o.order_number}`} back>
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={<RefreshControl refreshing={q.isRefetching} onRefresh={() => q.refetch()} />}
      >
        <Card>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
            <Badge text={statusLabel(o.status, pickPack)} color={statusColor(o.status)} />
            <Text style={styles.muted}>{shortDate(o.created_at)}</Text>
          </View>
          {o.timing_type === 'scheduled' && o.scheduled_at ? (
            <Text style={[styles.text, { marginTop: 8 }]}>Scheduled for {shortDate(o.scheduled_at)}</Text>
          ) : null}
          <Text style={[styles.muted, { marginTop: 8 }]}>
            {o.order_type} · {(o.payment_method ?? '—').toUpperCase()} · {o.payment_status}
          </Text>
          {o.cancel_reason ? <Text style={[styles.error, { marginTop: 8 }]}>Cancelled: {o.cancel_reason}</Text> : null}
        </Card>

        <Card>
          <Text style={styles.h2}>{pickPack ? 'Items to pick' : 'Items'}</Text>
          {(o.items ?? []).map((it, idx) => (
            <View key={it.id ?? idx} style={{ paddingVertical: 6, borderBottomWidth: idx < (o.items?.length ?? 0) - 1 ? 1 : 0, borderColor: colors.border }}>
              <Row label={itemTitle(it)} value={money(itemLineTotal(it))} />
              {groupedCustomizations(it).map((g, gi) => (
                <Text key={gi} style={[styles.text, { fontSize: 13, marginTop: 2, paddingLeft: 12 }]}>
                  {g.group ? <Text style={styles.bold}>{g.group}: </Text> : null}
                  {g.options.map((c) => `${c.option_name}${c.price > 0 ? ` (+${money(c.price)})` : ''}`).join(', ')}
                </Text>
              ))}
              {it.quantity > 1 ? (
                <Text style={[styles.muted, { fontSize: 12, paddingLeft: 12 }]}>
                  {money(it.unit_price)} each{itemCustomizations(it).some((c) => c.price > 0) ? ' incl. options' : ''}
                </Text>
              ) : null}
              {it.vendor_unit_price != null ? (
                <Text style={[styles.muted, { fontSize: 12, paddingLeft: 12 }]} accessibilityLabel="Your price">
                  Your price {money(it.vendor_unit_price)} × {it.quantity} = {money(Number(it.vendor_unit_price) * Number(it.quantity || 0))}
                </Text>
              ) : null}
              {Number(it.refunded_amount ?? 0) > 0 ? (
                <Text style={[styles.muted, { fontSize: 12, paddingLeft: 12 }]}>Refunded {money(it.refunded_amount)}</Text>
              ) : null}
              {it.special_instructions ? <Text style={[styles.muted, { fontSize: 12 }]}>Note: {it.special_instructions}</Text> : null}
            </View>
          ))}
          {o.customer_note ? <Text style={[styles.text, { marginTop: 8 }]}>Customer note: {o.customer_note}</Text> : null}
        </Card>

        <Card>
          <Row label="Subtotal" value={money(o.subtotal)} />
          {Number(o.discount_amount ?? 0) > 0 ? <Row label="Discount" value={`- ${money(o.discount_amount)}`} /> : null}
          {Number(o.packaging_fee ?? 0) > 0 ? <Row label="Packaging" value={money(o.packaging_fee)} /> : null}
          <Row label="Tax" value={money(o.tax_amount)} />
          <Row label="Delivery" value={money(o.delivery_fee)} />
          <Row label="Total" value={money(o.total_amount)} bold />
        </Card>

        <Card>
          <Text style={styles.h2}>Customer</Text>
          <Text style={styles.text}>{o.user?.name ?? 'Customer'}</Text>
          {o.user?.phone ? (
            <Pressable onPress={() => Linking.openURL(`tel:${o.user?.phone}`)}>
              <Text style={{ color: colors.primary, marginTop: 4 }}>Call {o.user.phone}</Text>
            </Pressable>
          ) : null}
          {partner?.user ? (
            <>
              <Text style={[styles.h2, { marginTop: 12 }]}>Delivery partner</Text>
              <Text style={styles.text}>{partner.user.name}</Text>
              {partner.user.phone ? (
                <Pressable onPress={() => Linking.openURL(`tel:${partner.user?.phone}`)}>
                  <Text style={{ color: colors.primary, marginTop: 4 }}>Call {partner.user.phone}</Text>
                </Pressable>
              ) : null}
            </>
          ) : null}
        </Card>

        {actions.length ? (
          <View style={{ gap: 10, marginBottom: 12 }}>
            {actions.map((a) => (
              <Button
                key={a.kind + ('status' in a ? a.status : '')}
                title={labelFor(a)}
                variant={a.kind === 'reject' ? 'danger' : 'primary'}
                loading={mutation.isPending && mutation.variables?.kind === a.kind}
                disabled={mutation.isPending}
                onPress={() => (a.kind === 'reject' ? setRejectOpen(true) : mutation.mutate(a))}
              />
            ))}
          </View>
        ) : null}

        <PrintBillButtons orderId={o.id} />

        {history.length ? (
          <Card>
            <Text style={styles.h2}>Timeline</Text>
            {history.map((h) => (
              <Row key={h.id} label={statusLabel(h.status, pickPack)} value={shortDate(h.created_at)} />
            ))}
          </Card>
        ) : null}
      </ScrollView>

      <Modal visible={rejectOpen} transparent animationType="slide" onRequestClose={() => setRejectOpen(false)}>
        <View style={{ flex: 1, justifyContent: 'flex-end', backgroundColor: 'rgba(0,0,0,0.35)' }}>
          <View style={{ backgroundColor: '#fff', padding: 16, borderTopLeftRadius: 16, borderTopRightRadius: 16 }}>
            <Text style={styles.h2}>{rejecting ? 'Reject' : 'Cancel'} order #{o.order_number}</Text>
            <Text style={[styles.label, { marginBottom: 6 }]}>Why? (required)</Text>
            <View accessibilityRole="radiogroup" style={{ gap: 8, marginBottom: 12 }}>
              {REJECT_REASONS.map((r) => {
                const selected = reasonCode === r.code;
                return (
                  <Pressable
                    key={r.code}
                    onPress={() => setReasonCode(r.code)}
                    accessibilityRole="radio"
                    accessibilityLabel={r.label}
                    accessibilityState={{ checked: selected }}
                    style={{
                      flexDirection: 'row',
                      alignItems: 'center',
                      gap: 10,
                      padding: 10,
                      borderRadius: 10,
                      borderWidth: 1,
                      borderColor: selected ? colors.primary : colors.border,
                      backgroundColor: selected ? '#fff7f7' : '#fff',
                    }}
                  >
                    <Ionicons name={selected ? 'radio-button-on' : 'radio-button-off'} size={20} color={selected ? colors.primary : colors.muted} />
                    <View style={{ flex: 1 }}>
                      <Text style={styles.bold}>{r.label}</Text>
                      <Text style={[styles.muted, { fontSize: 12 }]}>{r.hint}</Text>
                    </View>
                  </Pressable>
                );
              })}
            </View>
            <Field
              label={reasonCode === 'other' ? 'Reason for the customer' : 'Details for the customer (optional)'}
              value={details}
              onChangeText={setDetails}
              placeholder={reasonCode === 'other' ? 'Tell the customer why' : 'e.g. which item is unavailable'}
              maxLength={200}
            />
            <View
              accessibilityRole="alert"
              style={{ flexDirection: 'row', gap: 8, padding: 10, borderRadius: 10, backgroundColor: '#fffbeb', marginBottom: 12 }}
            >
              <Ionicons name="warning-outline" size={18} color={colors.warn} />
              <Text testID="penalty-warning" style={{ flex: 1, color: colors.warn, fontSize: 13 }}>
                {penaltyWarning(reasonCode, o, darkStore ? [] : staff || penaltyRules.isError ? undefined : penaltyRules.data?.rules)}
              </Text>
            </View>
            <Button
              title={rejecting ? 'Reject order' : 'Cancel order'}
              variant="danger"
              disabled={!rejectPayload || (!staff && !darkStore && penaltyRules.isLoading)}
              loading={mutation.isPending}
              onPress={() =>
                rejectPayload &&
                mutation.mutate({ kind: 'reject-confirm', reason: rejectPayload.reason, reasonCode: rejectPayload.reason_code })
              }
            />
            <Button title="Keep order" variant="ghost" onPress={() => setRejectOpen(false)} style={{ marginTop: 8 }} />
          </View>
        </View>
      </Modal>
    </Screen>
  );
}
