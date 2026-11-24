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
  /**
   * Bookmarks made while signed out, still to be uploaded to the account on
   * the next sign-in. Only these are ever uploaded: anything else in
   * `restaurantIds` already came from (or was saved to) the server.
   */
  pendingGuestIds: number[];
  /** Account the list belongs to (null for a guest's list). */
  ownerId: number | null;
  /**
   * Restaurants bookmarked or un-bookmarked on this device this session. A
   * listing payload fetched before the tap must not undo it, so the feed's
   * `is_favourite` is ignored for these (not persisted).
   */
  touchedIds: number[];
  /** Toggles a restaurant and returns whether it is now saved. */
  toggleRestaurant: (id: number) => boolean;
  /** Reflect the server's verdict for one restaurant (the detail payload). */
  setRestaurant: (id: number, saved: boolean) => void;
  /** Load the account's saved list, adding only the bookmarks made here as a guest. */
  syncFromServer: () => Promise<void>;
  /**
   * Reconcile one restaurant with a signed-in listing row's `is_favourite`
   * (the feed cards). Skipped for a guest, for restaurants changed on this
   * device this session and for guest bookmarks not uploaded yet.
   */
  reconcileFromFeed: (id: number, saved: boolean) => void;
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
      touchedIds: [],
      toggleRestaurant: (id) => {
        const current = get().restaurantIds;
        const saved = current.includes(id);
        set({
          restaurantIds: saved ? without(current, id) : [id, ...current],
          touchedIds: [id, ...without(get().touchedIds, id)],
        });

        if (!isSignedIn()) {
          const pending = without(get().pendingGuestIds, id);
          set({ pendingGuestIds: saved ? pending : [id, ...pending] });
        } else {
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
        set({ restaurantIds: saved ? [id, ...current] : without(current, id) });
      },
      syncFromServer: async () => {
        if (!isSignedIn()) return;
        const userId = currentUserId();
        // A list left behind by another account is never merged into this one.
        if (get().ownerId !== null && get().ownerId !== userId) get().reset();
        const serverIds = await favouritesService.restaurantIds();
        // The account's list is authoritative; only bookmarks made as a guest
        // are added to it (an un-save on another device stays un-saved).
        const guestOnly = get().pendingGuestIds.filter((id) => !serverIds.includes(id));
        await Promise.allSettled(guestOnly.map((id) => favouritesService.addRestaurant(id)));
        set({ restaurantIds: [...guestOnly, ...serverIds], pendingGuestIds: [], ownerId: userId });
      },
      reconcileFromFeed: (id, saved) => {
        if (!isSignedIn()) return;
        const state = get();
        if (state.touchedIds.includes(id)) return;
        if (!saved && state.pendingGuestIds.includes(id)) return;
        state.setRestaurant(id, saved);
      },
      reset: () => set({ restaurantIds: [], pendingGuestIds: [], ownerId: null, touchedIds: [] }),
    }),
    {
      name: 'vooket.favourite-restaurants',
      partialize: (state) => ({ restaurantIds: state.restaurantIds, pendingGuestIds: state.pendingGuestIds, ownerId: state.ownerId }),
    }
  )
);

export function useIsFavouriteRestaurant(id: number): boolean {
  return useFavouritesStore((s) => s.restaurantIds.includes(id));
}

// Bookmarks belong to one account: forget them on sign-out (including a 401
// that signs the customer out) and when a different account signs in, so the
// next person on this device neither sees nor inherits them. On sign-in (and
// on start-up with a restored session) the account's saved list is loaded, so
// listing cards show the right bookmark on a new device and bookmarks made as
// a guest are uploaded straight away instead of when "Saved" is opened.
useAuthStore.subscribe((state, previous) => {
  const signedOut = previous.isAuthenticated && !state.isAuthenticated;
  const switched = !!previous.user?.id && !!state.user?.id && previous.user.id !== state.user.id;
  if (signedOut || switched) useFavouritesStore.getState().reset();
  const signedIn = state.isAuthenticated && (!previous.isAuthenticated || switched);
  if (signedIn) useFavouritesStore.getState().syncFromServer().catch(() => undefined);
});

// This store lives in the lazily loaded food screens, so the session is often
// restored before this module runs and the subscription above never sees the
// sign-in. Sync once here for a session that is already signed in.
if (useAuthStore.getState().isAuthenticated) {
  useFavouritesStore.getState().syncFromServer().catch(() => undefined);
}
