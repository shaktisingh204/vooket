import { CloudLightning } from 'lucide-react';
import { Button } from '@/shared/components/ui/button';
import { cn } from '@/shared/utils/utils';
import type { ServiceClosure } from '@/shared/types/api';

/**
 * Closed state for a service an admin has temporarily paused in the
 * customer's zone (riot, festival, bad weather...). The backend refuses cart,
 * checkout and order requests while the pause is active; this only explains
 * why and when the service is expected back.
 *
 * `variant="page"` replaces a listing; `variant="banner"` sits at the top of a
 * cart / checkout.
 */
export function ServiceClosureNotice({
  closure,
  variant = 'page',
  onChangeLocation,
  className,
}: {
  closure?: ServiceClosure | null;
  variant?: 'page' | 'banner';
  onChangeLocation?: () => void;
  className?: string;
}) {
  if (!closure) return null;

  const note = closure.message && closure.reason_code !== 'other' ? closure.message : null;

  if (variant === 'banner') {
    return (
      <div
        role="alert"
        className={cn(
          'flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-3.5 py-3 text-amber-900',
          className
        )}
      >
        <CloudLightning className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
        <div className="min-w-0 text-sm">
          <p className="font-semibold">{closure.customer_message}</p>
          <p className="mt-0.5 text-xs text-amber-800">
            {note ? `${note} ` : ''}
            {"You can't place this order until the service is back."}
          </p>
        </div>
      </div>
    );
  }

  return (
    <div
      role="status"
      className={cn('flex flex-col items-center justify-center gap-3 px-8 py-14 text-center animate-fade-in', className)}
    >
      <div className="flex h-16 w-16 items-center justify-center rounded-2xl bg-amber-50 text-amber-600">
        <CloudLightning className="h-8 w-8" />
      </div>
      <div className="max-w-md">
        <h3 className="text-base font-semibold text-neutral-900">Temporarily unavailable in your area</h3>
        <p className="mt-1 text-sm text-neutral-600">{closure.customer_message}</p>
        {note && <p className="mt-1 text-sm text-neutral-500">{note}</p>}
      </div>
      {onChangeLocation && (
        <Button variant="secondary" size="sm" onClick={onChangeLocation}>
          Change location
        </Button>
      )}
    </div>
  );
}
