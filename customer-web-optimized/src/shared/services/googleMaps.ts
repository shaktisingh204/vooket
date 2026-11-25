import { getColorScheme, subscribeColorScheme } from '@/shared/theme/appearance';
import { setOptions, importLibrary } from '@googlemaps/js-api-loader';

let pending: Promise<void> | null = null;
let activeKey: string | null = null;

/**
 * Loads the Google Maps JS API once per browser key and caches the promise so
 * multiple components (rides map, location pickers) share a single bootstrap.
 * On failure the cache is dropped so a later retry can succeed.
 */
export function loadGoogleMaps(apiKey: string): Promise<void> {
  if (pending && activeKey === apiKey) return pending;

  activeKey = apiKey;
  setOptions({ key: apiKey, v: 'weekly', libraries: ['maps', 'marker', 'geometry'] });

  pending = (async () => {
    await importLibrary('maps');
    await importLibrary('marker');
    await importLibrary('geometry');
  })();

  pending.catch(() => {
    if (activeKey === apiKey) pending = null;
  });

  return pending;
}
/* ------------------------------------------------------------------------ */
/* Day / night map styling                                                  */
/* ------------------------------------------------------------------------ */

/** Google's "Night" map style, tuned to the app's dark canvas. */
export const DARK_MAP_STYLE: google.maps.MapTypeStyle[] = [
  { elementType: 'geometry', stylers: [{ color: '#1d2027' }] },
  { elementType: 'labels.icon', stylers: [{ visibility: 'off' }] },
  { elementType: 'labels.text.fill', stylers: [{ color: '#9aa0aa' }] },
  { elementType: 'labels.text.stroke', stylers: [{ color: '#14161b' }] },
  { featureType: 'administrative', elementType: 'geometry', stylers: [{ color: '#3a3f48' }] },
  { featureType: 'administrative.locality', elementType: 'labels.text.fill', stylers: [{ color: '#c4c8cf' }] },
  { featureType: 'poi', elementType: 'labels.text.fill', stylers: [{ color: '#8b919b' }] },
  { featureType: 'poi.park', elementType: 'geometry', stylers: [{ color: '#17301f' }] },
  { featureType: 'poi.park', elementType: 'labels.text.fill', stylers: [{ color: '#6fae85' }] },
  { featureType: 'road', elementType: 'geometry', stylers: [{ color: '#2c3038' }] },
  { featureType: 'road', elementType: 'geometry.stroke', stylers: [{ color: '#1a1d23' }] },
  { featureType: 'road', elementType: 'labels.text.fill', stylers: [{ color: '#a4a9b2' }] },
  { featureType: 'road.highway', elementType: 'geometry', stylers: [{ color: '#40454f' }] },
  { featureType: 'road.highway', elementType: 'geometry.stroke', stylers: [{ color: '#1f2228' }] },
  { featureType: 'road.highway', elementType: 'labels.text.fill', stylers: [{ color: '#d0d3d9' }] },
  { featureType: 'transit', elementType: 'geometry', stylers: [{ color: '#262a31' }] },
  { featureType: 'transit.station', elementType: 'labels.text.fill', stylers: [{ color: '#9aa0aa' }] },
  { featureType: 'water', elementType: 'geometry', stylers: [{ color: '#0e1a2b' }] },
  { featureType: 'water', elementType: 'labels.text.fill', stylers: [{ color: '#5d7392' }] },
  { featureType: 'water', elementType: 'labels.text.stroke', stylers: [{ color: '#0e1a2b' }] },
];

/** Map options for the current appearance (spread into `new Map(el, {...})`). */
export function mapAppearanceOptions(): Pick<google.maps.MapOptions, 'styles' | 'backgroundColor'> {
  return getColorScheme() === 'dark' ? { styles: DARK_MAP_STYLE, backgroundColor: '#1d2027' } : { styles: null };
}

/**
 * Keep a live map in step with the appearance (the customer can flip Day /
 * Night while a tracking map is open). Returns the unsubscribe function.
 */
export function bindMapAppearance(map: google.maps.Map): () => void {
  const unsubscribe = subscribeColorScheme(() => {
    // Self-cleaning: once the map's element has left the page, stop listening.
    if (!map.getDiv().isConnected) {
      unsubscribe();
      return;
    }
    const { styles } = mapAppearanceOptions();
    map.setOptions({ styles });
  });
  return unsubscribe;
}
