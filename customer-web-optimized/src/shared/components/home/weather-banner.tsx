import { CloudRain, CloudRainWind, ThermometerSun } from 'lucide-react';
import { useZoneWeather } from '@/shared/hooks/useHomeExtras';
import { cn } from '@/shared/utils/utils';

const TONES = {
  rain: { box: 'border-blue-200 bg-blue-50 text-blue-900', icon: CloudRain },
  heavy_rain: { box: 'border-indigo-200 bg-indigo-50 text-indigo-900', icon: CloudRainWind },
  extreme_heat: { box: 'border-orange-200 bg-orange-50 text-orange-900', icon: ThermometerSun },
} as const;

/**
 * "It's raining in your area — deliveries may take longer." Shown on the homes
 * while Admin has the customer's zone in a weather mode; nothing otherwise.
 */
export function WeatherBanner({ className }: { className?: string }) {
  const { data } = useZoneWeather();
  if (!data?.is_active || data.mode === 'normal' || !data.message) return null;

  const tone = TONES[data.mode] ?? TONES.rain;
  const Icon = tone.icon;

  return (
    <div role="status" className={cn('flex items-center gap-3 rounded-2xl border px-3.5 py-2.5', tone.box, className)}>
      <Icon className="h-5 w-5 shrink-0" />
      <div className="min-w-0">
        <p className="text-[13px] font-bold leading-snug">{data.message}</p>
        {data.eta_buffer_minutes > 0 ? (
          <p className="text-[11px] opacity-80">Up to {data.eta_buffer_minutes} min extra.</p>
        ) : null}
      </div>
    </div>
  );
}
