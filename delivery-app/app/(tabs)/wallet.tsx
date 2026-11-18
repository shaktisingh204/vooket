import React, { useState } from 'react';
import { Alert } from 'react-native';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import { Badge, Button, Card, Empty, ErrorText, Field, KV, Label, Loading, Muted, Row, Screen, Segmented, Title, colors } from '@/components/ui';
import { formatDate, money, titleCase } from '@/lib/format';
import { useAuthStore } from '@/store/auth';

type Tab = 'transactions' | 'settlements';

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

  const payout = earnings.data?.payout;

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
          </>
        ) : null}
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
      ) : (
        <>
          {payouts.isLoading ? <Loading /> : null}
          {!payouts.isLoading && !(payouts.data?.data ?? []).length ? <Empty text="No payouts yet." /> : null}
          {(payouts.data?.data ?? []).map((p) => (
            <Card key={p.id}>
              <Row style={{ justifyContent: 'space-between' }}>
                <Label>{p.payout_number}</Label>
                <Badge text={titleCase(p.status)} tone={p.status === 'completed' || p.status === 'paid' ? 'ok' : p.status === 'failed' ? 'danger' : 'warn'} />
              </Row>
              <KV k="Amount" v={money(p.amount)} strong />
              {p.failure_reason ? <Muted>{p.failure_reason}</Muted> : null}
              <Muted>{formatDate(p.processed_at ?? p.created_at)}</Muted>
            </Card>
          ))}
        </>
      )}
    </Screen>
  );
}
