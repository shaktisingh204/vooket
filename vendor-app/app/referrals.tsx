import React from 'react';
import { RefreshControl, ScrollView, Share, Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { Badge, Button, Card, Empty, Loading, Row, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { money, shortDate } from '@/lib/orderStatus';
import { REFERRAL_STATUS_LABELS, referralProgress, referralShareMessage, type ReferralStatus } from '@/lib/referrals';
import { referralsApi } from '@/repositories/referrals';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

const statusColor = (status: ReferralStatus): string =>
  status === 'completed' ? colors.success : status === 'rejected' ? colors.primary : status === 'pending' ? colors.warn : colors.muted;

/** Owner only: share the referral code with other restaurants and track referral rewards. */
export default function ReferralsScreen() {
  const staff = isDarkStoreStaff(useAuthStore((s) => s.user));
  const q = useQuery({ queryKey: ['restaurant-referrals'], queryFn: () => referralsApi.mine(), enabled: !staff });

  if (staff) {
    return (
      <Screen title="Refer a restaurant" back>
        <Empty text="Referrals are available to the store owner only." />
      </Screen>
    );
  }
  if (q.isLoading) {
    return (
      <Screen title="Refer a restaurant" back>
        <Loading />
      </Screen>
    );
  }
  if (q.isError || !q.data) {
    return (
      <Screen title="Refer a restaurant" back>
        <Empty text={errorMessage(q.error)} onRetry={() => q.refetch()} />
      </Screen>
    );
  }

  const data = q.data;
  const share = () => {
    if (!data.referral_code) return;
    void Share.share({ message: referralShareMessage(data.referral_code, data.register_url) });
  };

  return (
    <Screen title="Refer a restaurant" back>
      <ScrollView contentContainerStyle={styles.content} refreshControl={<RefreshControl refreshing={q.isRefetching} onRefresh={() => q.refetch()} />}>
        <Card>
          {data.can_refer && data.referral_code ? (
            <>
              <Text style={styles.muted}>Your referral code</Text>
              <Text selectable accessibilityLabel={`Referral code ${data.referral_code}`} style={{ fontSize: 30, fontWeight: '800', letterSpacing: 4, color: colors.text, marginVertical: 6 }}>
                {data.referral_code}
              </Text>
              {data.program ? (
                <Text style={[styles.text, { marginBottom: 12 }]}>
                  Earn {money(data.program.incentive_amount)} for every restaurant or store that joins with your code and delivers{' '}
                  {data.program.min_delivered_orders} orders within {data.program.window_days} days of approval.
                </Text>
              ) : null}
              <Button title="Share invite" onPress={share} />
            </>
          ) : (
            <Text style={styles.muted}>
              {data.program && !data.program.is_enabled ? 'Restaurant referrals are paused right now.' : 'Referrals open once your business is approved.'}
            </Text>
          )}
        </Card>

        <Card>
          <Row label="Restaurants referred" value={String(data.summary.total)} />
          <Row label="In progress" value={String(data.summary.pending + data.summary.approved)} />
          <Row label="Completed" value={String(data.summary.completed)} />
          <Row label="Still to earn" value={money(data.summary.pending_incentive)} />
          <Row label="Total earned" value={money(data.summary.total_earned)} bold />
        </Card>

        {data.referrals.length === 0 ? (
          <Text style={[styles.muted, { textAlign: 'center', marginTop: 12 }]}>No referrals yet. Share your code to get started.</Text>
        ) : (
          data.referrals.map((r) => (
            <Card key={r.id}>
              <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 }}>
                <Text style={[styles.bold, { flex: 1 }]}>{r.restaurant_name ?? 'Restaurant'}</Text>
                <Badge text={REFERRAL_STATUS_LABELS[r.status] ?? r.status} color={statusColor(r.status)} />
              </View>
              <Text style={[styles.muted, { fontSize: 12, marginBottom: 4 }]}>Referred {shortDate(r.created_at)}</Text>
              <Text style={styles.text}>{referralProgress(r)}</Text>
              <Row label="Reward" value={money(r.incentive_amount)} bold={r.status === 'completed'} />
            </Card>
          ))
        )}
      </ScrollView>
    </Screen>
  );
}
