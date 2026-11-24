/**
 * Tap vibration for the web app, the counterpart of the customer app's
 * expo-haptics taps (Menu, Veg, Filters, profile). Uses the Vibration API
 * where the browser has it (Android Chrome); iOS Safari and desktop browsers
 * have no `navigator.vibrate`, so this is a silent no-op there.
 */
export const TAP_VIBRATION_MS = 10;

export function tapHaptic(): void {
  try {
    if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
      navigator.vibrate(TAP_VIBRATION_MS);
    }
  } catch {
    // Some browsers throw when vibration is blocked (e.g. before a user gesture).
  }
}

/** Wraps a handler so it vibrates first, then runs. */
export function withHaptic<A extends unknown[], R>(fn: (...args: A) => R): (...args: A) => R {
  return (...args: A) => {
    tapHaptic();
    return fn(...args);
  };
}
