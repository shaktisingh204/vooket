import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useAppStore } from '@/shared/stores/appStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import { coordsKey } from '@/shared/utils/geo';
import { foodService } from '@/modules/food/services';
import { groceryService } from '@/modules/grocery/services';
import { getActiveOrders, getZoneWeather } from '@/shared/services/homeExtras';
import type { Category } from '@/shared/types/catalog';

/** The signed-in customer's live orders and ride, polled while a home is open. */
export function useActiveOrders() {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  return useQuery({
    queryKey: ['active-orders'],
    queryFn: getActiveOrders,
    enabled: isAuthenticated,
    staleTime: 15 * 1000,
    refetchInterval: 30 * 1000,
    retry: false,
  });
}

/** Weather mode of the zone at the delivery location; a failure reads as normal. */
export function useZoneWeather() {
  const location = useAppStore((s) => s.location) ?? DEFAULT_LOCATION;
  return useQuery({
    queryKey: ['zone-weather', coordsKey(location)],
    queryFn: () => getZoneWeather({ latitude: location.latitude, longitude: location.longitude }).catch(() => null),
    staleTime: 2 * 60 * 1000,
    refetchInterval: 5 * 60 * 1000,
    refetchOnWindowFocus: false,
  });
}

export const FALLBACK_SEARCH_HINTS: Record<'food' | 'grocery', string[]> = {
  food: ['biryani', 'rasagola', 'pizza', 'masala dosa', 'paneer tikka', 'momos', 'chicken roll', 'gulab jamun'],
  grocery: ['milk', 'atta', 'eggs', 'bread', 'onion', 'basmati rice', 'paneer', 'chips'],
};

function hintsFromCategories(categories: Category[], fallback: string[]): string[] {
  const words: string[] = [];
  const add = (name?: string | null) => {
    const word = (name ?? '').trim().toLowerCase();
    if (word && word.length <= 22 && !words.includes(word)) words.push(word);
  };
  for (const category of categories) {
    add(category.name);
    for (const child of category.children ?? []) add(child.name);
  }
  for (const word of fallback) {
    if (words.length >= 4) break;
    add(word);
  }
  return words.slice(0, 10);
}

/**
 * Rotating search placeholder words: real category names (sharing the home's
 * own category query, so no extra request) with a fallback list.
 */
export function useSearchHints(service: 'food' | 'grocery' | 'rides'): string[] {
  const origin = useAppStore((s) => s.location) ?? DEFAULT_LOCATION;

  const food = useQuery({
    queryKey: ['food-categories'],
    queryFn: () => foodService.getCategories(),
    enabled: service === 'food',
    staleTime: 10 * 60 * 1000,
    gcTime: 30 * 60 * 1000,
    refetchOnWindowFocus: false,
  });

  const grocery = useQuery({
    queryKey: ['grocery-categories', coordsKey(origin)],
    queryFn: () => groceryService.getCategories({ latitude: origin.latitude, longitude: origin.longitude }),
    enabled: service === 'grocery',
    staleTime: 1000 * 60 * 10,
    gcTime: 1000 * 60 * 30,
    refetchOnWindowFocus: false,
  });

  return useMemo(() => {
    if (service === 'rides') return [];
    const fallback = FALLBACK_SEARCH_HINTS[service];
    const list = service === 'food' ? food.data : grocery.data?.categories;
    const words = hintsFromCategories(Array.isArray(list) ? list : [], fallback);
    return words.length > 0 ? words : fallback;
  }, [service, food.data, grocery.data]);
}
