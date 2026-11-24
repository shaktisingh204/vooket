import { useQuery } from '@tanstack/react-query';
import { PauseCircle } from 'lucide-react';
import { driverApi } from '@/repositories/driver';
import { partnerApi } from '@/repositories/partner';
import type { PartnerRole } from '@/typings/models';

/** How often the pause state is re-checked (an admin can pause or reopen any time). */
const POLL_MS = 60_000;

/**
 * "Paused in your zone" notice. While Vooket pauses a service in the zone,
 * dispatch silently skips the partner / driver, so this explains why no
 * offers arrive and when they are expected to return.
 */
export function ZoneClosureBanner({ role }: { role: PartnerRole }) {
  const closure = useQuery({
    queryKey: ['zone-closure', role],
    queryFn: () => (role === 'driver' ? driverApi.zoneClosure() : partnerApi.zoneClosure()),
    refetchInterval: POLL_MS,
  });

  const closures = closure.data?.closures ?? (closure.data?.closure ? [closure.data.closure] : []);
  if (closures.length === 0) return null;

  return (
    <div role="status" className="mb-6 flex gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-amber-900">
      <PauseCircle className="mt-0.5 h-5 w-5 shrink-0" />
      <div>
        <p className="font-semibold">Service paused in your zone</p>
        {closures.map((c) => (
          <p key={c.id} className="mt-0.5 text-sm text-amber-800">
            {c.partner_message}
          </p>
        ))}
      </div>
    </div>
  );
}
