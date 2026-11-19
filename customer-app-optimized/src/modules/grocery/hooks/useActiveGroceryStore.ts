import { useQuery } from '@tanstack/react-query';
import { repositories } from '@/shared/repositories';
import { useAppStore } from '@/shared/stores/appStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import {
  canDeliverToCustomer,
  coordsKey,
  haversineKm,
  nearestEligibleStore,
  serverOutletDistanceKm,
  type RankedStore,
} from '@/shared/utils/geo';
import { usePreferredGroceryStore } from '@/modules/grocery/store/preferredStore';
import type { Location } from '@/shared/types/catalog';

/**
 * Resolves the single grocery store the customer is shopping from.
 *
 * USER LOCATION -> available grocery stores -> server distance (§7.3)
 *                -> nearest eligible store -> active store
 *
 * The store list comes from the existing `GET /grocery/stores` endpoint, which
 * the backend already limits to open stores. Client-side we additionally skip
 * pickup-only stores and any store without usable coordinates, then rank by
 * real great-circle distance rather than by API ordering. This mirrors the web
 * implementation so both clients select the same store.
 *
 * Re-runs automatically whenever the selected location changes, because the
 * query key is derived from the coordinates.
 */
export function useActiveGroceryStore() {
  const location = useAppStore((s) => s.location);
  const origin: Location = location ?? DEFAULT_LOCATION;

  const query = useQuery({
    queryKey: ['grocery', 'active-store', coordsKey(origin)],
    queryFn: () =>
      repositories.grocery.getStores({
        latitude: origin.latitude,
        longitude: origin.longitude,
        per_page: 50,
      }),
    staleTime: 1000 * 60 * 5,
  });

  const stores = query.data?.data ?? [];
  const nearest: RankedStore | null = nearestEligibleStore(stores, origin);

  // "Switch store": an explicitly chosen store wins while it is still listed
  // (the backend only lists stores that can deliver to this address), open and
  // not pickup-only. Otherwise the nearest eligible store is used.
  const preferredId = usePreferredGroceryStore((s) => s.storeId);
  const preferred = preferredId !== null ? stores.find((s) => s.id === preferredId) : undefined;
  const preferredDistance = preferred ? (serverOutletDistanceKm(preferred) ?? haversineKm(origin, preferred)) : null;
  const ranked: RankedStore | null =
    preferred && preferred.is_open && canDeliverToCustomer(preferred) && preferredDistance !== null
      ? { store: preferred, distanceKm: preferredDistance }
      : nearest;
  const eligibleCount = stores.filter((s) => s.is_open && canDeliverToCustomer(s)).length;

  return {
    ...query,
    /** Coordinates the store was resolved for (falls back to the app default). */
    origin,
    /**
     * Grocery serviceability of those coordinates, straight from the backend.
     * `null` while the first request is still in flight; when it reports the
     * location as unserviceable the store list is empty for real, so callers
     * render the unavailable-location state instead of a "no stores" list.
     */
    serviceability: query.data?.serviceability ?? null,
    ranked,
    /** The one active grocery store, or null while loading / none available. */
    activeStore: ranked?.store ?? null,
    activeStoreId: ranked?.store.id ?? null,
    distanceKm: ranked?.distanceKm ?? null,
    /** True when the active store is the customer's own pick, not the nearest. */
    isPreferredStore: ranked !== null && ranked.store.id !== nearest?.store.id,
    /** Stores the customer could switch to at this address (incl. the active one). */
    eligibleStoreCount: eligibleCount,
  };
}
