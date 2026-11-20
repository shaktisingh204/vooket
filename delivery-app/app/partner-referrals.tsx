import React from 'react';
import { Share, Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { partnerReferralsApi } from '@/api/partnerReferrals';
import { Badge, Body, Button, Card, Empty, ErrorText, KV, Label, Loading, Muted, Screen } from '@/components/ui';
import { formatDate, money } from '@/lib/format';
import { REFERRAL_STATUS_LABELS, type ReferralStatus } from '@/lib/referrals';
import { partnerReferralProgress, partnerShareMessage, programLine } from '@/lib/partnerReferrals';
import { useAuthStore } from '@/store/auth';

const tone = (status: ReferralStatus): 'ok' | 'warn' | 'danger' | 'neutral' | 'brand' =>
  status === 'completed' ? 'ok' : status === 'pending' ? 'warn' : status === 'rejected' ? 'danger' : status === 'approved' ? 'brand' : 'neutral';

/** Delivery partners and riders refer new partners and riders and earn once they start working. */
export default function PartnerReferrals() {
  const role = useAuthStore((s) => s.role);
  const q = useQuery({ queryKey: ['partner-referrals', role], queryFn: () => partnerReferralsApi.mine() });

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
  const openPrograms = data.programs.filter((p) => p.is_enabled);
  const share = () => {
    if (data.referral_code) void Share.share({ message: partnerShareMessage(data.referral_code) });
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
            {openPrograms.map((p) => (
              <Body key={p.referred_type} style={{ marginBottom: 8 }}>
                {programLine(p, money)}
              </Body>
            ))}
            <Button title="Invite a partner" onPress={share} />
          </>
        ) : (
          <Muted>{data.programs.length > 0 && openPrograms.length === 0 ? 'Partner referrals are paused right now.' : 'Referrals open once your account is approved.'}</Muted>
        )}
      </Card>

      <Card>
        <KV k="Partners referred" v={String(data.summary.total)} />
        <KV k="In progress" v={String(data.summary.pending + data.summary.approved)} />
        <KV k="Completed" v={String(data.summary.completed)} />
        <KV k="Still to earn" v={money(data.summary.pending_incentive)} />
        <KV k="Total earned" v={money(data.summary.total_earned)} strong />
      </Card>

      {data.referrals.length === 0 ? (
        <Empty text="No partners referred yet. Share your code to get started." />
      ) : (
        data.referrals.map((r) => (
          <Card key={r.id}>
            <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 }}>
              <Body style={{ flex: 1, fontWeight: '700' }}>{r.partner_name ?? 'New partner'}</Body>
              <Badge text={REFERRAL_STATUS_LABELS[r.status] ?? r.status} tone={tone(r.status)} />
            </View>
            <Muted>
              {r.referred_type === 'driver' ? 'Rider' : 'Delivery partner'} · referred {formatDate(r.created_at)}
            </Muted>
            <Body>{partnerReferralProgress(r)}</Body>
            <KV k="Reward" v={money(r.incentive_amount)} strong={r.status === 'completed'} />
          </Card>
        ))
      )}
    </Screen>
  );
}
