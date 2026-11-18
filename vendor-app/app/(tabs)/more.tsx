import React from 'react';
import { Alert, Pressable, ScrollView, Text, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { Badge, Button, Card, Row, Screen, colors, styles } from '@/components/ui';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

type IconName = React.ComponentProps<typeof Ionicons>['name'];

function Item({ icon, label, onPress }: { icon: IconName; label: string; onPress: () => void }) {
  return (
    <Pressable onPress={onPress} accessibilityRole="button" style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 12, gap: 12 }}>
      <Ionicons name={icon} size={20} color={colors.text} />
      <Text style={[styles.text, { flex: 1, fontSize: 15 }]}>{label}</Text>
      <Ionicons name="chevron-forward" size={18} color={colors.muted} />
    </Pressable>
  );
}

export default function AccountScreen() {
  const user = useAuthStore((s) => s.user);
  const logout = useAuthStore((s) => s.logout);
  const v = user?.vendor;
  const staff = isDarkStoreStaff(user);

  return (
    <Screen title="Account">
      <ScrollView contentContainerStyle={styles.content}>
        <Card>
          <Text style={styles.h2}>{v?.business_name}</Text>
          <View style={{ flexDirection: 'row', gap: 8, marginBottom: 8 }}>
            <Badge text={(v?.vendor_type ?? '').toUpperCase()} color={colors.primary} />
            {v?.is_dark_store ? <Badge text="DARK STORE" color={colors.text} /> : null}
            {staff ? <Badge text="STAFF" color={colors.warn} /> : null}
          </View>
          <Row label="Name" value={user?.name ?? '—'} />
          <Row label="Phone" value={user?.phone ?? '—'} />
          <Row label="Email" value={user?.email ?? '—'} />
          {v?.address ? <Text style={[styles.muted, { marginTop: 6 }]}>{v.address}</Text> : null}
          {!staff && v ? <Row label="Commission" value={`${Number(v.commission_rate)}%`} /> : null}
        </Card>
        <Card>
          {!staff ? <Item icon="time-outline" label="Store hours" onPress={() => router.push('/hours')} /> : null}
          <Item icon="help-buoy-outline" label="Help & support" onPress={() => router.push('/support')} />
        </Card>
        <Button
          title="Sign out"
          variant="danger"
          onPress={() =>
            Alert.alert('Sign out?', 'You will stop receiving order alerts on this device.', [
              { text: 'Cancel', style: 'cancel' },
              { text: 'Sign out', style: 'destructive', onPress: () => logout() },
            ])
          }
        />
      </ScrollView>
    </Screen>
  );
}
