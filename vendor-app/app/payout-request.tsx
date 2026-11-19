import React, { useRef, useState } from 'react';
import { Alert, KeyboardAvoidingView, Platform, Pressable, ScrollView, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Badge, Button, Card, Field, Loading, Row, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { money } from '@/lib/orderStatus';
import type { VendorProfileDetails } from '@/lib/accountTypes';
import type { EarningsOverview } from '@/lib/types';
import { payoutsApi } from '@/repositories/account';
import { earningsApi } from '@/repositories/vendor';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

type Overview = EarningsOverview & { minimum_wallet_balance?: number };

const newKey = () => `vendor-app-payout-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;

/** Owner-only: ask the platform to transfer wallet balance to the bank account on file. */
export default function PayoutRequestScreen() {
  const user = useAuthStore((s) => s.user);
  const vendor = user?.vendor as VendorProfileDetails | null | undefined;
  const staff = isDarkStoreStaff(user);
  const qc = useQueryClient();
  const overview = useQuery({ queryKey: ['earnings', 'overview'], queryFn: () => earningsApi.overview() as Promise<Overview>, enabled: !staff });
  const [amount, setAmount] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  // One key per attempt: a retried tap after a network drop cannot create two payouts.
  const idempotencyKey = useRef(newKey());

  const hasBank = !!(vendor?.bank_account_number && vendor?.bank_ifsc);
  const o = overview.data;
  const max = Number(o?.max_withdrawable_amount ?? 0);

  const submit = async () => {
    const value = Number(amount);
    if (!Number.isFinite(value) || value <= 0) {
      setError('Enter an amount greater than zero.');
      return;
    }
    if (!/^\d+(\.\d{1,2})?$/.test(amount.trim())) {
      setError('Use at most two decimal places.');
      return;
    }
    if (value > max) {
      setError(`You can withdraw up to ${money(max)} right now.`);
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      const payout = await payoutsApi.request(value, idempotencyKey.current);
      idempotencyKey.current = newKey();
      qc.invalidateQueries({ queryKey: ['earnings'] });
      Alert.alert('Payout requested', `${money(payout.amount)} is queued as ${payout.payout_number}. You will be notified when it is paid.`);
      router.back();
    } catch (e) {
      // Keep the key on every failure: after a dropped connection or a 5xx the
      // payout may already exist server side, and the retry with the same key
      // returns that payout instead of queueing a second one. A rejected
      // request created nothing, so reusing its key is harmless too.
      setError(errorMessage(e));
    } finally {
      setSubmitting(false);
    }
  };

  if (staff) {
    return (
      <Screen title="Request payout" back>
        <View style={styles.center}>
          <Text style={styles.muted}>Only the store owner can request payouts.</Text>
        </View>
      </Screen>
    );
  }

  if (overview.isLoading) {
    return (
      <Screen title="Request payout" back>
        <Loading />
      </Screen>
    );
  }

  return (
    <Screen title="Request payout" back>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          {overview.isError ? <Text style={styles.error}>{errorMessage(overview.error)}</Text> : null}
          <Card>
            <Row label="Wallet balance" value={money(o?.wallet?.balance)} />
            {o?.minimum_wallet_balance ? <Row label="Must stay in wallet" value={money(o.minimum_wallet_balance)} /> : null}
            <Row label="Pending payouts" value={money(o?.pending_payouts)} />
            <Row label="Withdrawable now" value={money(max)} bold />
          </Card>

          <Card>
            <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 }}>
              <Text style={styles.h2}>Paid to</Text>
              <Pressable onPress={() => router.push('/bank-details')} accessibilityRole="button" hitSlop={8}>
                <Text style={{ color: colors.primary, fontWeight: '700' }}>{hasBank ? 'Change' : 'Add'}</Text>
              </Pressable>
            </View>
            {hasBank ? (
              <>
                <Text style={styles.bold}>{vendor?.bank_account_name}</Text>
                <Text style={styles.muted}>
                  {vendor?.bank_name} · •••• {vendor?.bank_account_number?.slice(-4)} · {vendor?.bank_ifsc}
                </Text>
              </>
            ) : (
              <Badge text="Add bank details before requesting a payout" color={colors.warn} />
            )}
          </Card>

          {hasBank ? (
            <Card>
              {error ? <Text style={styles.error}>{error}</Text> : null}
              <Field
                label="Amount (₹)"
                value={amount}
                onChangeText={(v) => {
                  setError(null);
                  setAmount(v.replace(/[^0-9.]/g, ''));
                }}
                keyboardType="decimal-pad"
                placeholder="0.00"
              />
              {max > 0 ? (
                <Pressable onPress={() => setAmount(max.toFixed(2))} accessibilityRole="button" style={{ marginTop: -4, marginBottom: 12 }}>
                  <Text style={{ color: colors.primary, fontWeight: '700' }}>Withdraw maximum ({money(max)})</Text>
                </Pressable>
              ) : (
                <Text style={[styles.muted, { marginBottom: 12 }]}>Nothing can be withdrawn right now.</Text>
              )}
              <Button title="Request payout" onPress={submit} loading={submitting} disabled={max <= 0} />
              <Text style={[styles.muted, { fontSize: 12, marginTop: 10 }]}>
                Payouts are transferred by the platform team to your bank account. The bank reference (UTR) appears in payout history once it is paid.
              </Text>
            </Card>
          ) : (
            <Button title="Add bank details" onPress={() => router.push('/bank-details')} />
          )}
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
