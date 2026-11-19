import React, { useState } from 'react';
import { Alert } from 'react-native';
import { router } from 'expo-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import { Badge, Button, Card, Empty, ErrorText, Field, KV, Label, Loading, Muted, Row, Screen, Segmented, Title, colors } from '@/components/ui';
import { formatDate, money, titleCase, toNum } from '@/lib/format';
import { useAuthStore } from '@/store/auth';

type Tab = 'transactions' | 'settlements' | 'records';

const isPaid = (status: string) => ['success', 'completed', 'paid'].includes(status.toLowerCase());

export default function Wallet() {
  const role = useAuthStore((s) => s.role);
  const qc = useQueryClient();
  const repo = role === 'driver' ? driverApi : partnerApi;
  const [tab, setTab] = useState<Tab>('transactions');
  const [amount, setAmount] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const wallet = useQuery({ queryKey: ['wallet', role], queryFn: () => repo.wallet() });
  const earnings = useQuery({
    queryKey: ['earnings', role, 'payout'],
    queryFn: () => (role === 'driver' ? driverApi.earnings() : partnerApi.earnings({ period: 'today', per_page: 1 })),
  });
  const txns = useQuery({ queryKey: ['wallet', role, 'txns'], queryFn: () => repo.walletTransactions({ per_page: 30 }), enabled: tab === 'transactions' });
  const payouts = useQuery({ queryKey: ['wallet', role, 'payouts'], queryFn: () => repo.withdrawals({ per_page: 30 }), enabled: tab === 'settlements' });
  const settlements = useQuery({ queryKey: ['wallet', role, 'settlement-records'], queryFn: () => repo.settlements({ per_page: 30 }), enabled: tab === 'records' });

  const payout = earnings.data?.payout;
  const cashPayable = toNum(wallet.data?.cash_payable ?? payout?.cash_payable);
  const overCashLimit = !wallet.data?.cash_float_required && toNum(payout?.cash_payable_limit) > 0 && cashPayable >= toNum(payout?.cash_payable_limit);

  const withdraw = async () => {
    const n = Number(amount);
    if (!Number.isFinite(n) || n <= 0) {
      setError('Enter a valid amount');
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await repo.requestWithdrawal(n);
      setAmount('');
      Alert.alert('Requested', 'Your payout request was submitted.');
      void qc.invalidateQueries({ queryKey: ['wallet', role] });
      void qc.invalidateQueries({ queryKey: ['earnings', role] });
    } catch (err) {
      setError(errorMessage(err, 'Payout request failed'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Screen
      refreshing={wallet.isRefetching}
      onRefresh={() => {
        void wallet.refetch();
        void txns.refetch();
        void payouts.refetch();
        void settlements.refetch();
        void earnings.refetch();
      }}
    >
      <Title sub="Balance, cash settlements and payouts">Wallet</Title>
      <Card>
        {wallet.isLoading ? <Loading /> : null}
        <Muted>Available balance</Muted>
        <Label style={{ fontSize: 28, color: colors.ink, textTransform: 'none' }}>{money(wallet.data?.available_balance)}</Label>
        <KV k="Balance" v={money(wallet.data?.balance)} />
        <KV k="Pending" v={money(wallet.data?.pending_balance)} />
        <KV k="Total earned" v={money(wallet.data?.total_earned)} />
        {(wallet.data?.cash_payable ?? payout?.cash_payable ?? 0) > 0 ? (
          <KV
            k={payout?.cash_payable_limit ? `Cash payable (limit ${money(payout.cash_payable_limit)})` : 'Cash payable'}
            v={money(wallet.data?.cash_payable ?? payout?.cash_payable)}
            strong
          />
        ) : null}
        {payout ? (
          <>
            <KV k="Min. balance to keep" v={money(payout.minimum_wallet_balance)} />
            <KV k="Withdrawable" v={money(payout.available_withdrawable_amount)} strong />
            <KV k="Awaiting transfer" v={money(payout.pending_payouts ?? 0)} />
            <KV k="Total settled" v={money(payout.total_settled ?? 0)} />
            {payout.last_settled_at ? (
              <Muted>
                Last transfer {money(payout.last_settled_amount)} on {formatDate(payout.last_settled_at)}
                {payout.last_utr ? ` · UTR ${payout.last_utr}` : ''}
              </Muted>
            ) : null}
          </>
        ) : null}
        {overCashLimit ? (
          <Muted style={{ color: colors.danger, marginTop: 6 }}>
            You have reached the cash limit. Cash settlements fail until you add money.
          </Muted>
        ) : null}
        <Button
          title="Add money"
          variant={cashPayable > 0 ? 'primary' : 'secondary'}
          onPress={() =>
            router.push({
              pathname: '/wallet-topup',
              params: cashPayable > 0 ? { amount: String(Math.ceil(cashPayable)) } : {},
            })
          }
        />
        <ErrorText>{wallet.error ? errorMessage(wallet.error) : null}</ErrorText>
      </Card>

      <Card>
        <Label>Request payout</Label>
        <Field value={amount} onChangeText={setAmount} keyboardType="decimal-pad" placeholder="Amount (₹)" />
        <ErrorText>{error}</ErrorText>
        <Button title="Withdraw to bank" loading={busy} onPress={withdraw} />
        <Muted style={{ marginTop: 6 }}>Cash collected on COD orders and cash rides is settled from this wallet.</Muted>
      </Card>

      <Segmented
        value={tab}
        onChange={setTab}
        options={[
          { value: 'transactions', label: 'Transactions' },
          { value: 'settlements', label: 'Payouts' },
          { value: 'records', label: 'Settlements' },
        ]}
      />

      {tab === 'transactions' ? (
        <>
          {txns.isLoading ? <Loading /> : null}
          {!txns.isLoading && !(txns.data?.data ?? []).length ? <Empty text="No transactions yet." /> : null}
          {(txns.data?.data ?? []).map((t) => (
            <Card key={t.transaction_id}>
              <Row style={{ justifyContent: 'space-between' }}>
                <Label>{titleCase(t.type)}</Label>
                <Label style={{ color: t.direction === 'credit' ? colors.ok : colors.danger }}>
                  {t.direction === 'credit' ? '+' : '−'}
                  {money(t.amount)}
                </Label>
              </Row>
              {t.description ? <Muted>{t.description}</Muted> : null}
              <Muted>
                {formatDate(t.created_at)} · balance {money(t.balance_after)}
              </Muted>
            </Card>
          ))}
        </>
      ) : tab === 'records' ? (
        <>
          {settlements.isLoading ? <Loading /> : null}
          <ErrorText>{settlements.error ? errorMessage(settlements.error) : null}</ErrorText>
          {!settlements.isLoading && !(settlements.data?.rows ?? []).length ? (
            <Empty text="No settlements yet. One is created when a settlement period closes and each time a payout is transferred to your bank." />
          ) : null}
          {(settlements.data?.rows ?? []).map((st) => (
            <Card key={st.id}>
              <Row style={{ justifyContent: 'space-between' }}>
                <Label>{st.settlement_number}</Label>
                <Badge text={st.status.toLowerCase() === 'processing' ? 'Unpaid' : titleCase(st.status)} tone={isPaid(st.status) ? 'ok' : 'warn'} />
              </Row>
              <KV k={isPaid(st.status) ? 'Settled' : 'Payable'} v={money(st.net_payable)} strong />
              {!isPaid(st.status) && toNum(st.amount_paid) > 0 ? <KV k="Paid so far" v={money(st.amount_paid)} /> : null}
              {toNum(st.total_commission) > 0 ? <KV k="Commission" v={money(st.total_commission)} /> : null}
              <KV k="Earnings covered" v={String(st.settlement_items_count ?? 0)} />
              <Muted>
                {st.period_start === st.period_end ? formatDate(st.period_start) : `${formatDate(st.period_start)} – ${formatDate(st.period_end)}`}
              </Muted>
              {st.payout ? (
                <Muted>
                  Payout {st.payout.payout_number}
                  {st.payout.utr ? ` · UTR ${st.payout.utr}` : ''}
                  {st.paid_at ? ` · paid ${formatDate(st.paid_at)}` : ''}
                </Muted>
              ) : null}
            </Card>
          ))}
        </>
      ) : (
        <>
          {payouts.isLoading ? <Loading /> : null}
          {!payouts.isLoading && !(payouts.data?.data ?? []).length ? <Empty text="No payouts yet." /> : null}
          {(payouts.data?.data ?? []).map((p) => (
            <Card key={p.id}>
              <Row style={{ justifyContent: 'space-between' }}>
                <Label>{p.payout_number}</Label>
                <Badge
                  text={isPaid(p.status) ? 'Paid' : titleCase(p.status)}
                  tone={isPaid(p.status) ? 'ok' : p.status.toLowerCase() === 'failed' ? 'danger' : 'warn'}
                />
              </Row>
              <KV k="Amount" v={money(p.amount)} strong />
              {p.utr ? <KV k="Bank reference (UTR)" v={p.utr} /> : null}
              {p.linked_settlements?.length ? <Muted>Settlement {p.linked_settlements.map((st) => st.settlement_number).join(', ')}</Muted> : null}
              {p.admin_remark && isPaid(p.status) ? <Muted>{p.admin_remark}</Muted> : null}
              {p.failure_reason ? <Muted>{p.failure_reason}</Muted> : null}
              <Muted>{formatDate(p.processed_at ?? p.created_at)}</Muted>
            </Card>
          ))}
        </>
      )}
    </Screen>
  );
}
