import React, { useState } from 'react';
import { Alert } from 'react-native';
import { router } from 'expo-router';
import { errorMessage } from '@/api/client';
import type { DeliveryPartner, Driver } from '@/api/types';
import { RankCard } from '@/components/RankCard';
import { DriverRankCard } from '@/components/DriverRankCard';
import { Badge, Button, Card, KV, Label, Row, Screen, Title } from '@/components/ui';
import { titleCase, toNum } from '@/lib/format';
import { rolesOf, useAuthStore } from '@/store/auth';

export default function Profile() {
  const { user, role, profile, logout, switchRole } = useAuthStore();
  const [busy, setBusy] = useState(false);
  const roles = rolesOf(user);
  const driver = role === 'driver' ? (profile as Driver | null) : null;
  const partner = role === 'delivery_partner' ? (profile as DeliveryPartner | null) : null;

  const doLogout = () =>
    Alert.alert('Log out?', 'You will go offline and stop sharing location.', [
      { text: 'Cancel', style: 'cancel' },
      {
        text: 'Log out',
        style: 'destructive',
        onPress: async () => {
          await logout();
          router.replace('/login');
        },
      },
    ]);

  return (
    <Screen>
      <Title sub={user?.phone ?? user?.email ?? ''}>{user?.name ?? 'Profile'}</Title>
      <Card>
        <Row style={{ justifyContent: 'space-between' }}>
          <Label>{role === 'driver' ? 'Ride driver' : 'Delivery partner'}</Label>
          <Badge text={titleCase(profile?.status ?? '')} tone="ok" />
        </Row>
        <KV k="Rating" v={profile?.rating ? toNum(profile.rating).toFixed(1) : '—'} />
        {partner ? <KV k="Service" v={titleCase(partner.service_type ?? '')} /> : null}
        <KV k="Vehicle" v={`${driver?.vehicle_type?.name ?? partner?.vehicle_type ?? ''} ${profile?.vehicle_number ?? ''}`.trim() || '—'} />
        {profile?.vehicle_model ? <KV k="Model" v={`${profile.vehicle_model} ${profile.vehicle_color ?? ''}`} /> : null}
        <KV k={role === 'driver' ? 'Trips' : 'Deliveries'} v={String((driver?.total_trips ?? partner?.total_deliveries) ?? 0)} />
      </Card>
      {partner ? <RankCard /> : null}
      {driver ? <DriverRankCard /> : null}
      <Card>
        <Label>Bank</Label>
        <KV k="Account" v={profile?.bank_account_number ? `••••${String(profile.bank_account_number).slice(-4)}` : 'Not added'} />
        <KV k="IFSC" v={profile?.bank_ifsc ?? '—'} />
      </Card>
      <Button title="Edit vehicle & bank details" variant="secondary" onPress={() => router.push('/profile-edit')} />
      <Button title="Documents & application" variant="secondary" onPress={() => router.push('/status')} />
      <Button title="Notifications" variant="secondary" onPress={() => router.push('/notifications')} />
      <Button title="Notification sounds" variant="secondary" onPress={() => router.push('/voice-prompts')} />
      <Button title="Refer a restaurant & earn" variant="secondary" onPress={() => router.push('/referrals')} />
      <Button title="Refer a partner or rider & earn" variant="secondary" onPress={() => router.push('/partner-referrals')} />
      {roles.length > 1 ? (
        <Button
          title={`Switch to ${role === 'driver' ? 'delivery partner' : 'ride driver'}`}
          variant="ghost"
          loading={busy}
          onPress={async () => {
            setBusy(true);
            try {
              await switchRole();
              router.replace('/');
            } catch (err) {
              Alert.alert('Could not switch role', errorMessage(err));
            } finally {
              setBusy(false);
            }
          }}
        />
      ) : null}
      <Button title="Log out" variant="danger" onPress={doLogout} />
    </Screen>
  );
}
