import React, { useState } from 'react';
import { Pressable, RefreshControl, ScrollView, Switch, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { Badge, Card, Screen, colors, styles } from '@/components/ui';
import { NotificationBell } from '@/components/NotificationBell';
import { ZoneClosureBanner } from '@/components/ZoneClosureBanner';
import { OrderAlertsInfoCard } from '@/components/OrderAlertsInfoCard';
import { errorMessage } from '@/lib/api';
import { money, shortDate, statusColor, statusLabel } from '@/lib/orderStatus';
import type { VendorDashboard } from '@/lib/types';
import { dashboardApi, storeApi } from '@/repositories/vendor';
import { useAlertStore } from '@/store/alertStore';
import { isDarkStoreStaff, useAuthStore, usesPickPackFlow } from '@/store/authStore';

/** Stage counts the API adds next to the base dashboard counts. */
type Counts = VendorDashboard['counts'] & {
  to_start_orders?: number;
  preparing_orders?: number;
  picking_orders?: number;
  packing_orders?: number;
  in_preparation?: number;
  ready_orders?: number;
  low_stock?: number;
};

function Stat({
  label,
  value,
  hint,
  tone,
  onPress,
}: {
  label: string;
  value: string | number;
  hint?: string;
  tone?: string;
  onPress?: () => void;
}) {
  return (
    <Pressable onPress={onPress} style={{ flexBasis: '48%', flexGrow: 1 }} disabled={!onPress} accessibilityRole={onPress ? 'button' : undefined}>
      <Card style={{ marginBottom: 0 }}>
        <Text style={styles.muted}>{label}</Text>
        <Text style={[styles.h1, { marginTop: 4 }, tone ? { color: tone } : null]}>{value}</Text>
        {hint ? <Text style={[styles.muted, { fontSize: 12, marginTop: 2 }]}>{hint}</Text> : null}
      </Card>
    </Pressable>
  );
}

export default function DashboardScreen() {
  const user = useAuthStore((s) => s.user);
  const refreshProfile = useAuthStore((s) => s.refreshProfile);
  const realtime = useAlertStore((s) => s.realtime);
  const pickPack = usesPickPackFlow(user);
  const staff = isDarkStoreStaff(user);
  const q = useQuery({ queryKey: ['dashboard'], queryFn: () => dashboardApi.get(1), refetchInterval: 60_000 });
  const [isOpen, setIsOpen] = useState<boolean>(user?.vendor?.is_open ?? q.data?.counts.vendor?.is_open ?? true);
  const [toggling, setToggling] = useState(false);
  const [toggleError, setToggleError] = useState<string | null>(null);

  const toggleOpen = async (next: boolean) => {
    setToggling(true);
    setToggleError(null);
    setIsOpen(next);
    try {
      await storeApi.setOpen(next);
      refreshProfile();
    } catch (e) {
      setIsOpen(!next);
      setToggleError(errorMessage(e));
    } finally {
      setToggling(false);
    }
  };

  const c = q.data?.counts as Counts | undefined;
  const inPrep = c ? c.in_preparation ?? c.active_orders : undefined;
  const prepHint = c && pickPack && c.picking_orders !== undefined
    ? `${c.to_start_orders ?? 0} to start · ${c.picking_orders} picking · ${c.packing_orders ?? 0} packing`
    : undefined;

  return (
    <Screen title={user?.vendor?.business_name ?? 'Dashboard'} right={
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 14 }}>
          <Badge text={realtime ? 'LIVE' : 'SYNC'} color={realtime ? colors.success : colors.muted} />
          <NotificationBell />
        </View>
      }>
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={<RefreshControl refreshing={q.isRefetching} onRefresh={() => q.refetch()} />}
      >
        <ZoneClosureBanner />
        <Card>
          <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
            <View style={{ flex: 1 }}>
              <Text style={styles.h2}>{isOpen ? 'Store is open' : 'Store is closed'}</Text>
              <Text style={styles.muted}>
                {isOpen ? 'Customers can place orders now.' : 'You will not receive new orders.'}
              </Text>
            </View>
            <Switch
              value={isOpen}
              onValueChange={toggleOpen}
              disabled={toggling || staff}
              trackColor={{ true: colors.success, false: '#d1d5db' }}
              accessibilityLabel="Store open"
            />
          </View>
          {toggleError ? <Text style={[styles.error, { marginTop: 8, marginBottom: 0 }]}>{toggleError}</Text> : null}
          {staff ? <Text style={[styles.muted, { marginTop: 6, fontSize: 12 }]}>Dark store staff · only the store owner can change status.</Text> : null}
        </Card>

        {q.isError ? <Text style={styles.error}>{errorMessage(q.error)}</Text> : null}

        <OrderAlertsInfoCard />

        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 12, marginBottom: 12 }}>
          <Stat label="Today's orders" value={c?.today_orders ?? '—'} onPress={() => router.push('/orders')} />
          {/* Earnings are owner-only; dark store staff do not see money. */}
          {!staff ? <Stat label="Today's earnings" value={c ? money(c.today_revenue) : '—'} onPress={() => router.push('/earnings')} /> : null}
          <Stat label="Waiting to accept" value={c?.pending_orders ?? '—'} onPress={() => router.push('/orders')} />
          <Stat label={pickPack ? 'In picking / packing' : 'In kitchen'} value={inPrep ?? '—'} hint={prepHint} onPress={() => router.push('/orders')} />
          <Stat label="Ready for pickup" value={c?.ready_orders ?? '—'} onPress={() => router.push('/orders')} />
          <Stat
            label="Low stock"
            value={c?.low_stock ?? '—'}
            tone={c?.low_stock ? colors.warn : undefined}
            onPress={() => router.push({ pathname: '/products', params: { stock: 'low' } })}
          />
          <Stat label="Out of stock" value={c?.out_of_stock ?? '—'} onPress={() => router.push({ pathname: '/products', params: { stock: 'out' } })} />
          <Stat label="Live products" value={c?.active_products ?? '—'} onPress={() => router.push('/products')} />
        </View>

        <Text style={styles.h2}>Recent orders</Text>
        {(q.data?.recent_orders ?? []).length === 0 && !q.isLoading ? <Text style={styles.muted}>No orders yet today.</Text> : null}
        {(q.data?.recent_orders ?? []).map((o) => (
          <Pressable key={o.id} onPress={() => router.push(`/order/${o.id}`)}>
            <Card>
              <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
                <Text style={styles.bold}>#{o.order_number}</Text>
                <Badge text={statusLabel(o.status, pickPack)} color={statusColor(o.status)} />
              </View>
              <Text style={[styles.muted, { marginTop: 4 }]}>
                {o.user?.name ?? 'Customer'} · {money(o.total_amount)} · {shortDate(o.created_at)}
              </Text>
            </Card>
          </Pressable>
        ))}
      </ScrollView>
    </Screen>
  );
}
