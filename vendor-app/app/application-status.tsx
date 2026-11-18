import React, { useState } from 'react';
import { ScrollView, Text } from 'react-native';
import { Badge, Button, Card, Screen, colors, styles } from '@/components/ui';
import { useAuthStore } from '@/store/authStore';

export default function ApplicationStatusScreen() {
  const user = useAuthStore((s) => s.user);
  const refreshProfile = useAuthStore((s) => s.refreshProfile);
  const logout = useAuthStore((s) => s.logout);
  const [busy, setBusy] = useState(false);
  const vendor = user?.vendor;
  const status = vendor?.status ?? 'pending';
  const rejected = status === 'rejected';
  const suspended = status === 'suspended';

  return (
    <Screen title="Application status">
      <ScrollView contentContainerStyle={styles.content}>
        <Card>
          <Text style={styles.h2}>{vendor?.business_name ?? 'Your store'}</Text>
          <Badge text={status.toUpperCase()} color={rejected || suspended ? colors.primary : colors.warn} />
          <Text style={[styles.text, { marginTop: 12 }]}>
            {rejected
              ? 'Your application was not approved.'
              : suspended
                ? 'Your store is currently suspended. Contact support for help.'
                : 'Your application is under review. You will be able to take orders once an admin approves it.'}
          </Text>
          {rejected && vendor?.rejection_reason ? (
            <Text style={[styles.muted, { marginTop: 8 }]}>Reason: {vendor.rejection_reason}</Text>
          ) : null}
          {rejected ? (
            <Text style={[styles.muted, { marginTop: 8 }]}>
              Update your details and re-apply from the SuperBasket vendor portal.
            </Text>
          ) : null}
        </Card>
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
    </Screen>
  );
}
