import React, { useMemo, useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, Text } from 'react-native';
import { Badge, Button, Card, Field, Screen, colors, styles } from '@/components/ui';
import { KycDocuments } from '@/components/KycDocuments';
import { errorMessage } from '@/lib/api';
import { REAPPLY_FIELDS, REAPPLY_LABELS, reapplyChanges, reapplyFormFrom, type ReapplyField, type ReapplyForm } from '@/lib/onboarding';
import { onboardingApi } from '@/repositories/onboarding';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

const STATUS_COPY: Record<string, string> = {
  pending: 'Your application is under review. Upload your KYC documents below so our team can verify your business. You can take orders once it is approved.',
  rejected: 'Your application was not approved. Fix the details or documents below and resubmit it for review.',
  suspended: 'Your store is currently suspended. Contact Vooket support for help.',
};

/**
 * Shown until the store is approved: application status, KYC document upload,
 * and (for a pending or rejected application) editing the details and
 * re-applying through POST /auth/vendor/reapply.
 */
export default function ApplicationStatusScreen() {
  const user = useAuthStore((s) => s.user);
  const refreshProfile = useAuthStore((s) => s.refreshProfile);
  const logout = useAuthStore((s) => s.logout);
  const [busy, setBusy] = useState(false);
  const vendor = user?.vendor;
  const status = vendor?.status ?? 'pending';
  const rejected = status === 'rejected';
  const suspended = status === 'suspended';
  const owner = !isDarkStoreStaff(user);
  const canEdit = owner && (status === 'pending' || rejected);

  const initial = useMemo(() => reapplyFormFrom(vendor), [vendor]);
  const [form, setForm] = useState<ReapplyForm>(initial);
  const [editing, setEditing] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const showForm = canEdit && (rejected || editing);

  const resubmit = async () => {
    setSaving(true);
    setError(null);
    setNotice(null);
    try {
      await onboardingApi.reapply(reapplyChanges(initial, form));
      await refreshProfile();
      setEditing(false);
      setNotice(rejected ? 'Application resubmitted. We will review it shortly.' : 'Application details updated.');
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setSaving(false);
    }
  };

  const fields: ReapplyField[] = REAPPLY_FIELDS.filter((f) => f !== 'fssai_number' || vendor?.vendor_type === 'restaurant');

  return (
    <Screen title="Application status">
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          <Card>
            <Text style={styles.h2}>{vendor?.business_name ?? 'Your store'}</Text>
            <Badge text={status.toUpperCase()} color={rejected || suspended ? colors.primary : colors.warn} />
            <Text style={[styles.text, { marginTop: 12 }]}>{STATUS_COPY[status] ?? STATUS_COPY.pending}</Text>
            {rejected && vendor?.rejection_reason ? (
              <Text style={[styles.muted, { marginTop: 8 }]}>Reason: {vendor.rejection_reason}</Text>
            ) : null}
            {notice ? <Text style={[styles.text, { marginTop: 8, color: colors.success }]}>{notice}</Text> : null}
          </Card>

          {!suspended ? <KycDocuments vendorType={vendor?.vendor_type === 'restaurant' ? 'restaurant' : 'grocery'} canUpload={owner} /> : null}

          {showForm ? (
            <Card>
              <Text style={[styles.h2, { marginBottom: 8 }]}>{rejected ? 'Update and resubmit' : 'Application details'}</Text>
              {fields.map((f) => (
                <Field
                  key={f}
                  label={REAPPLY_LABELS[f]}
                  value={form[f]}
                  onChangeText={(v) => setForm((x) => ({ ...x, [f]: v }))}
                  autoCapitalize={f === 'gst_number' || f === 'pan_number' || f === 'bank_ifsc' ? 'characters' : 'sentences'}
                  keyboardType={f === 'bank_account_number' ? 'number-pad' : 'default'}
                />
              ))}
              {error ? <Text style={styles.error}>{error}</Text> : null}
              <Button title={rejected ? 'Resubmit application' : 'Save changes'} loading={saving} onPress={() => void resubmit()} />
              {!rejected ? (
                <Button
                  title="Cancel"
                  variant="ghost"
                  onPress={() => {
                    setForm(initial);
                    setEditing(false);
                    setError(null);
                  }}
                  style={{ marginTop: 6 }}
                />
              ) : null}
            </Card>
          ) : canEdit ? (
            <Button title="Edit application details" variant="secondary" onPress={() => setEditing(true)} style={{ marginBottom: 10 }} />
          ) : null}

          <Button
            title="Check again"
            loading={busy}
            onPress={async () => {
              setBusy(true);
              await refreshProfile();
              setBusy(false);
            }}
          />
          <Button title="Sign out" variant="secondary" onPress={logout} style={{ marginTop: 10 }} />
        </ScrollView>
      </KeyboardAvoidingView>
    </Screen>
  );
}
