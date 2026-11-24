import { apiClient } from '@/shared/services/apiClient';
import { IS_MOCK } from '@/shared/config/dataSource';
import type { Paginated } from '@/shared/types/api';
import type { Restaurant } from '@/shared/types/catalog';

/**
 * Restaurant page engagement endpoints: customer reviews and saved
 * (bookmarked) restaurants. In mock mode there is no backend, so reviews come
 * back empty and saved restaurants only live in the browser.
 */

export interface OutletReview {
  id: number;
  rating: number;
  comment: string | null;
  images?: string[];
  reviewer_name: string;
  /** "PS" for "Priya S." (older payloads omit it; derive from the name). */
  reviewer_initials?: string | null;
  created_at: string | null;
}

export interface ReviewSummary {
  average: number | null;
  count: number;
  /** Count per star, keyed "5" … "1". */
  distribution: Record<string, number>;
}

export interface ReviewsPage {
  page: Paginated<OutletReview>;
  summary: ReviewSummary | null;
}

function emptyPage<T>(): Paginated<T> {
  return { data: [], current_page: 1, last_page: 1, per_page: 10, total: 0 } as unknown as Paginated<T>;
}

export const reviewsService = {
  async forRestaurant(id: number, page = 1, perPage?: number): Promise<ReviewsPage> {
    if (IS_MOCK) return { page: emptyPage<OutletReview>(), summary: null };
    const qs = new URLSearchParams({ page: String(page) });
    if (perPage) qs.set('per_page', String(perPage));
    const { data, meta } = await apiClient.getWithMeta<Paginated<OutletReview>, { summary?: ReviewSummary }>(
      `/food/restaurants/${id}/reviews?${qs.toString()}`
    );
    return { page: data, summary: meta?.summary ?? null };
  },
};

export const favouritesService = {
  listRestaurants(page = 1): Promise<Paginated<Restaurant>> {
    if (IS_MOCK) return Promise.resolve(emptyPage<Restaurant>());
    return apiClient.get<Paginated<Restaurant>>(`/food/favourites?page=${page}`);
  },
  async restaurantIds(): Promise<number[]> {
    if (IS_MOCK) return [];
    const result = await apiClient.get<{ restaurant_ids?: number[] }>(`/food/favourites/ids`);
    return Array.isArray(result?.restaurant_ids) ? result.restaurant_ids.filter((id) => typeof id === 'number') : [];
  },
  addRestaurant(id: number): Promise<unknown> {
    if (IS_MOCK) return Promise.resolve(null);
    return apiClient.post(`/food/restaurants/${id}/favourite`);
  },
  removeRestaurant(id: number): Promise<unknown> {
    if (IS_MOCK) return Promise.resolve(null);
    return apiClient.delete(`/food/restaurants/${id}/favourite`);
  },
};
