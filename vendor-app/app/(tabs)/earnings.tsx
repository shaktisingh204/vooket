import React, { useState } from 'react';
import { ActivityIndicator, FlatList, Pressable, RefreshControl, Text, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { Badge, Button, Card, Row, Screen, Segmented, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { money, shortDate } from '@/lib/orderStatus';
import { payoutStatusColor, periodLabel, settlementStatusColor, titleCase } from '@/lib/payoutFormat';
import type { Payout, Settlement } from '@/lib/accountTypes';
import type { EarningRow, Paginated, VendorProfile } from '@/lib/types';
import { payoutsApi } from '@/repositories/account';
import { earningsApi, penaltiesApi } from '@/repositories/vendor';
import { summariseMonth } from '@/lib/penalties';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

type Tab = 'orders' | 'settlements' | 'payouts';
type Item = EarningRow | Settlement | Payout;

const pageInfo = <T,>(last: Paginated<T>) => (last.current_page < last.last_page ? last.current_page + 1 : undefined);

function OrderEarning({ item }: { item: EarningRow }) {
  return (
    <Card>
      <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 }}>
        <Text style={styles.bold}>#{item.order_number}</Text>
        <Badge text={titleCase(item.settlement_status)} color={item.settlement_status === 'settled' || item.settlement_status === 'paid' ? colors.success : colors.warn} />
      </View>
      <Text style={[styles.muted, { fontSize: 12, marginBottom: 4 }]}>{shortDate(item.created_at)}</Text>
      <Row label="Subtotal (incl. tax)" value={money(item.subtotal)} />
      {Number(item.vendor_discount ?? 0) > 0 ? (
        <Row label={`Coupon${item.coupon_code ? ` ${item.coupon_code}` : ''} (your share)`} value={`- ${money(item.vendor_discount)}`} />
      ) : null}
      <Row label="Commission" value={`- ${money(item.commission)}`} />
      {Number(item.adjustment ?? 0) !== 0 ? (
        <Row label="Adjustment" value={`${Number(item.adjustment) < 0 ? '- ' : '+ '}${money(Math.abs(Number(item.adjustment)))}`} />
      ) : null}
      <Row label="Your payout" value={money(item.payout)} bold />
      {Number(item.platform_discount ?? 0) > 0 ? (
        <Text style={[styles.muted, { fontSize: 12, marginTop: 4 }]}>
          Coupon {money(item.platform_discount)} funded by the platform, not deducted.
        </Text>
      ) : null}
      {Number(item.tax) > 0 ? (
        <Text style={[styles.muted, { fontSize: 12, marginTop: 2 }]}>Includes tax {money(item.tax)} (not deducted).</Text>
      ) : null}
    </Card>
  );
}

function SettlementCard({ item }: { item: Settlement }) {
  return (
    <Pressable onPress={() => router.push(`/settlement/${item.id}`)} accessibilityRole="button">
      <Card>
        <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 }}>
          <Text style={styles.bold}>{item.settlement_number}</Text>
          <Badge text={titleCase(item.status)} color={settlementStatusColor(item.status)} />
        </View>
        <Text style={[styles.muted, { fontSize: 12, marginBottom: 4 }]}>
          {periodLabel(item)}
          {item.settlement_items_count ? ` · ${item.settlement_items_count} item${item.settlement_items_count > 1 ? 's' : ''}` : ''}
        </Text>
        <Row label="Gross" value={money(item.gross_earnings)} />
        <Row label="Commission" value={`- ${money(item.total_commission)}`} />
        <Row label="Net payable" value={money(item.net_payable)} bold />
        {item.outstanding !== undefined && item.outstanding !== null && Number(item.outstanding) > 0 ? (
          <Row label="Still owed" value={money(item.outstanding)} />
        ) : null}
      </Card>
    </Pressable>
  );
}

function PayoutCard({ item }: { item: Payout }) {
  const utr = item.utr ?? item.provider_reference;
  return (
    <Card>
      <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 }}>
        <Text style={styles.bold}>{money(item.amount)}</Text>
        <Badge text={titleCase(item.status)} color={payoutStatusColor(item.status)} />
      </View>
      <Text style={[styles.muted, { fontSize: 12, marginBottom: 4 }]}>
        {item.payout_number} · requested {shortDate(item.created_at)}
      </Text>
      {item.bank_name || item.bank_account_number ? (
        <Row label="To" value={`${item.bank_name ?? 'Bank'}${item.bank_account_number ? ` •••• ${item.bank_account_number.slice(-4)}` : ''}`} />
      ) : null}
      {item.processed_at ? <Row label="Processed" value={shortDate(item.processed_at)} /> : null}
      {utr ? <Row label="Bank reference (UTR)" value={utr} /> : null}
      {(item.linked_settlements ?? []).length ? (
        <Row label="Settlements" value={(item.linked_settlements ?? []).map((s) => s.settlement_number).join(', ')} />
      ) : null}
      {item.failure_reason ? <Text style={[styles.error, { marginTop: 6, marginBottom: 0 }]}>{item.failure_reason}</Text> : null}
      {item.admin_remark ? <Text style={[styles.muted, { marginTop: 6 }]}>Note: {item.admin_remark}</Text> : null}
    </Card>
  );
}

