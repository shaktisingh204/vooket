import React, { useState } from 'react';
import { View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { ApiError, errorMessage } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import type { EarningPeriod } from '@/api/types';
import { Badge, Button, Card, Empty, ErrorText, KV, Label, Loading, Muted, Row, Screen, Segmented, Title } from '@/components/ui';
import { formatDate, money, titleCase } from '@/lib/format';
import { useAuthStore } from '@/store/auth';

export default function Earnings() {
  const role = useAuthStore((s) => s.role);
  return (
    <Screen>
      <Title sub="Daily summary and every job">Earnings</Title>
      {role === 'driver' ? <DriverEarnings /> : <PartnerEarnings />}
    </Screen>
  );
}

function Summary({
  today,
  week,
  month,
  total,
  cashPayable,
  cashPayableLimit,
}: {
  today?: number;
  week?: number;
  month?: number;
  total?: number;
  cashPayable?: number;
  cashPayableLimit?: number;
}) {
  return (
    <Card>
      <Row style={{ justifyContent: 'space-between' }}>
        <Label>Today</Label>
        <Label>{money(today)}</Label>
      </Row>
      <KV k="This week" v={money(week)} />
      <KV k="This month" v={money(month)} />
      <KV k="All time" v={money(total)} strong />
      {(cashPayable ?? 0) > 0 ? (
        <KV k={cashPayableLimit ? `Cash payable (limit ${money(cashPayableLimit)})` : 'Cash payable'} v={money(cashPayable)} strong />
      ) : null}
    </Card>
  );
}

function PartnerEarnings() {
  const [period, setPeriod] = useState<EarningPeriod>('today');
  const [page, setPage] = useState(1);
  const q = useQuery({
    queryKey: ['earnings', 'delivery_partner', period, page],
    queryFn: () => partnerApi.earnings({ period, page, per_page: 20 }),
  });
  const rows = q.data?.earnings?.data ?? [];
  const last = q.data?.earnings?.last_page ?? 1;

  return (
    <View>
      {q.data ? <Summary
          today={q.data.today}
          week={q.data.this_week}
          month={q.data.this_month}
          total={q.data.total}
          cashPayable={q.data.payout?.cash_payable}
          cashPayableLimit={q.data.payout?.cash_payable_limit}
        /> : null}
      <Segmented
        value={period}
        onChange={(p) => {
          setPeriod(p);
          setPage(1);
        }}
        options={[
          { value: 'today', label: 'Today' },
          { value: 'week', label: 'Week' },
          { value: 'month', label: 'Month' },
          { value: 'all', label: 'All' },
        ]}
      />
      {q.isLoading ? <Loading /> : null}
      <ErrorText>{q.error ? errorMessage(q.error) : null}</ErrorText>
      {!q.isLoading && !rows.length ? <Empty text="No deliveries in this period." /> : null}
      {rows.map((r) => (
        <Card key={r.id}>
          <Row style={{ justifyContent: 'space-between' }}>
            <Label>#{r.order_number ?? r.earning_number}</Label>
            <Badge text={titleCase(r.status)} tone={r.status === 'paid' ? 'ok' : 'neutral'} />
          </Row>
          <KV k="Earning" v={money(r.amount)} strong />
          {r.vendor_name ? <KV k="From" v={r.vendor_name} /> : null}
          {r.breakdown?.distance_km != null ? <KV k="Distance" v={`${r.breakdown.distance_km} km`} /> : null}
          <Muted>{formatDate(r.delivered_at ?? r.created_at)}</Muted>
        </Card>
      ))}
      <Pager page={page} last={last} onChange={setPage} />
    </View>
  );
}

function DriverEarnings() {
  const [page, setPage] = useState(1);
  const summary = useQuery({ queryKey: ['earnings', 'driver', 'summary'], queryFn: driverApi.earnings });
  const rides = useQuery({ queryKey: ['earnings', 'driver', 'rides', page], queryFn: () => driverApi.rideEarnings(page) });
  const notDeployed = rides.error instanceof ApiError && rides.error.status === 404;
  const rows = rides.data?.data ?? [];

  return (
    <View>
      {summary.data ? (
        <Summary
          today={summary.data.today}
          week={summary.data.this_week}
          month={summary.data.this_month}
          total={summary.data.total}
          cashPayable={summary.data.payout?.cash_payable}
          cashPayableLimit={summary.data.payout?.cash_payable_limit}
        />
      ) : summary.isLoading ? (
        <Loading />
      ) : null}
      <Label>Per ride</Label>
      {rides.isLoading ? <Loading /> : null}
      {notDeployed ? <Empty text="Per-ride earnings will appear here soon." /> : <ErrorText>{rides.error ? errorMessage(rides.error) : null}</ErrorText>}
      {!rides.isLoading && !rides.error && !rows.length ? <Empty text="No rides yet." /> : null}
      {rows.map((r, i) => (
        <Card key={r.id ?? r.ride_id ?? i}>
          <Row style={{ justifyContent: 'space-between' }}>
            <Label>#{r.ride_number ?? r.ride_id}</Label>
            {r.status ? <Badge text={titleCase(r.status)} /> : null}
          </Row>
          <KV k="Your earning" v={money(r.payout ?? r.amount)} strong />
          {r.fare != null ? <KV k="Fare" v={money(r.fare)} /> : null}
          {r.commission != null ? <KV k="Commission" v={money(r.commission)} /> : null}
          {r.pickup_address ? <Muted>{r.pickup_address} → {r.destination_address ?? ''}</Muted> : null}
          <Muted>{formatDate(r.completed_at ?? r.created_at)}</Muted>
        </Card>
      ))}
      <Pager page={page} last={rides.data?.last_page ?? 1} onChange={setPage} />
    </View>
  );
}

export function Pager({ page, last, onChange }: { page: number; last: number; onChange: (p: number) => void }) {
  if (last <= 1) return null;
  return (
    <Row>
      <Button title="Previous" variant="ghost" style={{ flex: 1 }} disabled={page <= 1} onPress={() => onChange(page - 1)} />
      <Muted>
        {page}/{last}
      </Muted>
      <Button title="Next" variant="ghost" style={{ flex: 1 }} disabled={page >= last} onPress={() => onChange(page + 1)} />
    </Row>
  );
}
