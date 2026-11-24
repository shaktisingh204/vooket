import { useState } from 'react';
import { MapPin } from 'lucide-react';
import { BottomSheet } from '@/shared/components/ui/bottom-sheet';
import { Button } from '@/shared/components/ui/button';
import { toast } from '@/shared/components/ui/toast';
import { useShareLiveLocation } from '@/shared/hooks/useShareLiveLocation';
import { cn } from '@/shared/utils/utils';

/**
 * Live location sharing on a tracking page: the one-time consent sheet, then a
 * small "Sharing live location" pill with Stop while it is on.
 *
 * Nothing is sent before the customer clicks Allow. "Not now" is remembered on
 * the account (Edit profile → "Share live location during deliveries" changes
 * it); Stop ends sharing for this order / ride only.
 */
export function LiveLocationSharing({
  active,
  kind,
  id,
  className,
}: {
  active: boolean;
  kind: 'order' | 'ride';
  id: number | null | undefined;
  className?: string;
}) {
  const scope = id ? `${kind}:${id}` : null;
  const { status, allow, decline, stop } = useShareLiveLocation(active && !!scope, scope);
  const [dismissed, setDismissed] = useState(false);
  const [saving, setSaving] = useState(false);

  const helper = kind === 'ride' ? 'driver' : 'delivery partner';
  const thing = kind === 'ride' ? 'ride' : 'order';

  const answer = async (allowSharing: boolean) => {
    setSaving(true);
    try {
      await (allowSharing ? allow() : decline());
      setDismissed(true);
      if (!allowSharing) toast('You can turn this on under Edit profile', 'info');
    } catch {
      toast('Could not save your choice. Please try again.', 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <>
      {status === 'sharing' && (
        <div
          role="status"
          className={cn(
            'inline-flex items-center gap-1.5 rounded-full border border-green-200 bg-green-50 py-1 pl-2.5 pr-1 text-xs font-bold text-green-800',
            className
          )}
        >
          <span className="relative flex h-2 w-2">
            <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-green-500 opacity-60 motion-reduce:animate-none" />
            <span className="relative inline-flex h-2 w-2 rounded-full bg-green-600" />
          </span>
          <MapPin className="h-3.5 w-3.5" aria-hidden />
          Sharing live location
          <button
            type="button"
            onClick={stop}
            aria-label="Stop sharing live location"
            className="ml-1 rounded-full border border-green-200 bg-white px-2.5 py-0.5 text-xs font-extrabold text-danger hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-brand-600"
          >
            Stop
          </button>
        </div>
      )}

      <BottomSheet
        open={status === 'ask' && !dismissed}
        onOpenChange={(open) => {
          if (!open) setDismissed(true);
        }}
        title="Share your live location?"
      >
        <span className="mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-brand-50 text-brand-600">
          <MapPin className="h-6 w-6" aria-hidden />
        </span>
        <p className="text-[15px] leading-relaxed text-neutral-800">
          Share your live location with your {helper} while this {thing} is active, so they can find you. Sharing stops
          automatically when it ends.
        </p>
        <p className="mt-2 text-xs leading-relaxed text-neutral-500">
          Vooket support can see it too while the {thing} is active. You can change this anytime under Edit profile.
        </p>
        <div className="mt-5 flex gap-2">
          <Button variant="outline" className="flex-1" onClick={() => void answer(false)} disabled={saving}>
            Not now
          </Button>
          <Button className="flex-1" onClick={() => void answer(true)} disabled={saving}>
            Allow
          </Button>
        </div>
      </BottomSheet>
    </>
  );
}
