import { create } from 'zustand';
import { persist } from 'zustand/middleware';
import { useAuthStore } from '@/features/auth/store/authStore';
import { favouritesService } from '@/modules/food/services/engagement';
import { toast } from '@/shared/components/ui/toast';

/**
 * Saved (bookmarked) restaurants.
 *
 * The bookmark answers instantly from this browser's list. For a signed-in
 * customer every change is also saved on the account (rolled back if the save
 * fails), so "Saved restaurants" follows them across devices; a guest's
 * bookmarks stay in the browser and are uploaded by `syncFromServer` after
 * they sign in.
 */
interface FavouritesState {
  restaurantIds: number[];
  /** Toggles a restaurant and returns whether it is now saved. */
  toggleRestaurant: (id: number) => boolean;
  /** Reflect the server's verdict for one restaurant (the detail payload). */
  setRestaurant: (id: number, saved: boolean) => void;
  /** Merge the account's saved list with this browser's, uploading local-only ids. */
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
          const request = saved ? favouritesService.removeRestaurant(id) : favouritesService.addRestaurant(id);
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
        const serverIds = await favouritesService.restaurantIds();
        const localOnly = get().restaurantIds.filter((id) => !serverIds.includes(id));
        await Promise.allSettled(localOnly.map((id) => favouritesService.addRestaurant(id)));
        set({ restaurantIds: [...localOnly, ...serverIds] });
      },
    }),
    {
      name: 'vooket.favourite-restaurants',
      partialize: (state) => ({ restaurantIds: state.restaurantIds }),
    }
  )
);

export function useIsFavouriteRestaurant(id: number): boolean {
  return useFavouritesStore((s) => s.restaurantIds.includes(id));
}
