import React, { useEffect, useRef, useState } from 'react';
import { Alert, KeyboardAvoidingView, Platform, ScrollView, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useQueryClient } from '@tanstack/react-query';
import { Button, Card, Field, Row, Screen, styles } from '@/components/ui';
import { ApiError, errorMessage } from '@/lib/api';
import type { BankDetailsInput, VendorProfileDetails } from '@/lib/accountTypes';
import { profileApi } from '@/repositories/account';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

const IFSC = /^[A-Z]{4}0[A-Z0-9]{6}$/;

const mask = (n?: string | null) => (n ? `•••• ${n.slice(-4)}` : '—');

/** Owner-only: the bank account payouts are transferred to. */
export default function BankDetailsScreen() {
  const user = useAuthStore((s) => s.user);
  const refreshProfile = useAuthStore((s) => s.refreshProfile);
  const vendor = user?.vendor as VendorProfileDetails | null | undefined;
  const staff = isDarkStoreStaff(user);
  const qc = useQueryClient();
  const hasBank = !!(vendor?.bank_account_number && vendor?.bank_ifsc);

  const [editing, setEditing] = useState(!hasBank);
  const [form, setForm] = useState<BankDetailsInput>({
    bank_account_name: vendor?.bank_account_name ?? vendor?.owner_name ?? '',
    bank_account_number: '',
    bank_account_number_confirmation: '',
    bank_ifsc: vendor?.bank_ifsc ?? '',
    bank_name: vendor?.bank_name ?? '',
  });
  const [errors, setErrors] = useState<Partial<Record<keyof BankDetailsInput, string>>>({});
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    void refreshProfile();
  }, [refreshProfile]);

  // The cached profile may predate the saved account; once the fresh one shows
  // an account on file, show it instead of an empty form (unless typing began).
  const typed = useRef(false);
  useEffect(() => {
    if (hasBank && !typed.current) setEditing(false);
  }, [hasBank]);

  const set = (key: keyof BankDetailsInput) => (value: string) => {
    typed.current = true;
    setErrors((e) => ({ ...e, [key]: undefined }));
    let v = value;
    if (key === 'bank_ifsc') v = value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 11);
    if (key === 'bank_account_number' || key === 'bank_account_number_confirmation') v = value.replace(/\D/g, '').slice(0, 18);
    setForm((f) => ({ ...f, [key]: v }));
  };

  const validate = () => {
    const next: Partial<Record<keyof BankDetailsInput, string>> = {};
    if (form.bank_account_name.trim().length < 2) next.bank_account_name = 'Enter the account holder name as on the bank record.';
    if (form.bank_account_number.length < 9 || form.bank_account_number.length > 18) next.bank_account_number = 'Account number must be 9 to 18 digits.';
    if (form.bank_account_number !== form.bank_account_number_confirmation) next.bank_account_number_confirmation = 'The account numbers do not match.';
    if (!IFSC.test(form.bank_ifsc)) next.bank_ifsc = 'Enter a valid 11-character IFSC (e.g. HDFC0001234).';
    if (!form.bank_name.trim()) next.bank_name = 'Enter the bank name.';
    return next;
  };

  const save = async () => {
    const found = validate();
    setErrors(found);
    if (Object.keys(found).length) return;
    setSaving(true);
    setError(null);
    try {
      await profileApi.saveBank(form);
      await refreshProfile();
      qc.invalidateQueries({ queryKey: ['earnings'] });
      Alert.alert('Bank details saved', 'Future payouts will be sent to this account.');
      router.back();
    } catch (e) {
      if (e instanceof ApiError && e.errors) {
        setErrors(Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])) as typeof errors);
      }
      setError(errorMessage(e));
    } finally {
      setSaving(false);
    }
  };

  if (staff || !vendor) {
    return (
      <Screen title="Bank details" back>
        <View style={styles.center}>
          <Text style={styles.muted}>Only the store owner can manage payout bank details.</Text>
        </View>
      </Screen>
    );
  }

  const err = (k: keyof BankDetailsInput) => (errors[k] ? <Text style={[styles.error, { marginTop: -8 }]}>{errors[k]}</Text> : null);

  return (
    <Screen title="Bank details" back>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          {hasBank ? (
            <Card>
              <Text style={styles.h2}>Account on file</Text>
              <Row label="Account holder" value={vendor.bank_account_name ?? '—'} />
              <Row label="Account number" value={mask(vendor.bank_account_number)} />
              <Row label="IFSC" value={vendor.bank_ifsc ?? '—'} />
              <Row label="Bank" value={vendor.bank_name ?? '—'} />
              {!editing ? <Button title="Change bank account" variant="secondary" onPress={() => setEditing(true)} style={{ marginTop: 12 }} /> : null}
            </Card>
          ) : (
            <Card>
              <Text style={styles.muted}>Add the bank account your payouts should go to. You need this before requesting a payout.</Text>
            </Card>
          )}

          {editing ? (
            <Card>
              <Text style={styles.h2}>{hasBank ? 'New bank account' : 'Bank account'}</Text>
              {error ? <Text style={styles.error}>{error}</Text> : null}
              <Field label="Account holder name" value={form.bank_account_name} onChangeText={set('bank_account_name')} autoCapitalize="words" />
              {err('bank_account_name')}
              <Field
                label="Account number"
                value={form.bank_account_number}
                onChangeText={set('bank_account_number')}
                keyboardType="number-pad"
                secureTextEntry
                autoComplete="off"
              />
              {err('bank_account_number')}
              <Field
                label="Re-enter account number"
                value={form.bank_account_number_confirmation}
                onChangeText={set('bank_account_number_confirmation')}
                keyboardType="number-pad"
                autoComplete="off"
                contextMenuHidden
              />
              {err('bank_account_number_confirmation')}
              <Field label="IFSC" value={form.bank_ifsc} onChangeText={set('bank_ifsc')} autoCapitalize="characters" autoCorrect={false} placeholder="HDFC0001234" />
              {err('bank_ifsc')}
              <Field label="Bank name" value={form.bank_name} onChangeText={set('bank_name')} autoCapitalize="words" />
              {err('bank_name')}
              <Button title="Save bank details" onPress={save} loading={saving} />
              {hasBank ? <Button title="Cancel" variant="ghost" onPress={() => setEditing(false)} style={{ marginTop: 6 }} /> : null}
            </Card>
          ) : null}
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