export default function EarningsScreen() {
  const user = useAuthStore((s) => s.user);
  const staff = isDarkStoreStaff(user);
  const vendor = user?.vendor as (VendorProfile & { bank_account_number?: string | null }) | null | undefined;
  const [tab, setTab] = useState<Tab>('orders');

  const overview = useQuery({ queryKey: ['earnings', 'overview'], queryFn: earningsApi.overview, enabled: !staff });
  const penalties = useQuery({ queryKey: ['penalties', 1], queryFn: () => penaltiesApi.list(1), enabled: !staff });
  const orders = useInfiniteQuery({
    queryKey: ['earnings', 'orders'],
    queryFn: ({ pageParam }) => earningsApi.orders(pageParam),
    initialPageParam: 1,
    getNextPageParam: pageInfo,
    enabled: !staff && tab === 'orders',
  });
  const settlements = useInfiniteQuery({
    queryKey: ['earnings', 'settlements'],
    queryFn: ({ pageParam }) => payoutsApi.settlements(pageParam),
    initialPageParam: 1,
    getNextPageParam: pageInfo,
    enabled: !staff && tab === 'settlements',
  });
  const payouts = useInfiniteQuery({
    queryKey: ['earnings', 'payouts'],
    queryFn: ({ pageParam }) => payoutsApi.payouts(pageParam),
    initialPageParam: 1,
    getNextPageParam: pageInfo,
    enabled: !staff && tab === 'payouts',
  });

  // Earnings, settlements and payouts belong to the owner; staff never reach this tab.
  if (staff) {
    return (
      <Screen title="Earnings">
        <View style={styles.center}>
          <Text style={styles.muted}>Earnings are visible to the store owner only.</Text>
        </View>
      </Screen>
    );
  }

  const active = tab === 'orders' ? orders : tab === 'settlements' ? settlements : payouts;
  const data = ((active.data?.pages ?? []) as Paginated<Item>[]).flatMap((p) => p.data);
  const o = overview.data;
  const penaltySummary = penalties.data ? penalties.data.summary ?? summariseMonth(penalties.data.penalties) : null;
  const empty =
    tab === 'orders' ? 'No completed orders yet.' : tab === 'settlements' ? 'No settlements yet.' : 'No payouts requested yet.';

  return (
    <Screen title="Earnings">
      <FlatList<Item>
        data={data}
        keyExtractor={(r, i) => `${tab}-${'order_id' in r ? r.order_id : r.id}-${i}`}
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={false}
            onRefresh={() => {
              overview.refetch();
              penalties.refetch();
              active.refetch();
            }}
          />
        }
        ListHeaderComponent={
          <View>
            <Card>
              <Text style={styles.muted}>Wallet balance</Text>
              <Text style={[styles.h1, { marginVertical: 4 }]}>{o ? money(o.wallet?.balance) : '—'}</Text>
              {overview.isError ? <Text style={styles.error}>{errorMessage(overview.error)}</Text> : null}
              <Row label="Due for settlement" value={o ? money(o.due_settlement) : '—'} />
              <Row label="Total settled (paid out)" value={o ? money(o.total_settled) : '—'} />
              <Row label="Pending payouts" value={o ? money(o.pending_payouts) : '—'} />
              {o?.max_withdrawable_amount !== undefined ? <Row label="Withdrawable now" value={money(o.max_withdrawable_amount)} bold /> : null}
              <View style={{ flexDirection: 'row', gap: 10, marginTop: 12 }}>
                <Button title="Request payout" onPress={() => router.push('/payout-request')} style={{ flex: 1 }} />
                <Button title="Bank details" variant="secondary" onPress={() => router.push('/bank-details')} style={{ flex: 1 }} />
              </View>
              {!vendor?.bank_account_number ? (
                <Pressable onPress={() => router.push('/bank-details')} style={{ flexDirection: 'row', gap: 6, alignItems: 'center', marginTop: 10 }}>
                  <Ionicons name="alert-circle-outline" size={16} color={colors.warn} />
                  <Text style={{ color: colors.warn, fontSize: 13 }}>Add bank details to receive payouts.</Text>
                </Pressable>
              ) : null}
            </Card>
            {penaltySummary ? (
              <Pressable onPress={() => router.push('/penalties')} accessibilityRole="button" accessibilityLabel="View penalties">
                <Card style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
                  <Ionicons name="alert-circle-outline" size={22} color={penaltySummary.count > 0 ? colors.primary : colors.muted} />
                  <View style={{ flex: 1 }}>
                    <Text style={styles.bold}>Penalties this month</Text>
                    <Text style={styles.muted}>
                      {penaltySummary.count > 0
                        ? `${penaltySummary.count} · ${money(penaltySummary.total_amount)} deducted from settlements`
                        : 'None. See the penalty policy.'}
                    </Text>
                  </View>
                  <Ionicons name="chevron-forward" size={18} color={colors.muted} />
                </Card>
              </Pressable>
            ) : null}
            <Segmented<Tab>
              options={[
                { key: 'orders', label: 'Orders' },
                { key: 'settlements', label: 'Settlements' },
                { key: 'payouts', label: 'Payouts' },
              ]}
              value={tab}
              onChange={setTab}
            />
            {active.isLoading ? <ActivityIndicator color={colors.primary} style={{ marginVertical: 12 }} /> : null}
            {active.isError ? <Text style={[styles.error, { marginTop: 8 }]}>{errorMessage(active.error)}</Text> : null}
            {!active.isLoading && !active.isError && data.length === 0 ? <Text style={[styles.muted, { marginTop: 8 }]}>{empty}</Text> : null}
          </View>
        }
        renderItem={({ item }) =>
          'order_id' in item ? (
            <OrderEarning item={item} />
          ) : 'settlement_number' in item ? (
            <SettlementCard item={item} />
          ) : (
            <PayoutCard item={item} />
          )
        }
        onEndReached={() => active.hasNextPage && !active.isFetchingNextPage && active.fetchNextPage()}
        ListFooterComponent={active.isFetchingNextPage ? <ActivityIndicator color={colors.primary} /> : null}
      />
    </Screen>
  );
}
