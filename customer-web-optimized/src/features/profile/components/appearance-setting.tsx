import { Moon, Smartphone, Sun } from 'lucide-react';
import { Card } from '@/shared/components/ui/card';
import { cn } from '@/shared/utils/utils';
import {
  APPEARANCE_OPTIONS,
  setAppearancePreference,
  useAppearancePreference,
  type AppearancePreference,
} from '@/shared/theme/appearance';

const ICONS: Record<AppearancePreference, typeof Sun> = {
  light: Sun,
  dark: Moon,
  system: Smartphone,
};

/**
 * Profile > Appearance: Light / Dark / Use device setting. Stored in this
 * browser only; applied instantly to every screen.
 */
export function AppearanceSetting() {
  const preference = useAppearancePreference();
  return (
    <Card className="mt-4 p-4">
      <h2 id="appearance-heading" className="text-[15px] font-bold text-neutral-900">
        Appearance
      </h2>
      <p className="mt-0.5 text-xs text-neutral-500">Saved on this device</p>
      <div role="radiogroup" aria-labelledby="appearance-heading" className="mt-3 grid grid-cols-3 gap-2">
        {APPEARANCE_OPTIONS.map(({ value, label }) => {
          const Icon = ICONS[value];
          const selected = preference === value;
          return (
            <button
              key={value}
              type="button"
              role="radio"
              aria-checked={selected}
              onClick={() => setAppearancePreference(value)}
              className={cn(
                'flex flex-col items-center gap-1.5 rounded-xl border px-2 py-3 text-center text-xs font-semibold transition-colors',
                selected
                  ? 'border-brand-600 bg-brand-50 text-brand-700'
                  : 'border-neutral-200 text-neutral-700 hover:bg-neutral-50'
              )}
            >
              <Icon className="h-5 w-5" aria-hidden="true" />
              {label}
            </button>
          );
        })}
      </div>
    </Card>
  );
}
