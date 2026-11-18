import { useEffect } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import * as Notifications from 'expo-notifications';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import type { ActiveBatchJob, DeliveryOrder, PartnerRole, Ride } from '@/api/types';

export type ActiveJob =
  | { kind: 'delivery'; job: DeliveryOrder | ActiveBatchJob }
  | { kind: 'ride'; ride: Ride }
  | null;

export const activeJobKey = (role: PartnerRole | null) => ['active-job', role];

/** Push events that take the current job away from this partner/driver. */
const JOB_ENDED_EVENTS = new Set([
  'partner.delivery_unassigned',
  'partner.delivery_cancelled',
  'driver.trip_cancelled',
]);

export function useActiveJob(role: PartnerRole | null) {
  const qc = useQueryClient();

  // Drop the job immediately when the backend says it was reassigned or
  // cancelled, instead of waiting for the next poll.
  useEffect(() => {
    if (!role) return;
    const sub = Notifications.addNotificationReceivedListener((n) => {
      const event = (n.request.content.data as { event?: unknown } | null)?.event;
      if (typeof event === 'string' && JOB_ENDED_EVENTS.has(event)) {
        void qc.invalidateQueries({ queryKey: activeJobKey(role) });
      }
    });
    return () => sub.remove();
  }, [role, qc]);

  return useQuery({
    queryKey: activeJobKey(role),
    enabled: !!role,
    refetchInterval: 10_000,
    refetchIntervalInBackground: true,
    queryFn: async (): Promise<ActiveJob> => {
      if (role === 'driver') {
        const ride = await driverApi.activeTrip();
        return ride && ride.id ? { kind: 'ride', ride } : null;
      }
      const job = await partnerApi.activeJob();
      if (!job || (typeof job === 'object' && Object.keys(job).length === 0)) return null;
      return { kind: 'delivery', job };
    },
  });
}
