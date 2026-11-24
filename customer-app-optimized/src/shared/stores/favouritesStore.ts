import AsyncStorage from '@react-native-async-storage/async-storage';
import { create } from 'zustand';
import { createJSONStorage, persist } from 'zustand/middleware';
import { repositories } from '@/shared/repositories';
import { useAuthStore } from '@/features/auth/store/authStore';
import { toast } from '@/shared/stores/toastStore';

/**
 * Favourite (bookmarked) restaurants.
 *
 * The bookmark answers instantly from this device-local list. For a signed-in
 * customer every change is also saved on the server (`/food/restaurants/{id}/
 * favourite`), so "Saved restaurants" follows the account across devices; a
 * failed save is rolled back. A guest's bookmarks stay on the device and are
 * uploaded by `syncFromServer` once they sign in.
 */
interface FavouritesState {
  restaurantIds: number[];
  /** Toggles a restaurant and returns whether it is now a favourite. */
  toggleRestaurant: (id: number) => boolean;
  /** Reflect the server's verdict for one restaurant (e.g. the detail payload). */
  setRestaurant: (id: number, saved: boolean) => void;
  /** Merge the account's saved list with this device's, uploading local-only ids. */
  syncFromServer: () => Promise<void>;
}

const isSignedIn = () => useAuthStore.getState().isAuthenticated;

export const useFavouritesStore = create<FavouritesState>()(
  persist(
    (set, get) => ({
      restaurantIds: [],
      toggleRestaurant: (id) => {
        const current = get().restaurantIds;
        const saved = current.includes(id);
        set({ restaurantIds: saved ? current.filter((x) => x !== id) : [id, ...current] });

        if (isSignedIn()) {
          const request = saved ? repositories.favourites.removeRestaurant(id) : repositories.favourites.addRestaurant(id);
          request.catch(() => {
            get().setRestaurant(id, saved);
            toast(saved ? 'Could not remove this restaurant' : 'Could not save this restaurant', 'error');
          });
        }

        return !saved;
      },
      setRestaurant: (id, saved) => {
        const current = get().restaurantIds;
        if (current.includes(id) === saved) return;
        set({ restaurantIds: saved ? [id, ...current] : current.filter((x) => x !== id) });
      },
      syncFromServer: async () => {
        if (!isSignedIn()) return;
        const serverIds = await repositories.favourites.restaurantIds();
        const localOnly = get().restaurantIds.filter((id) => !serverIds.includes(id));
        await Promise.allSettled(localOnly.map((id) => repositories.favourites.addRestaurant(id)));
        set({ restaurantIds: [...localOnly, ...serverIds] });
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
