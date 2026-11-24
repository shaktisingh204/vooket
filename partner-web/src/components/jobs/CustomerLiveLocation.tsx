import { useEffect, useState } from 'react';
import { MapPin, Navigation } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { driverApi } from '@/repositories/driver';
import { partnerApi } from '@/repositories/partner';
import { isActiveBatchJob } from '@/typings/models';
import type { CustomerLiveLocation } from '@/typings/models';
import { distanceKm, formatDistanceAway, formatUpdatedAgo } from '@/lib/geo';
import { resolveDriverLocation } from '@/components/jobs/RouteMap';

/**
 * The customer's live position for one order of the partner's active job,
 * read from the polled active-job query (like useActiveOrderEta) so it
 * refreshes on every poll and never goes into the persisted job store. The
 * backend sends it only with the customer's consent, only to the assigned
 * partner and only while it is fresh.
 */
export function useActiveOrderCustomerLocation(orderId: number): CustomerLiveLocation | null {
  const { data } = useQuery({ queryKey: ['partner', 'active-job'], queryFn: () => partnerApi.activeJob(), enabled: false });
  if (!data) return null;
  if (isActiveBatchJob(data)) {
    return data.stops.find((stop) => stop.order_id === orderId)?.order?.customer_live_location ?? null;
  }
  return data.id === orderId ? (data.customer_live_location ?? null) : null;
}

/** The rider's live position for the driver's active ride (see useActiveOrderCustomerLocation). */
export function useActiveRideCustomerLocation(rideId: number): CustomerLiveLocation | null {
  const { data } = useQuery({ queryKey: ['driver', 'active-trip'], queryFn: () => driverApi.activeTrip(), enabled: false });
  return data && data.id === rideId ? (data.customer_live_location ?? null) : null;
}

/** { lat, lng } for the map pin, or null when there is no usable position. */
export function customerLivePoint(live: CustomerLiveLocation | null | undefined): { lat: number; lng: number } | null {
  if (!live) return null;
  const lat = Number(live.latitude);
  const lng = Number(live.longitude);
  return Number.isFinite(lat) && Number.isFinite(lng) ? { lat, lng } : null;
}

/** Google Maps directions to the customer's live coordinates. */
export function customerLiveNavigationUrl(point: { lat: number; lng: number }): string {
  return `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(`${point.lat},${point.lng}`)}&travelmode=driving`;
}

/**
 * "Customer live location" row: distance from this device, how fresh the
 * position is, and Navigate (Google Maps at the coordinates). Without a
 * shared position it says so and the address route stays the way there.
 */
export function CustomerLiveLocationRow({
  live,
  who = 'Customer',
  fallbackLabel,
}: {
  live: CustomerLiveLocation | null;
  who?: string;
  fallbackLabel: string;
}) {
  const point = customerLivePoint(live);
  const [distance, setDistance] = useState<number | null>(null);
  // Re-render each minute so "updated X min ago" keeps counting between polls.
  const [, setTick] = useState(0);

  useEffect(() => {
    const id = window.setInterval(() => setTick((t) => t + 1), 60_000);
    return () => window.clearInterval(id);
  }, []);

  useEffect(() => {
    if (!point) {
      setDistance(null);
      return;
    }
    let cancelled = false;
    void resolveDriverLocation().then((me) => {
      if (!cancelled) setDistance(me ? distanceKm(me, point) : null);
    });
    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [point?.lat, point?.lng]);

  if (!point || !live) {
    return (
      <p className="rounded-xl bg-ink-50 px-3 py-2 text-xs text-neutral-500">
        {who} live location not shared. Using the {fallbackLabel}.
      </p>
    );
  }

  const details = [distance !== null ? formatDistanceAway(distance) : null, formatUpdatedAgo(live.updated_at)]
    .filter(Boolean)
    .join(' · ');

  return (
    <div className="flex items-center justify-between gap-2 rounded-xl bg-violet-50 px-3 py-2" data-testid="customer-live-location">
      <div className="min-w-0">
        <p className="flex items-center gap-1 text-xs font-semibold uppercase text-violet-700">
          <MapPin className="h-3.5 w-3.5" aria-hidden="true" />
          {who} live location
        </p>
        {details && <p className="truncate text-xs text-neutral-600">{details}</p>}
      </div>
      <a
        href={customerLiveNavigationUrl(point)}
        target="_blank"
        rel="noreferrer noopener"
        aria-label={`Navigate to ${who.toLowerCase()} live location`}
        className="flex shrink-0 items-center gap-1.5 rounded-full bg-violet-600 px-3 py-1.5 text-xs font-bold text-white transition-opacity hover:opacity-90"
      >
        <Navigation className="h-3.5 w-3.5" />
        Navigate
      </a>
    </div>
  );
}
