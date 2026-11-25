import { useMemo } from 'react';
import { StyleSheet, View } from 'react-native';
import MapView, { Circle, Marker, Polygon } from 'react-native-maps';
import Svg, { Circle as SvgCircle, Path, Polygon as SvgPolygon, Rect } from 'react-native-svg';
import { nativeMapsAvailable } from '@/shared/utils/nativeMaps';
import type { ServedZone, ZonePoint } from '@/shared/repositories/serviceAreas';
import { UNSERVED_COLORS } from './palette';
import { boundsFor, project, regionFor, validPoint, zoneOutline } from './zoneGeometry';
import { themedStyles } from '@/shared/theme/adapt';
import { mapThemeProps } from '@/shared/theme/mapStyle';

interface ServedZonesMapProps {
  zones: ServedZone[];
  pin: ZonePoint | null;
  height?: number;
}

/**
 * Served zones in green with the customer's pin, on the native map when this
 * build has one, else a schematic SVG drawing of the same geometry.
 */
export function ServedZonesMap({ zones, pin, height = 210 }: ServedZonesMapProps) {
  const bounds = useMemo(() => boundsFor(zones, pin), [zones, pin]);

  if (!nativeMapsAvailable()) {
    return <SchematicMap zones={zones} pin={pin} height={height} />;
  }

  return (
    <View style={[styles.frame, { height }]} testID="served-zones-map">
      <MapView
        {...mapThemeProps()}
        style={StyleSheet.absoluteFill}
        initialRegion={regionFor(bounds)}
        pitchEnabled={false}
        rotateEnabled={false}
        toolbarEnabled={false}
      >
        {zones.map((zone) =>
          zone.polygon.length >= 3 ? (
            <Polygon
              key={zone.id}
              coordinates={zone.polygon}
              strokeColor={UNSERVED_COLORS.served}
              fillColor={UNSERVED_COLORS.servedFill}
              strokeWidth={2}
            />
          ) : zone.center && zone.radius_km ? (
            <Circle
              key={zone.id}
              center={zone.center}
              radius={zone.radius_km * 1000}
              strokeColor={UNSERVED_COLORS.served}
              fillColor={UNSERVED_COLORS.servedFill}
              strokeWidth={2}
            />
          ) : null,
        )}
        {validPoint(pin) ? <Marker coordinate={pin} pinColor={UNSERVED_COLORS.pink} title="Your area" /> : null}
      </MapView>
    </View>
  );
}

/** Map-less fallback: zones and pin projected into an SVG box. */
function SchematicMap({ zones, pin, height }: { zones: ServedZone[]; pin: ZonePoint | null; height: number }) {
  const width = 320;
  const bounds = boundsFor(zones, pin);
  const pinXY = validPoint(pin) ? project(pin, bounds, width, height) : null;

  return (
    <View style={[styles.frame, { height }]} testID="served-zones-schematic">
      <Svg width="100%" height={height} viewBox={`0 0 ${width} ${height}`} preserveAspectRatio="xMidYMid meet">
        <Rect x={0} y={0} width={width} height={height} fill="#F4F4F5" />
        {zones.map((zone) => {
          const points = zoneOutline(zone).map((p) => project(p, bounds, width, height));
          if (points.length < 3) return null;
          return (
            <SvgPolygon
              key={zone.id}
              points={points.map((p) => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' ')}
              fill={UNSERVED_COLORS.servedFill}
              stroke={UNSERVED_COLORS.served}
              strokeWidth={1.5}
            />
          );
        })}
        {pinXY ? (
          <>
            <Path
              d={`M${pinXY.x} ${pinXY.y} c-6 -8 -10 -12 -10 -18 a10 10 0 1 1 20 0 c0 6 -4 10 -10 18z`}
              fill={UNSERVED_COLORS.pink}
              stroke="#fff"
              strokeWidth={1.5}
            />
            <SvgCircle cx={pinXY.x} cy={pinXY.y - 18} r={3.5} fill="#fff" />
          </>
        ) : null}
      </Svg>
    </View>
  );
}

const styles = themedStyles({
  frame: {
    width: '100%',
    overflow: 'hidden',
    borderRadius: 16,
    backgroundColor: '#F4F4F5',
  },
});
