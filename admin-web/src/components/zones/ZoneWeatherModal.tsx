import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CloudRain, CloudSun, Sun, Umbrella } from 'lucide-react';
import { zonesApi } from '@/repositories/admin';
import { Modal } from '@/components/ui/modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input, Textarea } from '@/components/ui/input';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { cn } from '@/lib/utils';
import type { AdminZone, ZoneWeatherMode } from '@/typings/models';

export const WEATHER_LABELS: Record<ZoneWeatherMode, string> = {
  normal: 'Normal',
  rain: 'Rain',
  heavy_rain: 'Heavy rain',
  extreme_heat: 'Extreme heat',
};

/** Suggested extra delivery minutes when a mode is picked (admin can change it). */
const DEFAULT_BUFFER: Record<ZoneWeatherMode, number> = {
  normal: 0,
  rain: 10,
  heavy_rain: 20,
  extreme_heat: 10,
};

const MODE_ICONS: Record<ZoneWeatherMode, typeof Sun> = {
  normal: CloudSun,
  rain: Umbrella,
  heavy_rain: CloudRain,
  extreme_heat: Sun,
};

const MODES = Object.keys(WEATHER_LABELS) as ZoneWeatherMode[];

/** Small status badge for the zones table. */
export function ZoneWeatherBadge({ mode }: { mode?: ZoneWeatherMode | string | null }) {
  const value = (mode && mode in WEATHER_LABELS ? mode : 'normal') as ZoneWeatherMode;
  if (value === 'normal') return <span className="text-xs text-neutral-400">Normal</span>;
  return <Badge tone={value === 'extreme_heat' ? 'warning' : 'info'}>{WEATHER_LABELS[value]}</Badge>;
}

/**
 * Weather mode for one zone. In a weather mode customers in the zone see a
 * weather banner, delivery times get the extra minutes below and the weather
 * surcharge is added to Food and Grocery bills as its own line.
 */
