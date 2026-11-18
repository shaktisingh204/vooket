import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Alert, Linking, Switch, Text, View } from 'react-native';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import { DeliveryJob } from '@/components/DeliveryJob';
import { OfferModal } from '@/components/OfferModal';
import { RideJob } from '@/components/RideJob';
import { Badge, Button, Card, KV, Label, Muted, Row, Screen, colors } from '@/components/ui';
import { activeJobKey, useActiveJob } from '@/hooks/useActiveJob';
import { useOffers, type Offer } from '@/hooks/useOffers';
import { money } from '@/lib/format';
import { startLocationUpdates, stopLocationUpdates } from '@/services/location';
import { registerForPush } from '@/services/push';
import { useAuthStore } from '@/store/auth';

export default function Home() {
  const qc = useQueryClient();
  const { role, profile, user, setOnline } = useAuthStore();
  const online = Boolean(profile?.is_online);
  const [toggling, setToggling] = useState(false);
  const [locationWarning, setLocationWarning] = useState<string | null>(null);
  const [dismissed, setDismissed] = useState<Set<string>>(new Set());

  const active = useActiveJob(role);
  const activeJob = active.data ?? null;
  const hasActive = !!activeJob;

  // Delivery partners on a grocery trip can still receive "extend trip" offers.
  const canReceiveOffers = online && (!hasActive || role === 'delivery_partner');
  const { offers, realtime } = useOffers(role, profile?.id ?? null, canReceiveOffers);
  const offer = useMemo(() => offers.find((o) => !dismissed.has(`${o.kind}-${o.id}`)) ?? null, [offers, dismissed]);

  const today = useQuery({
    queryKey: ['earnings', role, 'today'],
    enabled: !!role,
    queryFn: () => (role === 'driver' ? driverApi.earnings() : partnerApi.earnings({ period: 'today', per_page: 1 })),
  });

  // Location: on while online; ~10s with a job, ~30s idle; off when offline.
  useEffect(() => {
    let cancelled = false;
    if (!online) {
      void stopLocationUpdates();
      return;
    }
    startLocationUpdates(hasActive)
      .then((perm) => {
        if (cancelled) return;
        setLocationWarning(
          perm === 'denied'
            ? 'Location permission is off. You will not receive offers until it is allowed.'
            : perm === 'foreground-only'
              ? 'Allow location "All the time" so customers can track you while the app is in the background.'
              : null,
        );
      })
      .catch(() => undefined);
    return () => {
      cancelled = true;
    };
  }, [online, hasActive]);

  useEffect(() => {
    if (online && role) void registerForPush(role);
  }, [online, role]);

  const toggle = async () => {
    setToggling(true);
    try {
      const res = await (role === 'driver' ? driverApi.toggleAvailability() : partnerApi.toggleAvailability());
      setOnline(Boolean(res?.is_online));
    } catch (err) {
      Alert.alert('Could not change status', errorMessage(err));
    } finally {
      setToggling(false);
    }
  };

  const refreshJob = useCallback(() => {
    void qc.invalidateQueries({ queryKey: activeJobKey(role) });
  }, [qc, role]);

  const dismiss = (o: Offer) => setDismissed((s) => new Set(s).add(`${o.kind}-${o.id}`));

  const accept = async (o: Offer) => {
    if (o.kind === 'ride') await driverApi.acceptRequest(o.id);
    else await partnerApi.acceptOrder(o.id);
    dismiss(o);
    refreshJob();
    void qc.invalidateQueries({ queryKey: ['offers', role] });
  };

  const reject = async (o: Offer) => {
    if (o.kind === 'ride') await driverApi.rejectRequest(o.id);
    else await partnerApi.rejectOrder(o.id);
    dismiss(o);
    void qc.invalidateQueries({ queryKey: ['offers', role] });
  };

  return (
    <Screen refreshing={active.isRefetching} onRefresh={() => void active.refetch()}>
      <Row style={{ justifyContent: 'space-between', marginBottom: 12 }}>
        <View style={{ flex: 1 }}>
          <Text style={{ fontSize: 22, fontWeight: '800', color: colors.ink }}>Hi {user?.name?.split(' ')[0] ?? 'there'}</Text>
          <Muted>{role === 'driver' ? 'Ride driver' : 'Delivery partner'}</Muted>
        </View>
        {online ? <Badge text={realtime ? 'Live' : 'Polling'} tone={realtime ? 'ok' : 'neutral'} /> : null}
      </Row>

      <Card style={{ backgroundColor: online ? colors.okSoft : colors.card }}>
        <Row style={{ justifyContent: 'space-between' }}>
          <View>
            <Text style={{ fontSize: 18, fontWeight: '800', color: colors.ink }}>{online ? 'You are online' : 'You are offline'}</Text>
            <Muted>{online ? 'Receiving new offers' : 'Go online to start receiving offers'}</Muted>
          </View>
          <Switch value={online} disabled={toggling || (online && hasActive)} onValueChange={toggle} trackColor={{ true: colors.brand }} />
        </Row>
        {online && hasActive ? <Muted style={{ marginTop: 6 }}>Finish your active job before going offline.</Muted> : null}
        {locationWarning ? (
          <View style={{ marginTop: 8 }}>
            <Text style={{ color: colors.warn }}>{locationWarning}</Text>
            <Button title="Open settings" variant="ghost" onPress={() => void Linking.openSettings()} />
          </View>
        ) : null}
      </Card>

      {activeJob?.kind === 'delivery' ? <DeliveryJob job={activeJob.job} onChanged={refreshJob} /> : null}
      {activeJob?.kind === 'ride' ? <RideJob ride={activeJob.ride} onChanged={refreshJob} /> : null}

      {!hasActive && online ? (
        <Card>
          <Label>Waiting for offers</Label>
          <Muted>Stay in a busy area. New {role === 'driver' ? 'ride requests' : 'orders'} will pop up with a sound.</Muted>
        </Card>
      ) : null}

      <Card>
        <Label>Today</Label>
        <KV k="Earnings" v={money(today.data?.today ?? 0)} strong />
        <KV k="This week" v={money(today.data?.this_week ?? 0)} />
        <KV
          k={role === 'driver' ? 'Total trips' : 'Total deliveries'}
          v={String((role === 'driver' ? today.data?.total_trips : today.data?.total_deliveries) ?? '—')}
        />
      </Card>

      <OfferModal offer={offer} onAccept={accept} onReject={reject} onExpire={dismiss} />
    </Screen>
  );
}
