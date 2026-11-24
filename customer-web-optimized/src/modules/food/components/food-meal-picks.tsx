import { useQuery } from '@tanstack/react-query';
import { Coffee, Moon, Sun, Sunrise } from 'lucide-react';
import { apiClient } from '@/shared/services/apiClient';
import { useAuthStore } from '@/features/auth/store/authStore';
import { ProductCard } from '@/shared/components/product/product-card';
import type { Product } from '@/shared/types/catalog';
import { FoodSectionTitle } from './food-section-title';
import {
  MEAL_NAMES,
  asMealPeriod,
  mealRailTitle,
  reportMealPeriodEnd,
  useMealClock,
  type MealPeriod,
} from '../lib/mealPeriod';

/** Raw GET /ai/recommendations?vertical=food envelope (only what the rail reads). */
interface MealPicksResponse {
  items?: Product[];
  reason?: string | null;
  label?: string | null;
  meal_period?: string | null;
  matched_meal?: boolean;
  period_ends_at?: string | null;
}

export interface MealPicks {
  items: Product[];
  label: string | null;
  mealPeriod: MealPeriod | null;
  matchedMeal: boolean;
}

const MEAL_ICONS = { breakfast: Sunrise, lunch: Sun, snacks: Coffee, dinner: Moon } as const;

/** Sunrise / sun / cup / moon for breakfast / lunch / evening snacks / dinner. */
export function MealIcon({ period, className }: { period: MealPeriod; className?: string }) {
  const Icon = MEAL_ICONS[period];
  return <Icon className={className} aria-label={MEAL_NAMES[period]} data-meal={period} />;
}

export async function fetchMealPicks(opts: {
  veg: boolean;
  location: { latitude: number; longitude: number } | null;
}): Promise<MealPicks> {
  const qs = new URLSearchParams({ vertical: 'food', limit: '12' });
  if (opts.veg) qs.set('veg', '1');
  if (opts.location) {
    qs.set('latitude', String(opts.location.latitude));
    qs.set('longitude', String(opts.location.longitude));
  }
  const raw = await apiClient.get<MealPicksResponse>(`/ai/recommendations?${qs.toString()}`);
  reportMealPeriodEnd(raw?.period_ends_at);
  return {
    items: Array.isArray(raw?.items) ? raw.items : [],
    label: raw?.label ?? raw?.reason ?? null,
    mealPeriod: asMealPeriod(raw?.meal_period),
    matchedMeal: raw?.matched_meal === true,
  };
}

/**
 * The Food home's time-of-day dish rail: breakfast dishes in the morning,
 * lunch at lunch, evening snacks, dinner at night (backend `meal_period`,
 * admin-configurable windows). Keyed by the meal clock, so it refetches when
 * the meal changes. Signed-in customers only; renders nothing while loading,
 * on error or when there is nothing to show.
 */
export function FoodMealPicks({
  veg,
  location,
}: {
  veg: boolean;
  location: { latitude: number; longitude: number } | null;
}) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const meal = useMealClock();
  const query = useQuery({
    queryKey: ['ai', 'food-meal-picks', veg, location?.latitude ?? null, location?.longitude ?? null, meal],
    queryFn: () => fetchMealPicks({ veg, location }),
    enabled: isAuthenticated,
    staleTime: 5 * 60 * 1000,
    gcTime: 30 * 60 * 1000,
    retry: false,
    refetchOnWindowFocus: false,
  });

  const data = query.data;
  if (!data || data.items.length === 0) return null;

  const period = data.mealPeriod;
  const showMeal = period !== null && data.matchedMeal;

  return (
    <section aria-labelledby="meal-picks-title" data-meal-period={period ?? undefined}>
      <FoodSectionTitle id="meal-picks-title" subtitle={data.label ?? undefined}>
        <span className="inline-flex items-center gap-2">
          {showMeal && <MealIcon period={period} className="h-4 w-4 text-food-600" />}
          {mealRailTitle(period, data.matchedMeal).toUpperCase()}
        </span>
      </FoodSectionTitle>
      <div className="no-scrollbar -mx-[var(--page-gutter)] flex snap-x gap-3 overflow-x-auto px-[var(--page-gutter)] pb-1">
        {data.items.slice(0, 12).map((product) => (
          <ProductCard key={product.id} product={{ ...product, type: 'food' } as Product} type="food" horizontal />
        ))}
      </div>
    </section>
  );
}
