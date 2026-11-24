import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { repositories } from '@/shared/repositories';
import { useAppStore } from '@/shared/stores/appStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import { coordsKey } from '@/shared/utils/geo';
import type { Category } from '@/shared/types/catalog';

/** Used until the API answers, and whenever it has too few names. */
export const FALLBACK_SEARCH_HINTS: Record<'food' | 'grocery', string[]> = {
  food: ['biryani', 'rasagola', 'pizza', 'masala dosa', 'paneer tikka', 'momos', 'chicken roll', 'gulab jamun'],
  grocery: ['milk', 'atta', 'eggs', 'bread', 'onion', 'basmati rice', 'paneer', 'chips'],
};

const MAX_HINTS = 10;

/** Category names (parents and children) as lower-case search words, de-duplicated. */
export function hintsFromCategories(categories: Category[], fallback: string[]): string[] {
  const words: string[] = [];
  const add = (name?: string | null) => {
    const word = (name ?? '').trim().toLowerCase();
    if (word && word.length <= 22 && !words.includes(word)) words.push(word);
  };
  for (const category of categories) {
    add(category.name);
    for (const child of category.children ?? []) add(child.name);
  }
  // Too few real names reads as a stutter; top up from the fallback list.
  for (const word of fallback) {
    if (words.length >= MAX_HINTS) break;
    if (words.length < 4) add(word);
  }
  return words.slice(0, MAX_HINTS);
}

/**
 * The rotating search placeholder words ("biryani", "rasagola"…): real
 * category names served at the delivery location, shared with the home's own
 * category query (same key, so no extra request), with a fallback list.
 */
export function useSearchHints(service: 'food' | 'grocery' | 'rides'): string[] {
  const origin = useAppStore((s) => s.location) ?? DEFAULT_LOCATION;
  const enabled = service !== 'rides';

  const food = useQuery({
    queryKey: ['food-categories', origin.latitude, origin.longitude],
    queryFn: () => repositories.food.getCategories({ latitude: origin.latitude, longitude: origin.longitude }),
    enabled: enabled && service === 'food',
    staleTime: 10 * 60 * 1000,
    gcTime: 30 * 60 * 1000,
    refetchOnWindowFocus: false,
  });

  const grocery = useQuery({
    queryKey: ['grocery-categories', coordsKey(origin)],
    queryFn: () => repositories.grocery.getCategories({ latitude: origin.latitude, longitude: origin.longitude }),
    enabled: enabled && service === 'grocery',
    staleTime: 10 * 60 * 1000,
  });

  return useMemo(() => {
    if (service === 'rides') return [];
    const fallback = FALLBACK_SEARCH_HINTS[service];
    const categories = service === 'food' ? (food.data ?? []) : (grocery.data?.categories ?? []);
    const words = hintsFromCategories(Array.isArray(categories) ? categories : [], fallback);
    return words.length > 0 ? words : fallback;
  }, [service, food.data, grocery.data]);
}
