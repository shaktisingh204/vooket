import { cn } from '@/shared/utils/utils';

/**
 * Payload for a zone's currently-active time band (R4-1). Mirrors the shape
 * the backend's ZoneTimeBandService exposes through the serviceability APIs.
 */
export interface TimeBandBannerPayload {
  label: string | null;
  ends_at: string | null;
  cod_enabled: boolean;
  online_enabled: boolean;
}

interface TimeBandBannerProps {
  /**
   * The band currently in force for the customer's zone + service. Pass
   * null/undefined when the serviceability response reports no band — the
   * component then renders nothing.
   *
   * ```tsx
   * <TimeBandBanner timeBand={serviceability?.time_band ?? null} />
   * ```
   */
  timeBand: TimeBandBannerPayload | null | undefined;
  className?: string;
}

/**
 * Amber banner surfaced when the customer's zone has a time-of-day band
 * active that narrows the delivery radius or blocks a payment method. Purely
 * presentational — callers decide where it sits in the layout.
 */
export function TimeBandBanner({ timeBand, className }: TimeBandBannerProps) {
  if (!timeBand) return null;

  const label = timeBand.label ?? 'Zone restricted';
  const endsAt = timeBand.ends_at;
  const headline = endsAt ? `${label} until ${endsAt}` : label;

  const restrictions: string[] = [];
  if (!timeBand.cod_enabled) restrictions.push('Cash on delivery is unavailable.');
  if (!timeBand.online_enabled) restrictions.push('Online payment is unavailable.');

  return (
    <div
      role="alert"
      className={cn(
        'rounded-2xl border border-amber-200 bg-amber-50 px-3.5 py-3 text-amber-900 shadow-[0_6px_18px_-12px_rgb(146_64_14/0.4)]',
        className,
      )}
    >
      <p className="text-sm font-bold text-amber-900">{headline}</p>
      {restrictions.length > 0 && (
        <p className="mt-0.5 text-xs text-amber-800">{restrictions.join(' ')}</p>
      )}
    </div>
  );
}

export default TimeBandBanner;
