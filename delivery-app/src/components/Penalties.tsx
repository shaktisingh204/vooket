import React, { useState } from 'react';
import { View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { listPenalties, type PartnerPenalty } from '@/api/penalties';
import { Badge, Button, Card, Empty, ErrorText, KV, Label, Loading, Muted, Row } from '@/components/ui';
import { formatDate, money } from '@/lib/format';

const STATUS: Record<PartnerPenalty['status'], { text: string; tone: 'danger' | 'ok' | 'neutral' }> = {
  applied: { text: 'Applied', tone: 'danger' },
  waived: { text: 'Waived', tone: 'ok' },
  reversed: { text: 'Reversed', tone: 'neutral' },
};

/**
 * The partner's (or rider's) own penalties: reason, amount, status and job.
 * Applied penalties come off the wallet and the next payout; a waived one is
 * credited back. Questions go to support (no admin contact details here).
 */
export function Penalties({ role }: { role: 'delivery_partner' | 'driver' }) {
  const [page, setPage] = useState(1);
  const q = useQuery({ queryKey: ['penalties', role, page], queryFn: () => listPenalties(role, page) });
  const rows = q.data?.penalties ?? [];
  const summary = q.data?.summary;

  return (
    <View>
      {summary ? (
        <Card>
          <KV k="Applied penalties" v={`${summary.applied_count} · ${money(summary.applied_amount)}`} strong />
          {summary.waived_count > 0 ? <KV k="Waived" v={`${summary.waived_count} · ${money(summary.waived_amount)}`} /> : null}
          <Muted>Applied penalties are deducted from your wallet and next payout. Think one is wrong? Raise it with Support.</Muted>
        </Card>
      ) : null}
      {q.isLoading ? <Loading /> : null}
      <ErrorText>{q.error ? errorMessage(q.error) : null}</ErrorText>
      {!q.isLoading && !q.error && !rows.length ? <Empty text="No penalties. Keep it up!" /> : null}
      {rows.map((p) => {
        const status = STATUS[p.status] ?? STATUS.applied;
        const job = p.order_number ? `Order #${p.order_number}` : p.ride_number ? `Ride #${p.ride_number}` : null;
        const outstanding = Number(p.outstanding_amount) || 0;
        return (
          <Card key={p.id}>
            <Row style={{ justifyContent: 'space-between' }}>
              <Label style={{ flex: 1 }}>{p.reason_label}</Label>
              <Badge text={status.text} tone={status.tone} />
            </Row>
            <KV k="Amount" v={p.status === 'applied' ? `- ${money(p.amount)}` : money(p.amount)} strong />
            {job ? <KV k="Job" v={job} /> : null}
            {p.description ? <Muted>{p.description}</Muted> : null}
            {p.status === 'applied' && outstanding > 0 ? <Muted>{money(outstanding)} will come off your next earnings.</Muted> : null}
            {p.status !== 'applied' && p.waived_reason ? <Muted>Waived: {p.waived_reason}</Muted> : null}
            <Muted>{formatDate(p.created_at)}</Muted>
          </Card>
        );
      })}
      {(q.data?.pagination?.last_page ?? 1) > 1 ? (
        <Row>
          <Button title="Previous" variant="ghost" style={{ flex: 1 }} disabled={page <= 1} onPress={() => setPage(page - 1)} />
          <Muted>
            {page}/{q.data?.pagination?.last_page}
          </Muted>
          <Button title="Next" variant="ghost" style={{ flex: 1 }} disabled={page >= (q.data?.pagination?.last_page ?? 1)} onPress={() => setPage(page + 1)} />
        </Row>
      ) : null}
    </View>
  );
}
