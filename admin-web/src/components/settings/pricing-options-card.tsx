import { useEffect, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Receipt } from 'lucide-react';
import { settingsApi } from '@/repositories/admin';
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/controls';
import { toast } from '@/components/ui/toast';
import type { AdminSetting } from '@/typings/models';

/** App settings group read by the backend PricingOptionsService. */
export const PRICING_OPTIONS_GROUP = 'pricing_options';
export const WEATHER_GST_KEY = 'delivery_gst_on_weather_surcharge';
export const GOLD_ORDER_KEY = 'gold_discount_applies';

export type GoldDiscountApplies = 'before_coupon' | 'after_coupon';

export const GOLD_ORDER_CHOICES: { value: GoldDiscountApplies; label: string; help: string }[] = [
  {
    value: 'before_coupon',
    label: 'Before coupon (on full item total)',
    help: 'Example: ₹400 of items, 10% Gold, ₹20 coupon → Gold ₹40, coupon ₹20.',
  },
  {
    value: 'after_coupon',
    label: 'After coupon (on total after coupon)',
    help: 'Example: ₹400 of items, 10% Gold, ₹20 coupon → coupon ₹20, Gold ₹38 (10% of ₹380).',
  },
];

export function isOn(value: string | null | undefined): boolean {
  return value === '1' || value === 'true';
}

export function goldOrderLabel(value: string | null | undefined): string {
  return (GOLD_ORDER_CHOICES.find((c) => c.value === value) ?? GOLD_ORDER_CHOICES[0]).label;
}

/**
 * Settings → Pricing options: the "let admin choose" pricing rules. Defaults
 * keep the behaviour the platform already had (weather GST off, Gold before
 * the coupon), so nothing changes until an admin flips one here.
 */
export function PricingOptionsCard({ settings }: { settings: AdminSetting[] }) {
  const qc = useQueryClient();
  const weather = settings.find((s) => s.key === WEATHER_GST_KEY) ?? null;
  const gold = settings.find((s) => s.key === GOLD_ORDER_KEY) ?? null;

  const savedWeather = isOn(weather?.value);
  const savedGold: GoldDiscountApplies = gold?.value === 'after_coupon' ? 'after_coupon' : 'before_coupon';
  const [weatherDraft, setWeatherDraft] = useState(savedWeather);
  const [goldDraft, setGoldDraft] = useState<GoldDiscountApplies>(savedGold);

  // Follow the stored values after a save or a refetch.
  useEffect(() => setWeatherDraft(savedWeather), [savedWeather]);
  useEffect(() => setGoldDraft(savedGold), [savedGold]);

  const changes: { id: number; value: string }[] = [];
  if (weather && weatherDraft !== savedWeather) changes.push({ id: weather.id, value: weatherDraft ? '1' : '0' });
  if (gold && goldDraft !== savedGold) changes.push({ id: gold.id, value: goldDraft });

  const save = useMutation({
    mutationFn: async (rows: { id: number; value: string }[]) => {
      for (const row of rows) await settingsApi.update(row.id, row.value);
    },
    onSuccess: () => {
      toast('Pricing options saved. New carts and orders use them right away.');
      void qc.invalidateQueries({ queryKey: ['admin-settings'] });
      void qc.invalidateQueries({ queryKey: ['admin-pricing-options'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not save the pricing options', 'error'),
  });

  const onSubmit = (e: FormEvent) => {
    e.preventDefault();
    if (changes.length > 0) save.mutate(changes);
  };

  return (
    <Card className="lg:col-span-2">
      <form onSubmit={onSubmit} role="group" aria-label="Pricing options" noValidate>
        <CardHeader className="flex-row items-start justify-between gap-3 px-0 pt-0">
          <div className="flex items-start gap-3">
            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
              <Receipt className="h-5 w-5" />
            </span>
            <div>
              <CardTitle>Pricing options</CardTitle>
              <CardDescription>
                How the customer bill is worked out. Carts already open are asked to refresh when you change these.
              </CardDescription>
            </div>
          </div>
          <Button type="submit" size="sm" disabled={changes.length === 0 || save.isPending}>
            {save.isPending ? 'Saving…' : 'Save'}
          </Button>
        </CardHeader>

        <div className="space-y-5">
          {weather && (
            <div className="flex items-start justify-between gap-4 rounded-xl border border-ink-200 p-3">
              <div>
                <p className="text-sm font-medium text-neutral-800">
                  Apply delivery GST to weather surcharge
                </p>
                <p className="mt-0.5 text-xs text-neutral-500">
                  Off: delivery GST is charged on the delivery fee and the extra distance charge only. On: the weather
                  surcharge is added to that amount before delivery GST is worked out, and the bill line reads "GST on
                  delivery &amp; weather surcharge". Gold free delivery never removes the weather surcharge or its GST.
                </p>
              </div>
              <Switch
                ariaLabel="Apply delivery GST to weather surcharge"
                checked={weatherDraft}
                onChange={setWeatherDraft}
                disabled={save.isPending}
              />
            </div>
          )}

          {gold && (
            <fieldset className="rounded-xl border border-ink-200 p-3">
              <legend className="px-1 text-sm font-medium text-neutral-800">Gold discount applies</legend>
              <p className="mb-2 text-xs text-neutral-500">
                Where the Vooket Gold % is taken. The plan's maximum discount per order applies either way, the
                coupon is never reduced, and the items never go below zero.
              </p>
              <div className="space-y-2">
                {GOLD_ORDER_CHOICES.map((choice) => (
                  <label key={choice.value} className="flex cursor-pointer items-start gap-2.5">
                    <input
                      type="radio"
                      name="gold-discount-applies"
                      value={choice.value}
                      checked={goldDraft === choice.value}
                      disabled={save.isPending}
                      onChange={() => setGoldDraft(choice.value)}
                      className="mt-1 h-4 w-4 accent-brand-600"
                    />
                    <span>
                      <span className="block text-sm text-neutral-800">{choice.label}</span>
                      <span className="block text-xs text-neutral-500">{choice.help}</span>
                    </span>
                  </label>
                ))}
              </div>
            </fieldset>
          )}
        </div>
      </form>
    </Card>
  );
}
