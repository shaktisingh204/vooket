import React from 'react';
import { Text } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import type { PartnerRole } from '@/api/types';
import { Card, Muted, colors } from './ui';

/** How often the pause state is re-checked (an admin can pause or reopen any time). */
const POLL_MS = 60_000;

/**
 * "Paused in your zone" notice. While Vooket pauses a service in the zone,
 * dispatch silently skips the partner / driver, so this explains why no
 * offers arrive and when they are expected to return.
 */
export function ZoneClosureBanner({ role }: { role: PartnerRole | null }) {
  const closure = useQuery({
    queryKey: ['zone-closure', role],
    enabled: !!role,
    queryFn: () => (role === 'driver' ? driverApi.zoneClosure() : partnerApi.zoneClosure()),
    refetchInterval: POLL_MS,
  });

  const closures = closure.data?.closures ?? (closure.data?.closure ? [closure.data.closure] : []);
  if (closures.length === 0) return null;

  return (
    <Card style={{ backgroundColor: colors.warnSoft, borderColor: colors.warnSoft }}>
      <Text accessibilityRole="header" style={{ fontWeight: '800', color: colors.ink }}>
        Service paused in your zone
      </Text>
      {closures.map((c) => (
        <Muted key={c.id} style={{ marginTop: 4, color: colors.ink }}>
          {c.partner_message}
        </Muted>
      ))}
    </Card>
  );
}
