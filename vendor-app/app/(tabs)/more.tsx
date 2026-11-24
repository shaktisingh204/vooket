import React from 'react';
import { Alert, Image, Pressable, ScrollView, Text, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { Badge, Button, Card, Row, Screen, colors, styles } from '@/components/ui';
import { useUnreadNotifications } from '@/components/NotificationBell';
import { OrderAlertsInfoCard } from '@/components/OrderAlertsInfoCard';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

type IconName = React.ComponentProps<typeof Ionicons>['name'];

function Item({ icon, label, onPress, badge }: { icon: IconName; label: string; onPress: () => void; badge?: string | number }) {
  return (
    <Pressable onPress={onPress} accessibilityRole="button" style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 12, gap: 12 }}>
      <Ionicons name={icon} size={20} color={colors.text} />
      <Text style={[styles.text, { flex: 1, fontSize: 15 }]}>{label}</Text>
      {badge ? <Badge text={String(badge)} color={colors.primary} /> : null}
      <Ionicons name="chevron-forward" size={18} color={colors.muted} />
    </Pressable>
  );
}

export default function AccountScreen() {
  const user = useAuthStore((s) => s.user);
  const logout = useAuthStore((s) => s.logout);
  const v = user?.vendor;
  const staff = isDarkStoreStaff(user);
  const unread = useUnreadNotifications();

  return (
    <Screen title="Account">
      <ScrollView contentContainerStyle={styles.content}>
        <Card>
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 12, marginBottom: 8 }}>
            {v?.logo ? <Image source={{ uri: v.logo }} style={{ width: 48, height: 48, borderRadius: 10, backgroundColor: '#eee' }} /> : null}
            <Text style={[styles.h2, { flex: 1, marginBottom: 0 }]}>{v?.business_name}</Text>
          </View>
          <View style={{ flexDirection: 'row', gap: 8, marginBottom: 8 }}>
            <Badge text={(v?.vendor_type ?? '').toUpperCase()} color={colors.primary} />
            {v?.is_dark_store ? <Badge text="DARK STORE" color={colors.text} /> : null}
            {staff ? <Badge text="STAFF" color={colors.warn} /> : null}
          </View>
          {/* Business contact (what customers and support see), not the login account. */}
          {!staff ? <Row label="Owner" value={v?.owner_name || user?.name || '—'} /> : <Row label="Signed in as" value={user?.name ?? '—'} />}
          <Row label="Business phone" value={v?.phone || '—'} />
          <Row label="Business email" value={v?.email || '—'} />
          {v?.address ? <Text style={[styles.muted, { marginTop: 6 }]}>{v.address}</Text> : null}
          {!staff && v ? <Row label="Commission" value={`${Number(v.commission_rate)}%`} /> : null}
        </Card>
        {!staff ? (
          <Card>
            <Item icon="storefront-outline" label="Business profile" onPress={() => router.push('/profile')} />
            <Item icon="location-outline" label="Store address & map pin" onPress={() => router.push('/store-location')} />
            <Item icon="card-outline" label="Bank details" onPress={() => router.push('/bank-details')} />
            <Item icon="cash-outline" label="Request payout" onPress={() => router.push('/payout-request')} />
            <Item icon="alert-circle-outline" label="Penalties & policy" onPress={() => router.push('/penalties')} />
            <Item icon="gift-outline" label="Refer a restaurant & earn" onPress={() => router.push('/referrals')} />
          </Card>
        ) : null}
        <Card>
          <Item icon="notifications-outline" label="Notifications" badge={unread || undefined} onPress={() => router.push('/notifications')} />
          {!staff ? <Item icon="time-outline" label="Store hours" onPress={() => router.push('/hours')} /> : null}
          <Item
            icon="albums-outline"
            label={v?.vendor_type === 'grocery' || v?.is_dark_store ? 'Aisles & categories' : 'Menu sections & categories'}
            onPress={() => router.push('/categories')}
          />
          <Item icon="help-buoy-outline" label="Help & support" onPress={() => router.push('/support')} />
        </Card>
        <OrderAlertsInfoCard settings />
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
