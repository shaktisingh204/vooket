/**
 * Whether a restaurant / grocery store can take an instant order right now:
 * the vendor's manual open toggle (`is_open`) AND the backend's schedule check
 * (`is_open_now`, from the weekly hours set via PUT /vendor/hours — the same
 * rule the cart and checkout enforce). Older payloads without `is_open_now`
 * fall back to the manual toggle alone.
 */
export function isOutletOpenNow(outlet: { is_open?: boolean | null; is_open_now?: boolean | null } | null | undefined): boolean {
  if (!outlet) return false;
  return outlet.is_open !== false && outlet.is_open_now !== false;
}
