import { useEffect, useRef } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useAppStore } from '@/shared/stores/appStore';
import { currentLocation } from '@/shared/utils/location';

const BOOTSTRAP_KEY = 'vooket.location.bootstrapped';

/**
 * On first launch, ask the device for its GPS fix once and seed appStore with
 * it, so the home screen doesn't fall back to the Soro default. Gated behind
 * an AsyncStorage flag so a user who later cleared their saved address isn't
 * re-prompted on every launch, and skipped entirely when a saved address is
 * already backing the current location.
 *
 * On denial / timeout / services-off the location stays null and the regular
 * LocationSelector flow picks up where it always did.
 */
export function useBootstrapLocation(enabled: boolean): void {
  const didRun = useRef(false);

  useEffect(() => {
    if (!enabled || didRun.current) return;
    didRun.current = true;

    const run = async () => {
      try {
        const alreadyDone = await AsyncStorage.getItem(BOOTSTRAP_KEY);
        if (alreadyDone === '1') return;

        const state = useAppStore.getState();
        // A saved address wins — don't overwrite a persisted choice.
        if (state.location !== null && state.locationAddressId !== null) return;

        const res = await currentLocation();
        if (res.ok && res.location) {
          useAppStore.getState().setLocation(res.location, null);
        }
      } catch {
        // Permission denied / timeout / location services off — leave appStore
        // untouched; the explicit LocationSelector will take over as before.
      } finally {
        try {
          await AsyncStorage.setItem(BOOTSTRAP_KEY, '1');
        } catch {
          // If AsyncStorage itself is broken we'll just re-prompt next launch.
        }
      }
    };

    void run();
  }, [enabled]);
}
