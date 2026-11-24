import { useQuery } from '@tanstack/react-query';
import { CloudLightning } from 'lucide-react';
import { zoneClosureApi } from '@/repositories/zoneClosure';

/**
 * "Temporarily closed by Vooket" banner, shown while an admin has paused the
 * vendor's service in its zone. Polls so the banner appears and clears
 * without a reload.
 */
export function ZoneClosureBanner() {
  const { data } = useQuery({
    queryKey: ['vendor-zone-closure'],
    queryFn: zoneClosureApi.get,
    refetchInterval: 60_000,
    staleTime: 30_000,
  });

  const closure = data?.closure;
  if (!closure) return null;

  return (
    <div
      role="status"
      className="flex items-start gap-3 border-b border-amber-200 bg-amber-50 px-4 py-3 text-amber-900 sm:px-6"
    >
      <CloudLightning className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
      <div className="min-w-0 text-sm">
        <p className="font-semibold">{closure.vendor_message}</p>
        <p className="text-xs text-amber-800">
          Customers in your area cannot place new orders until then.
          {closure.message && closure.reason_code !== 'other' ? ` Note from Vooket: ${closure.message}` : ''}
        </p>
      </div>
    </div>
  );
}
