import React, { useEffect, useState } from 'react';
import { Text, View } from 'react-native';
import type { CustomerLiveLocation } from '@/api/types';
import { distanceKm, formatDistanceAway, formatUpdatedAgo } from '@/lib/geo';
import { currentPosition } from '@/services/location';
import { openNavigation } from '@/services/navigation';
import { Button, Muted, colors } from './ui';

/**
 * "Customer live location" row on the active delivery / ride: distance from
 * the partner's own position, how fresh the customer's position is, and a
 * Navigate button that opens maps at those coordinates.
 *
 * The backend sends `customer_live_location` only when the customer agreed to
 * share it with their assigned partner / driver and it is fresh, so when it
 * is absent this shows a one-line note and the screen's own address
 * navigation (`fallbackLabel`) is the way there.
 */
export function CustomerLiveLocationRow({
  live,
  who = 'Customer',
  fallbackLabel,
}: {
  live?: CustomerLiveLocation | null;
  who?: string;
  fallbackLabel: string;
}) {
  const [distance, setDistance] = useState<number | null>(null);
  const lat = live ? Number(live.latitude) : NaN;
  const lng = live ? Number(live.longitude) : NaN;
  const hasLive = Number.isFinite(lat) && Number.isFinite(lng);

  useEffect(() => {
    if (!hasLive) {
      setDistance(null);
      return;
    }
    let cancelled = false;
    void currentPosition().then((me) => {
      if (!cancelled) setDistance(me ? distanceKm(me, { lat, lng }) : null);
    });
    return () => {
      cancelled = true;
    };
  }, [hasLive, lat, lng]);

  if (!hasLive || !live) {
    return <Muted style={{ marginTop: 8 }}>{who} live location not shared. Using the {fallbackLabel}.</Muted>;
  }

  const details = [distance !== null ? formatDistanceAway(distance) : null, formatUpdatedAgo(live.updated_at)]
    .filter(Boolean)
    .join(' · ');

  return (
    <View
      testID="customer-live-location"
      style={{ marginTop: 12, padding: 12, borderRadius: 12, backgroundColor: colors.brandSoft }}
    >
      <Text style={{ fontWeight: '800', color: colors.brandDark }}>{who} live location</Text>
      {details ? <Muted>{details}</Muted> : null}
      <Button
        title={`Navigate to ${who.toLowerCase()} live location`}
        variant="secondary"
        onPress={() => openNavigation({ lat, lng, label: `${who} live location` })}
      />
    </View>
  );
}
