import { useQuery } from '@tanstack/react-query';
import { Clock } from 'lucide-react';
import { driverApi } from '@/repositories/driver';
import { partnerApi } from '@/repositories/partner';
import { isActiveBatchJob } from '@/typings/models';
import type { LiveEta } from '@/typings/models';

const STAGE_LABEL: Record<string, string> = {
  to_pickup: 'to pickup',
  to_customer: 'to customer',
  to_destination: 'to drop',
};

/** "6 min to customer · 2.4 km", "Arrived", or null when the server has no ETA. */
export function formatLiveEta(eta: LiveEta | null | undefined): string | null {
  if (!eta || eta.minutes === null || eta.minutes === undefined) return null;
  if (eta.minutes === 0) return 'Arrived';
  const stage = eta.stage ? (STAGE_LABEL[eta.stage] ?? '') : '';
  const distance = eta.distance_km !== null && eta.distance_km !== undefined ? ` · ${eta.distance_km} km` : '';
  return `${eta.minutes} min${stage ? ` ${stage}` : ''}${distance}`;
}

/**
 * The latest server ETA for one order of the partner's active job. Read from
 * the polled active-job query (not the job store, which only syncs status
 * fields), so the number refreshes on every poll without re-rendering the
 * whole job. `enabled: false` only subscribes to the cache; the panel's own
 * query does the fetching.
 */
export function useActiveOrderEta(orderId: number): LiveEta | null {
  const { data } = useQuery({ queryKey: ['partner', 'active-job'], queryFn: () => partnerApi.activeJob(), enabled: false });
  if (!data) return null;
  if (isActiveBatchJob(data)) {
    return data.stops.find((stop) => stop.order_id === orderId)?.order?.live_eta ?? null;
  }
  return data.id === orderId ? (data.live_eta ?? null) : null;
}

/** The latest server ETA for the driver's active ride (see useActiveOrderEta). */
export function useActiveRideEta(rideId: number): LiveEta | null {
  const { data } = useQuery({ queryKey: ['driver', 'active-trip'], queryFn: () => driverApi.activeTrip(), enabled: false });
  return data && data.id === rideId ? (data.live_eta ?? null) : null;
}

/** Server ETA pill; renders nothing while the job is not moving. */
export function LiveEtaPill({ eta }: { eta: LiveEta | null }) {
  const text = formatLiveEta(eta);
  if (!text) return null;
  return (
    <span
      className="inline-flex items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-xs font-semibold text-sky-700"
      title="Server ETA, the same the customer sees"
    >
      <Clock className="h-3 w-3" aria-hidden="true" />
      ETA {text}
    </span>
  );
}
