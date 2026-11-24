import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { BellRing } from 'lucide-react';
import { settingsApi } from '@/repositories/admin';
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast';
import type { AdminSetting } from '@/typings/models';

/** App setting read by the vendor panel and store app (backend VendorOrderAlertSettings). */
export const RING_MINUTES_KEY = 'vendor_new_order_ring_minutes';
export const RING_MINUTES_MIN = 1;
export const RING_MINUTES_MAX = 30;
const RING_MINUTES_DEFAULT = 5;

/** Same rule as the backend (`required|integer|min:1|max:30`); null when valid. */
export function validateRingMinutes(raw: string): string | null {
  const value = raw.trim();
  if (value === '') return 'Enter the number of minutes.';
  if (!/^\d+$/.test(value)) return 'Use a whole number of minutes.';
  const minutes = Number(value);
  if (minutes < RING_MINUTES_MIN || minutes > RING_MINUTES_MAX) {
    return `Choose between ${RING_MINUTES_MIN} and ${RING_MINUTES_MAX} minutes.`;
  }
  return null;
}

/**
 * Settings → Vendor alerts: how long a new order keeps ringing on the store
 * panel and store app before it goes quiet (it stops earlier once accepted,
 * rejected or acknowledged). Saved on its own, straight to the app setting.
 */
export function VendorRingDurationCard({ setting }: { setting: AdminSetting }) {
  const qc = useQueryClient();
  const saved = setting.value ?? String(RING_MINUTES_DEFAULT);
  const [draft, setDraft] = useState(saved);
  const [touched, setTouched] = useState(false);

  // Follow the stored value after a save or a refetch.
  useEffect(() => {
    setDraft(saved);
    setTouched(false);
  }, [saved]);

  const error = validateRingMinutes(draft);
  const dirty = draft.trim() !== saved;
  const shownMinutes = error ? saved : draft.trim();

  const save = useMutation({
    mutationFn: (minutes: string) => settingsApi.update(setting.id, minutes),
    onSuccess: () => {
      toast('Vendor ring duration saved');
      void qc.invalidateQueries({ queryKey: ['admin-settings'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not save the ring duration', 'error'),
  });

  const onSubmit = (e: FormEvent) => {
    e.preventDefault();
    setTouched(true);
    if (error || !dirty) return;
    save.mutate(draft.trim());
  };

  return (
    <Card className="lg:col-span-2">
      <form onSubmit={onSubmit} role="group" aria-label="Vendor alerts" noValidate>
        <CardHeader className="flex-row items-start justify-between gap-3 px-0 pt-0">
          <div className="flex items-start gap-3">
            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
              <BellRing className="h-5 w-5" />
            </span>
            <div>
              <CardTitle>Vendor alerts</CardTitle>
              <CardDescription>How long the store panel and store app ring for a new order.</CardDescription>
            </div>
          </div>
          <Button type="submit" size="sm" disabled={!dirty || save.isPending}>
            {save.isPending ? 'Saving…' : 'Save'}
          </Button>
        </CardHeader>

        <div className="max-w-xs">
          <label htmlFor="vendor-ring-minutes" className="mb-1.5 block text-sm font-medium text-neutral-700">
            New order ring duration (minutes)
          </label>
          <Input
            id="vendor-ring-minutes"
            type="number"
            inputMode="numeric"
            min={RING_MINUTES_MIN}
            max={RING_MINUTES_MAX}
            step={1}
            value={draft}
            aria-invalid={touched && error ? true : undefined}
            aria-describedby="vendor-ring-minutes-help"
            onChange={(e) => {
              setDraft(e.target.value);
              setTouched(true);
            }}
          />
        </div>
        <p id="vendor-ring-minutes-help" className="mt-1.5 text-xs text-neutral-500">
          New orders ring on the vendor's screen until accepted, for up to {shownMinutes} {shownMinutes === '1' ? 'minute' : 'minutes'}.
        </p>
        {touched && error && (
          <p role="alert" className="mt-1 text-xs font-medium text-red-600">
            {error}
          </p>
        )}
      </form>
    </Card>
  );
}
