import React, { useMemo, useRef, useState } from 'react';
import { Alert, Pressable, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import type { TopupMethod } from '@/api/types';
import { Button, Card, ErrorText, Field, KV, Label, Loading, Muted, Screen, Title, colors } from '@/components/ui';
import { money, toNum } from '@/lib/format';
import { activeJobKey } from '@/hooks/useActiveJob';
import { completeWalletTopup } from '@/lib/payments';
import { ONLINE_PAYMENT_UNAVAILABLE_MESSAGE, isOnlinePaymentUnavailableError, useOnlinePayments } from '@/hooks/useOnlinePayments';
import { useAuthStore } from '@/store/auth';

const METHODS: { value: TopupMethod; label: string }[] = [
  { value: 'upi', label: 'UPI' },
  { value: 'card', label: 'Card' },
  { value: 'net_banking', label: 'Netbanking' },
];

/**
 * Add money to the partner/driver wallet. Used to settle cash collected on COD
 * orders and cash rides, and to get back under the cash-payable limit so cash
 * settlements succeed again. `amount` prefills the field (e.g. a settlement
 * shortfall); `reason` explains why the screen was opened.
 */
export default function WalletTopup() {
  const params = useLocalSearchParams<{ amount?: string; reason?: string }>();
  const role = useAuthStore((s) => s.role);
  const user = useAuthStore((s) => s.user);
  const repo = role === 'driver' ? driverApi : partnerApi;
  const qc = useQueryClient();

  const wallet = useQuery({ queryKey: ['wallet', role], queryFn: () => repo.wallet(), enabled: !!role });
  const earnings = useQuery({
    queryKey: ['earnings', role, 'payout'],
    enabled: !!role,
    queryFn: () => (role === 'driver' ? driverApi.earnings() : partnerApi.earnings({ period: 'today', per_page: 1 })),
  });

  const suggested = Math.ceil(toNum(params.amount));
  const [amount, setAmount] = useState(suggested > 0 ? String(suggested) : '');
  const [method, setMethod] = useState<TopupMethod>('upi');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // One key per attempt; reused if the same attempt is retried after a network error.
  const attemptKey = useRef<string | null>(null);
  const onlinePayments = useOnlinePayments();

  const cashPayable = toNum(wallet.data?.cash_payable ?? earnings.data?.payout?.cash_payable);
  const cashLimit = toNum(earnings.data?.payout?.cash_payable_limit);
  const floatRequired = Boolean(wallet.data?.cash_float_required);
  const overLimit = !floatRequired && cashLimit > 0 && cashPayable >= cashLimit;

  const quickAmounts = useMemo(() => {
    const values = [suggested, Math.ceil(cashPayable), 500, 1000, 2000].filter((v) => v > 0);
    return Array.from(new Set(values)).slice(0, 5);
  }, [suggested, cashPayable]);

  const changeAmount = (value: string) => {
    attemptKey.current = null;
    setAmount(value.replace(/[^0-9.]/g, ''));
  };

  const pay = async () => {
    const value = Number(amount);
    if (!Number.isFinite(value) || value <= 0) {
      setError('Enter a valid amount');
      return;
    }
    if (!onlinePayments.available) {
      setError(ONLINE_PAYMENT_UNAVAILABLE_MESSAGE);
      return;
    }
    setBusy(true);
    setError(null);
    try {
      attemptKey.current ??= `topup:${role}:${Date.now()}:${Math.random().toString(36).slice(2, 8)}`;
      const checkout = await repo.walletTopup(value, method, attemptKey.current);
      const outcome = await completeWalletTopup(checkout, repo.verifyWalletTopup, {
        name: user?.name,
        email: user?.email,
        phone: user?.phone,
      });
      if (outcome.status === 'cancelled') {
        setError('Payment cancelled. Your wallet was not charged.');
        attemptKey.current = null;
        return;
      }
      attemptKey.current = null;
      // `already_processed` only means the payment was seen before; it may have failed.
      const credited = String(outcome.result.status).toUpperCase() === 'SUCCESS';
      void qc.invalidateQueries({ queryKey: ['wallet'] });
      void qc.invalidateQueries({ queryKey: ['earnings'] });
      void qc.invalidateQueries({ queryKey: activeJobKey(role) });
      if (String(outcome.result.status).toUpperCase() === 'FAILED') {
        setError('The payment failed. Your wallet was not credited; please try again.');
        return;
      }
      if (!credited) {
        setError('The payment is still being confirmed. Your wallet updates as soon as the bank confirms it.');
        return;
      }
      Alert.alert('Money added', `${money(value)} was added to your wallet.`, [{ text: 'OK', onPress: () => router.back() }]);
    } catch (err) {
      setError(isOnlinePaymentUnavailableError(err) ? ONLINE_PAYMENT_UNAVAILABLE_MESSAGE : errorMessage(err, 'Top-up failed'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Screen refreshing={wallet.isRefetching} onRefresh={() => void wallet.refetch()}>
      <Title sub="Pay online to settle collected cash">Add money</Title>

      {params.reason ? (
        <Card style={{ backgroundColor: colors.warnSoft, borderColor: colors.warnSoft }}>
          <Text style={{ color: colors.ink }}>{params.reason}</Text>
        </Card>
      ) : null}

      <Card>
        {wallet.isLoading ? <Loading /> : null}
        <KV k="Available balance" v={money(wallet.data?.available_balance)} strong />
        {cashPayable > 0 ? <KV k="Cash payable to platform" v={money(cashPayable)} strong /> : null}
        {cashLimit > 0 ? <KV k="Cash payable limit" v={money(cashLimit)} /> : null}
        {overLimit ? (
          <Muted style={{ color: colors.danger, marginTop: 4 }}>
            You have reached the cash limit. Cash settlements fail until you add money, so add at least{' '}
            {money(Math.ceil(cashPayable - cashLimit) + 1)} plus the cash of your next order.
          </Muted>
        ) : null}
        {floatRequired ? (
          <Muted style={{ marginTop: 4 }}>Cash is settled from your balance, so keep enough money in the wallet before taking cash jobs.</Muted>
        ) : null}
        <ErrorText>{wallet.error ? errorMessage(wallet.error) : null}</ErrorText>
      </Card>

      {!onlinePayments.available ? (
        <Card style={{ backgroundColor: colors.warnSoft, borderColor: colors.warnSoft }}>
          <Text style={{ color: colors.ink, fontWeight: '600' }}>Online payment not configured</Text>
          <Muted style={{ marginTop: 4 }}>{ONLINE_PAYMENT_UNAVAILABLE_MESSAGE}</Muted>
        </Card>
      ) : null}

      <Card>
        <Label>Amount</Label>
        <Field value={amount} onChangeText={changeAmount} keyboardType="decimal-pad" placeholder="Amount (₹)" editable={!busy} />
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginBottom: 8 }}>
          {quickAmounts.map((v) => (
            <Chip key={v} label={money(v)} selected={Number(amount) === v} onPress={() => changeAmount(String(v))} />
          ))}
        </View>

        <Label style={{ marginTop: 8 }}>Pay with</Label>
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
          {METHODS.map((m) => (
            <Chip key={m.value} label={m.label} selected={method === m.value} onPress={() => {
                attemptKey.current = null;
                setMethod(m.value);
              }} />
          ))}
        </View>

        <ErrorText>{error}</ErrorText>
        <Button title={busy ? 'Processing…' : `Add ${amount ? money(amount) : 'money'}`} loading={busy} disabled={!Number(amount) || !onlinePayments.available} onPress={pay} />
        <Muted style={{ marginTop: 8 }}>
          Payments are processed securely by Razorpay. Your wallet is credited only after the payment is confirmed.
        </Muted>
      </Card>
    </Screen>
  );
}

function Chip({ label, selected, onPress }: { label: string; selected: boolean; onPress: () => void }) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ selected }}
      onPress={onPress}
      style={{
        paddingHorizontal: 14,
        paddingVertical: 8,
        borderRadius: 999,
        borderWidth: 1,
        borderColor: selected ? colors.brand : colors.border,
        backgroundColor: selected ? colors.brandSoft : colors.card,
      }}
    >
      <Text style={{ color: selected ? colors.brandDark : colors.ink, fontWeight: '600' }}>{label}</Text>
    </Pressable>
  );
}
