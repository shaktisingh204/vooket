import { useQuery } from '@tanstack/react-query';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import type { ActiveBatchJob, DeliveryOrder, PartnerRole, Ride } from '@/api/types';

export type ActiveJob =
  | { kind: 'delivery'; job: DeliveryOrder | ActiveBatchJob }
  | { kind: 'ride'; ride: Ride }
  | null;

export const activeJobKey = (role: PartnerRole | null) => ['active-job', role];

export function useActiveJob(role: PartnerRole | null) {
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
