import { RefreshCw } from 'lucide-react';
import { cn } from '@/shared/utils/utils';

interface OrderStatusBandProps {
  tone: 'brand' | 'food' | 'grocery';
  restaurantName: string;
  title: string;
  subtitle: string;
  /** Real, backend-derived ETA copy (e.g. "~12 min"); omitted when unknown. */
  etaLabel?: string | null;
  refreshing?: boolean;
  onRefresh?: () => void;
}

/**
 * Status header band at the top of the order tracking page. It continues the
 * service-coloured app header above it (Food red / Grocery gold), so the two
 * read as one band: outlet name, the short live status ("Preparing your
 * order", "On the way"), a one-line explanation with a refresh control, and
 * the live ETA when the backend has one.
 */
export function OrderStatusBand({ tone, restaurantName, title, subtitle, etaLabel, refreshing = false, onRefresh }: OrderStatusBandProps) {
  const grocery = tone === 'grocery';
  const chip = grocery ? 'bg-ink-900/10' : 'bg-black/15';

  return (
    <section
      aria-label="Order status"
      className={cn(
        grocery ? 'bg-grocery-500 text-ink-900' : tone === 'food' ? 'bg-food-600 text-white' : 'bg-brand-600 text-white'
      )}
    >
      <div className="mx-auto flex w-full max-w-2xl flex-col items-center gap-2 px-[var(--page-gutter)] pb-4 pt-2">
        <p className={cn('max-w-full truncate text-[13px] font-semibold', grocery ? 'text-ink-900/65' : 'text-white/75')}>
          {restaurantName}
        </p>
        <h1 className="text-center text-[22px] font-extrabold leading-tight">{title}</h1>
        <div className="flex w-full items-center gap-2">
          <p className={cn('flex min-h-[38px] min-w-0 flex-1 items-center justify-center truncate rounded-xl px-3 text-center text-[13px] font-medium', chip)}>
            {subtitle}
          </p>
          {onRefresh ? (
            <button
              type="button"
              onClick={onRefresh}
              disabled={refreshing}
              aria-label="Refresh order status"
              className={cn('flex h-[38px] w-[38px] shrink-0 items-center justify-center rounded-xl transition-opacity hover:opacity-80', chip)}
            >
              <RefreshCw className={cn('h-4 w-4', refreshing && 'animate-spin')} />
            </button>
          ) : null}
        </div>
        {etaLabel ? (
          <span
            className={cn(
              'inline-flex items-center rounded-full bg-white px-3.5 py-1 text-[13px] font-extrabold',
              grocery ? 'text-grocery-800' : tone === 'food' ? 'text-food-700' : 'text-brand-700'
            )}
          >
            Arriving in {etaLabel}
          </span>
        ) : null}
      </div>
    </section>
  );
}
