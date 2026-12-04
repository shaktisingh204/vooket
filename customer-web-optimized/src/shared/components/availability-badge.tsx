import { Clock } from 'lucide-react';
import { cn } from '@/shared/utils/utils';

/**
 * "Available at HH:mm" pill (R4-5 — ports the native component of the same
 * name). The backend evaluates a product's scheduled availability windows
 * and either emits `product.availability.next_available_at` on food or
 * `product.next_available_at` on grocery listings. When set the item is out
 * of its window — the card renders this stateless pill so the shopper knows
 * when it returns instead of seeing a generic "unavailable".
 */
export interface AvailabilityBadgeProps {
  /** Shape food's product detail returns under `product.availability`. */
  availability?: {
    available?: boolean;
    next_available_at?: string | null;
    reason?: string | null;
  } | null;
  /** Flat form the grocery listings surface alongside `in_stock`. */
  next_available_at?: string | null;
  className?: string;
}

function formatWhen(iso: string): string {
  const when = new Date(iso);
  if (Number.isNaN(when.getTime())) return '';

  const now = new Date();
  const sameDay =
    when.getFullYear() === now.getFullYear() &&
    when.getMonth() === now.getMonth() &&
    when.getDate() === now.getDate();

  const time = when.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  if (sameDay) return `Available at ${time}`;

  const day = when.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' });
  return `Available ${day} at ${time}`;
}

export function AvailabilityBadge({ availability, next_available_at, className }: AvailabilityBadgeProps) {
  const iso = availability?.next_available_at ?? next_available_at ?? null;
  if (!iso) return null;

  const label = formatWhen(iso);
  if (!label) return null;

  return (
    <span
      className={cn(
        'inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800 ring-1 ring-amber-200',
        className,
      )}
    >
      <Clock className="h-3 w-3" strokeWidth={2.2} />
      {label}
    </span>
  );
}

export default AvailabilityBadge;
