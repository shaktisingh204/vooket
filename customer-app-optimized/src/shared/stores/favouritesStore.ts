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
  /**
   * Bookmarks made while signed out, still to be uploaded to the account on
   * the next sign-in. Only these are ever uploaded: anything else in
   * `restaurantIds` already came from (or was saved to) the server.
   */
  pendingGuestIds: number[];
  /** Account the list belongs to (null for a guest's list). */
  ownerId: number | null;
  /** Toggles a restaurant and returns whether it is now a favourite. */
  toggleRestaurant: (id: number) => boolean;
  /** Reflect the server's verdict for one restaurant (e.g. the detail payload). */
  setRestaurant: (id: number, saved: boolean) => void;
  /** Load the account's saved list, adding only the bookmarks made here as a guest. */
  syncFromServer: () => Promise<void>;
  /** Forget every bookmark on this device (sign-out or a different account). */
  reset: () => void;
}

const isSignedIn = () => useAuthStore.getState().isAuthenticated;
const currentUserId = () => useAuthStore.getState().user?.id ?? null;
const without = (ids: number[], id: number) => ids.filter((x) => x !== id);

export const useFavouritesStore = create<FavouritesState>()(
  persist(
    (set, get) => ({
      restaurantIds: [],
      pendingGuestIds: [],
      ownerId: null,
      toggleRestaurant: (id) => {
        const current = get().restaurantIds;
        const saved = current.includes(id);
        set({ restaurantIds: saved ? without(current, id) : [id, ...current] });

        if (!isSignedIn()) {
          const pending = without(get().pendingGuestIds, id);
          set({ pendingGuestIds: saved ? pending : [id, ...pending] });
        } else {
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
        set({ restaurantIds: saved ? [id, ...current] : without(current, id) });
      },
      syncFromServer: async () => {
        if (!isSignedIn()) return;
        const userId = currentUserId();
        // A list left behind by another account is never merged into this one.
        if (get().ownerId !== null && get().ownerId !== userId) get().reset();
        const serverIds = await repositories.favourites.restaurantIds();
        // The account's list is authoritative; only bookmarks made as a guest
        // are added to it (an un-save on another device stays un-saved).
        const guestOnly = get().pendingGuestIds.filter((id) => !serverIds.includes(id));
        await Promise.allSettled(guestOnly.map((id) => repositories.favourites.addRestaurant(id)));
        set({ restaurantIds: [...guestOnly, ...serverIds], pendingGuestIds: [], ownerId: userId });
      },
      reset: () => set({ restaurantIds: [], pendingGuestIds: [], ownerId: null }),
    }),
    {
      name: 'vooket.favourite-restaurants',
      storage: createJSONStorage(() => AsyncStorage),
      partialize: (state) => ({ restaurantIds: state.restaurantIds, pendingGuestIds: state.pendingGuestIds, ownerId: state.ownerId }),
    }
  )
);

export function useIsFavouriteRestaurant(id: number): boolean {
  return useFavouritesStore((s) => s.restaurantIds.includes(id));
}

// Bookmarks belong to one account: forget them on sign-out (including a 401
// that signs the customer out) and when a different account signs in, so the
// next person on this device neither sees nor inherits them.
useAuthStore.subscribe((state, previous) => {
  const signedOut = previous.isAuthenticated && !state.isAuthenticated;
  const switched = !!previous.user?.id && !!state.user?.id && previous.user.id !== state.user.id;
  if (signedOut || switched) useFavouritesStore.getState().reset();
});
