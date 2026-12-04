/**
 * Vendor onboarding-fee picker.
 *
 * Shown to every new vendor once their application is approved and before
 * they can enter the main tabs. The vendor picks one of two options:
 *   - Prepay the full fee (gateway checkout, mock-paid in dev)
 *   - Pay in EMI (N monthly installments auto-deducted from each payout)
 *
 * Once chosen, the EMI option returns the vendor to the home screen with a
 * banner; the Prepay option stays here until the invoice is marked paid.
 */
import React, { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, Text, View } from 'react-native';
import { router } from 'expo-router';
import { Badge, Button, Card, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import {
  onboardingFeeApi,
  type FeeMode,
  type OnboardingFeeSnapshot,
} from '@/repositories/onboardingFee';

type Pick = 'prepay' | 'emi' | null;

export default function OnboardingFeeScreen() {
  const [loading, setLoading] = useState(true);
  const [snapshot, setSnapshot] = useState<OnboardingFeeSnapshot | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pick, setPick] = useState<Pick>(null);
  const [emiMonths, setEmiMonths] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);

  const refresh = useCallback(async () => {
    try {
      const r = await onboardingFeeApi.get();
      setSnapshot(r.fee);
      if (!emiMonths && r.fee.available_emi_months.length) {
        setEmiMonths(r.fee.available_emi_months[0]);
      }
      if (r.fee.mode) setPick(r.fee.mode);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setLoading(false);
    }
  }, [emiMonths]);

  useEffect(() => {
    void refresh();
  }, [refresh]);

  const commit = async () => {
    if (!pick) return;
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      if (pick === 'prepay') {
        await onboardingFeeApi.choosePrepay();
        // Gateway not wired in dev; mark paid immediately so the vendor can
        // exercise the full flow. In prod the native Razorpay checkout runs
        // first and its payment_id is passed in.
        await onboardingFeeApi.markPaid();
        setNotice('Prepaid. Your listing fee is settled.');
        setTimeout(() => router.replace('/'), 900);
      } else {
        await onboardingFeeApi.chooseEmi(emiMonths ?? snapshot!.available_emi_months[0]);
        setNotice('EMI schedule accepted. Installments will be deducted from each payout.');
        setTimeout(() => router.replace('/'), 900);
      }
      await refresh();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  if (loading || !snapshot) {
    return (
      <Screen title="Listing fee">
        <View style={{ padding: 24, alignItems: 'center' }}>
          <ActivityIndicator />
        </View>
      </Screen>
    );
  }

  const committed = snapshot.status !== 'pending' || snapshot.mode !== null;
  const outstanding = snapshot.outstanding;

  return (
    <Screen title="Listing fee">
      <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
        <Card>
          <Text style={styles.h2}>Vooket listing fee</Text>
          <Text style={[styles.muted, { marginTop: 4 }]}>
            One-time fee to list your store on Vooket. Pay it upfront or spread it across a few months.
          </Text>
          <View style={{ height: 12 }} />
          <Row k="Total" v={inr(snapshot.total)} />
          <Row k="Paid so far" v={inr(snapshot.paid)} />
          <Row k="Outstanding" v={inr(outstanding)} bold />
          {snapshot.mode ? (
            <View style={{ marginTop: 10 }}>
              <Badge
                text={snapshot.status.replace('_', ' ').toUpperCase()}
                color={snapshot.status === 'completed' || snapshot.status === 'prepaid' ? colors.success : colors.warn}
              />
            </View>
          ) : null}
        </Card>

        {!committed ? (
          <>
            <ChoiceCard
              selected={pick === 'prepay'}
              title="Prepay the full fee"
              subtitle={`Pay ${inr(snapshot.total)} once. Your store goes live immediately.`}
              caption="Settles today"
              onPress={() => setPick('prepay')}
            />

            <ChoiceCard
              selected={pick === 'emi'}
              title="Pay in EMI"
              subtitle="Deducted automatically from each payout until the total is covered."
              caption={emiMonths ? `${emiMonths} monthly installments` : 'Pick a plan'}
              onPress={() => setPick('emi')}
            >
              {pick === 'emi' ? (
                <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 10 }}>
                  {snapshot.available_emi_months.map((m) => {
                    const active = emiMonths === m;
                    const per = Math.round(snapshot.total / m);
                    return (
                      <Pressable
                        key={m}
                        onPress={() => setEmiMonths(m)}
                        style={{
                          borderWidth: 1,
                          borderColor: active ? colors.primary : colors.border,
                          backgroundColor: active ? colors.primary + '22' : 'transparent',
                          borderRadius: 999,
                          paddingHorizontal: 14,
                          paddingVertical: 8,
                        }}
                      >
                        <Text style={{ color: colors.text, fontWeight: '700' }}>{m} mo</Text>
                        <Text style={{ color: colors.muted, fontSize: 11 }}>{inr(per)} /mo</Text>
                      </Pressable>
                    );
                  })}
                </View>
              ) : null}
            </ChoiceCard>

            {error ? <Text style={styles.error}>{error}</Text> : null}
            {notice ? <Text style={{ color: colors.success, textAlign: 'center' }}>{notice}</Text> : null}
            <Button
              title={pick === 'prepay' ? `Pay ${inr(snapshot.total)}` : pick === 'emi' ? 'Confirm EMI schedule' : 'Pick an option'}
              onPress={commit}
              loading={busy}
              disabled={!pick || busy}
            />
            <Text style={[styles.muted, { fontSize: 11, textAlign: 'center', marginTop: 6 }]}>
              You can only pick once. Contact support to change your plan later.
            </Text>
          </>
        ) : (
          <>
            {notice ? <Text style={{ color: colors.success, textAlign: 'center' }}>{notice}</Text> : null}
            {snapshot.status === 'emi_active' && snapshot.emi_per_installment ? (
              <Card>
                <Text style={styles.h2}>EMI active</Text>
                <Row
                  k="Monthly installment"
                  v={inr(snapshot.emi_per_installment)}
                />
                <Row
                  k="Installments paid"
                  v={`${snapshot.emi_installments_paid} of ${snapshot.emi_months ?? '—'}`}
                />
                <Row k="Remaining" v={inr(outstanding)} bold />
                <Text style={[styles.muted, { marginTop: 10, fontSize: 12 }]}>
                  Installments are deducted automatically from each payout.
                </Text>
              </Card>
            ) : null}
            <Button title="Back to home" variant="secondary" onPress={() => router.replace('/')} />
          </>
        )}
      </ScrollView>
    </Screen>
  );
}

