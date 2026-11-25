/**
 * Dark map styling.
 *
 * Maps use `PROVIDER_DEFAULT`: Google Maps on Android (styled through
 * `customMapStyle`) and Apple Maps on iOS (which has no JSON styling but
 * follows `userInterfaceStyle`). `mapThemeProps()` returns both, so a MapView
 * just spreads it. In light mode it returns nothing and the map is unchanged.
 */
import { getColorScheme, type ColorScheme } from './appearance';

export interface MapStyler {
  featureType?: string;
  elementType?: string;
  stylers: Record<string, string | number>[];
}

/** Google's "Night" style, tuned to the app's dark canvas. */
export const DARK_MAP_STYLE: MapStyler[] = [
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

export function mapThemeProps(scheme: ColorScheme = getColorScheme()): {
  customMapStyle?: MapStyler[];
  userInterfaceStyle?: 'light' | 'dark';
} {
  if (scheme !== 'dark') return {};
  return { customMapStyle: DARK_MAP_STYLE, userInterfaceStyle: 'dark' };
}
