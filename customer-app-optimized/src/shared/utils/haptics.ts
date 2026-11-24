import { Platform } from 'react-native';
import * as Haptics from 'expo-haptics';

/**
 * A light tap vibration for primary controls (Menu, Veg mode, Filters, the
 * profile avatar, add to cart). No-op on web, and a device without a haptic
 * engine never surfaces an error.
 */
export function tapHaptic(): void {
  if (Platform.OS === 'web') return;
  Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => undefined);
}

/** Wrap a press handler so it vibrates lightly before running. */
export function withHaptic<Args extends unknown[]>(handler?: (...args: Args) => void) {
  return (...args: Args) => {
    tapHaptic();
    handler?.(...args);
  };
}
