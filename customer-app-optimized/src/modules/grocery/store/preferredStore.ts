import AsyncStorage from '@react-native-async-storage/async-storage';
import { create } from 'zustand';
import { createJSONStorage, persist } from 'zustand/middleware';

interface PreferredGroceryStoreState {
  /**
   * The grocery store the customer explicitly chose with "Switch store", or
   * null to shop from the nearest eligible store. It is only a preference:
   * `useActiveGroceryStore` honours it while the store is still open and
   * deliverable for the current address, and silently falls back to the
   * nearest store otherwise (e.g. after moving to another city).
   */
  storeId: number | null;
  setStoreId: (storeId: number | null) => void;
}

export const usePreferredGroceryStore = create<PreferredGroceryStoreState>()(
  persist(
    (set) => ({
      storeId: null,
      setStoreId: (storeId) => set({ storeId }),
    }),
    {
      name: 'sb-grocery-preferred-store',
      storage: createJSONStorage(() => AsyncStorage),
      partialize: (state) => ({ storeId: state.storeId }),
    }
  )
);
