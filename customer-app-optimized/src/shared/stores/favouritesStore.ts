import AsyncStorage from '@react-native-async-storage/async-storage';
import { create } from 'zustand';
import { createJSONStorage, persist } from 'zustand/middleware';

/**
 * Favourite (bookmarked) restaurants.
 *
 * The backend has no favourites/wishlist endpoint, so the bookmark on the
 * restaurant cards persists to this device instead of pretending to sync.
 */
interface FavouritesState {
  restaurantIds: number[];
  /** Toggles a restaurant and returns whether it is now a favourite. */
  toggleRestaurant: (id: number) => boolean;
}

export const useFavouritesStore = create<FavouritesState>()(
  persist(
    (set, get) => ({
      restaurantIds: [],
      toggleRestaurant: (id) => {
        const current = get().restaurantIds;
        const saved = current.includes(id);
        set({ restaurantIds: saved ? current.filter((x) => x !== id) : [id, ...current] });
        return !saved;
      },
    }),
    {
      name: 'vooket.favourite-restaurants',
      storage: createJSONStorage(() => AsyncStorage),
      partialize: (state) => ({ restaurantIds: state.restaurantIds }),
    }
  )
);

export function useIsFavouriteRestaurant(id: number): boolean {
  return useFavouritesStore((s) => s.restaurantIds.includes(id));
}
