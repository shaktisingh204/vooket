import { Clock } from 'lucide-react';
import type { LiveEta } from '@/typings/ops';
import { cn } from '@/lib/utils';

const STAGE_LABEL: Record<string, string> = {
  to_pickup: 'to pickup',
  to_customer: 'to customer',
  to_destination: 'to drop',
};

/** "6 min to customer", "Arrived", or null when the server has no ETA. */
export function formatLiveEta(eta: LiveEta | null | undefined): string | null {
  if (!eta || eta.minutes === null || eta.minutes === undefined) return null;
  if (eta.minutes === 0) return 'Arrived';
  const stage = eta.stage ? STAGE_LABEL[eta.stage] ?? '' : '';
  return `${eta.minutes} min${stage ? ` ${stage}` : ''}`;
}

/**
 * The server ETA (same number the customer's tracking screen shows). Renders
 * nothing when the job is not moving.
 */
export function LiveEtaChip({ eta, className }: { eta: LiveEta | null | undefined; className?: string }) {
  const text = formatLiveEta(eta);
  if (!text) return null;
  const distance = eta?.distance_km !== null && eta?.distance_km !== undefined ? ` · ${eta.distance_km} km` : '';
  return (
    <span
      className={cn('inline-flex items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-700', className)}
      title={eta?.source === 'estimate' ? 'Server estimate (no route available)' : 'Server ETA, same as the customer sees'}
    >
      <Clock className="h-3 w-3" aria-hidden="true" />
      ETA {text}
      {distance}
    </span>
  );
}
