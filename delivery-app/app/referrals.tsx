import React from 'react';
import { Share, Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { referralsApi } from '@/api/referrals';
import { Badge, Body, Button, Card, Empty, ErrorText, KV, Label, Loading, Muted, Screen } from '@/components/ui';
import { formatDate, money } from '@/lib/format';
import { REFERRAL_STATUS_LABELS, referralProgress, referralShareMessage, type ReferralStatus } from '@/lib/referrals';
import { useAuthStore } from '@/store/auth';

const tone = (status: ReferralStatus): 'ok' | 'warn' | 'danger' | 'neutral' | 'brand' =>
  status === 'completed' ? 'ok' : status === 'pending' ? 'warn' : status === 'rejected' ? 'danger' : status === 'approved' ? 'brand' : 'neutral';

/** Delivery partners and riders refer restaurants and stores and earn once they start delivering. */
export default function Referrals() {
  const role = useAuthStore((s) => s.role);
  const q = useQuery({ queryKey: ['restaurant-referrals', role], queryFn: () => referralsApi.mine() });

  if (q.isLoading) return <Loading />;
  if (q.isError || !q.data) {
    return (
      <Screen>
        <ErrorText>{errorMessage(q.error)}</ErrorText>
        <Button title="Retry" variant="secondary" onPress={() => void q.refetch()} />
      </Screen>
    );
  }

  const data = q.data;
  const share = () => {
    if (data.referral_code) void Share.share({ message: referralShareMessage(data.referral_code, data.register_url) });
  };

  return (
    <Screen refreshing={q.isRefetching} onRefresh={() => void q.refetch()}>
      <Card>
        {data.can_refer && data.referral_code ? (
          <>
            <Label>Your referral code</Label>
            <Text selectable accessibilityLabel={`Referral code ${data.referral_code}`} style={{ fontSize: 30, fontWeight: '800', letterSpacing: 4, marginVertical: 6 }}>
              {data.referral_code}
            </Text>
            {data.program ? (
              <Body style={{ marginBottom: 12 }}>
                Earn {money(data.program.incentive_amount)} for every restaurant or store that joins with your code and delivers{' '}
                {data.program.min_delivered_orders} orders within {data.program.window_days} days of approval.
              </Body>
            ) : null}
            <Button title="Share invite" onPress={share} />
          </>
        ) : (
          <Muted>
            {data.program && !data.program.is_enabled ? 'Restaurant referrals are paused right now.' : 'Referrals open once your account is approved.'}
          </Muted>
        )}
      </Card>

      <Card>
        <KV k="Restaurants referred" v={String(data.summary.total)} />
        <KV k="In progress" v={String(data.summary.pending + data.summary.approved)} />
        <KV k="Completed" v={String(data.summary.completed)} />
        <KV k="Still to earn" v={money(data.summary.pending_incentive)} />
        <KV k="Total earned" v={money(data.summary.total_earned)} strong />
      </Card>

      {data.referrals.length === 0 ? (
        <Empty text="No referrals yet. Share your code to get started." />
      ) : (
        data.referrals.map((r) => (
          <Card key={r.id}>
            <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 }}>
              <Body style={{ flex: 1, fontWeight: '700' }}>{r.restaurant_name ?? 'Restaurant'}</Body>
              <Badge text={REFERRAL_STATUS_LABELS[r.status] ?? r.status} tone={tone(r.status)} />
            </View>
            <Muted>Referred {formatDate(r.created_at)}</Muted>
            <Body>{referralProgress(r)}</Body>
            <KV k="Reward" v={money(r.incentive_amount)} strong={r.status === 'completed'} />
          </Card>
        ))
      )}
    </Screen>
  );
}
