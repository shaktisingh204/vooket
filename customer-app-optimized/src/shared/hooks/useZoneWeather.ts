import { useQuery } from '@tanstack/react-query';
import { repositories } from '@/shared/repositories';
import { useAppStore } from '@/shared/stores/appStore';
import { DEFAULT_LOCATION } from '@/shared/utils/location';
import { coordsKey } from '@/shared/utils/geo';
import type { ZoneWeather } from '@/shared/types/models';

/**
 * Weather mode of the zone at the customer's delivery location (Admin sets it
 * per zone). Drives the home weather banner and the grocery ETA buffer. A
 * failed request is treated as normal weather — never a blocking error.
 */
export function useZoneWeather() {
  const location = useAppStore((s) => s.location) ?? DEFAULT_LOCATION;

  return useQuery<ZoneWeather | null>({
    queryKey: ['zone-weather', coordsKey(location)],
    queryFn: () =>
      repositories.weather
        .getAt({ latitude: location.latitude, longitude: location.longitude })
        .catch(() => null),
    staleTime: 2 * 60 * 1000,
    refetchInterval: 5 * 60 * 1000,
    refetchOnWindowFocus: false,
  });
}