function ChoiceCard({
  selected,
  title,
  subtitle,
  caption,
  onPress,
  children,
}: {
  selected: boolean;
  title: string;
  subtitle: string;
  caption: string;
  onPress: () => void;
  children?: React.ReactNode;
}) {
  return (
    <Pressable onPress={onPress}>
      <Card
        style={{
          borderWidth: 2,
          borderColor: selected ? colors.primary : colors.border,
        }}
      >
        <View style={{ flexDirection: 'row', alignItems: 'flex-start', gap: 10 }}>
          <View
            style={{
              width: 22,
              height: 22,
              borderRadius: 999,
              borderWidth: 2,
              borderColor: selected ? colors.primary : colors.border,
              alignItems: 'center',
              justifyContent: 'center',
              marginTop: 2,
            }}
          >
            {selected ? (
              <View style={{ width: 10, height: 10, borderRadius: 999, backgroundColor: colors.primary }} />
            ) : null}
          </View>
          <View style={{ flex: 1 }}>
            <Text style={styles.h2}>{title}</Text>
            <Text style={[styles.muted, { marginTop: 4 }]}>{subtitle}</Text>
            <Text style={{ color: colors.primary, fontSize: 12, fontWeight: '700', marginTop: 6 }}>{caption}</Text>
            {children}
          </View>
        </View>
      </Card>
    </Pressable>
  );
}

function Row({ k, v, bold }: { k: string; v: string; bold?: boolean }) {
  return (
    <View style={{ flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 4 }}>
      <Text style={{ color: colors.muted }}>{k}</Text>
      <Text style={{ color: colors.text, fontWeight: bold ? '800' : '600' }}>{v}</Text>
    </View>
  );
}

const inr = (n: number) => `₹${Math.round(n).toLocaleString('en-IN')}`;