export function ZoneWeatherModal({
  zone,
  onOpenChange,
}: {
  zone: AdminZone | null;
  onOpenChange: (open: boolean) => void;
}) {
  const qc = useQueryClient();
  const open = zone !== null;

  const weatherQuery = useQuery({
    queryKey: ['admin-zone-weather', zone?.id],
    queryFn: () => zonesApi.weather.get(zone!.id),
    enabled: open,
  });

  const [mode, setMode] = useState<ZoneWeatherMode>('normal');
  const [buffer, setBuffer] = useState('0');
  const [message, setMessage] = useState('');
  const [foodSurcharge, setFoodSurcharge] = useState('0');
  const [grocerySurcharge, setGrocerySurcharge] = useState('0');

  const data = weatherQuery.data;
  useEffect(() => {
    if (!data) return;
    setMode(data.weather_mode);
    setBuffer(String(data.weather_eta_buffer_minutes ?? 0));
    setMessage(data.weather_message ?? '');
    setFoodSurcharge(String(data.surcharge.food.amount ?? 0));
    setGrocerySurcharge(String(data.surcharge.grocery.amount ?? 0));
  }, [data]);

  const saveMutation = useMutation({
    mutationFn: () =>
      zonesApi.weather.update(zone!.id, {
        weather_mode: mode,
        weather_eta_buffer_minutes: Number(buffer) || 0,
        weather_message: message.trim() || null,
        food_surcharge: Number(foodSurcharge) || 0,
        grocery_surcharge: Number(grocerySurcharge) || 0,
      }),
    onSuccess: () => {
      toast('Weather mode updated');
      void qc.invalidateQueries({ queryKey: ['admin-zones'] });
      void qc.invalidateQueries({ queryKey: ['admin-zone-weather', zone?.id] });
      onOpenChange(false);
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  const pickMode = (next: ZoneWeatherMode) => {
    setMode(next);
    // Suggest a sensible buffer when switching from Normal; never override a value the admin typed.
    if (next !== 'normal' && (buffer === '' || Number(buffer) === 0)) setBuffer(String(DEFAULT_BUFFER[next]));
  };

  const defaultMessage = data?.modes.find((m) => m.value === mode)?.default_message ?? null;

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      title={zone ? `Weather — ${zone.name}` : 'Weather'}
      description="Customers in this zone see a weather banner, delivery times include the extra minutes and the weather surcharge is added to Food and Grocery bills."
      wide
    >
      {weatherQuery.isLoading ? (
        <Skeleton className="p-4" />
      ) : weatherQuery.isError || !data ? (
        <ErrorState onRetry={() => void weatherQuery.refetch()} />
      ) : (
        <div className="space-y-5">
          <div>
            <p className="mb-2 text-sm font-medium text-neutral-700">Weather mode</p>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4" role="radiogroup" aria-label="Weather mode">
              {MODES.map((value) => {
                const Icon = MODE_ICONS[value];
                const active = mode === value;
                return (
                  <button
                    key={value}
                    type="button"
                    role="radio"
                    aria-checked={active}
                    onClick={() => pickMode(value)}
                    className={cn(
                      'flex flex-col items-center gap-1.5 rounded-xl border px-3 py-3 text-sm font-medium transition',
                      active
                        ? 'border-brand-600 bg-brand-50 text-brand-700'
                        : 'border-neutral-200 text-neutral-600 hover:border-neutral-300',
                    )}
                  >
                    <Icon className="h-5 w-5" />
                    {WEATHER_LABELS[value]}
                  </button>
                );
              })}
            </div>
          </div>

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div>
              <label htmlFor="weather-buffer" className="mb-1.5 block text-sm font-medium text-neutral-700">
                Extra delivery time (min)
              </label>
              <Input id="weather-buffer" type="number" min={0} max={120} value={buffer} onChange={(e) => setBuffer(e.target.value)} />
              <p className="mt-1 text-[10px] text-neutral-400">Added to delivery times while the zone is not Normal.</p>
            </div>
            <div>
              <label htmlFor="weather-food" className="mb-1.5 block text-sm font-medium text-neutral-700">
                Food weather surcharge (₹)
              </label>
              <Input id="weather-food" type="number" min={0} step="1" value={foodSurcharge} onChange={(e) => setFoodSurcharge(e.target.value)} />
              <p className="mt-1 text-[10px] text-neutral-400">
                {data.surcharge.food.source === 'global' ? 'Currently using the global delivery fee rule.' : 'Charged per Food order.'}
              </p>
            </div>
            <div>
              <label htmlFor="weather-grocery" className="mb-1.5 block text-sm font-medium text-neutral-700">
                Grocery weather surcharge (₹)
              </label>
              <Input id="weather-grocery" type="number" min={0} step="1" value={grocerySurcharge} onChange={(e) => setGrocerySurcharge(e.target.value)} />
              <p className="mt-1 text-[10px] text-neutral-400">
                {data.surcharge.grocery.source === 'global' ? 'Currently using the global delivery fee rule.' : 'Charged per Grocery order.'}
              </p>
            </div>
          </div>

          <div>
            <label htmlFor="weather-message" className="mb-1.5 block text-sm font-medium text-neutral-700">
              Banner message (optional)
            </label>
            <Textarea
              id="weather-message"
              rows={2}
              maxLength={255}
              value={message}
              onChange={(e) => setMessage(e.target.value)}
              placeholder={defaultMessage ?? 'Shown to customers in this zone while the weather mode is on.'}
            />
            <p className="mt-1 text-[10px] text-neutral-400">Leave empty to use the standard message.</p>
          </div>

          {data.weather_updated_at && (
            <p className="text-xs text-neutral-400">Last changed {new Date(data.weather_updated_at).toLocaleString()}</p>
          )}

          <div className="flex justify-end gap-2">
            <Button variant="ghost" size="sm" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button size="sm" disabled={saveMutation.isPending} onClick={() => saveMutation.mutate()}>
              {saveMutation.isPending ? 'Saving…' : 'Save weather'}
            </Button>
          </div>
        </div>
      )}
    </Modal>
  );
}
