import { useEffect, useRef, useState } from 'react';
import { bindMapAppearance, loadGoogleMaps, mapAppearanceOptions } from '@/shared/services/googleMaps';
import { ODISHA_CENTER, type ServedZone, type ZonePoint } from '@/shared/services/serviceAreas';

const SERVED = '#22c55e';
const PINK = '#e1157c';

function validPoint(p: ZonePoint | null | undefined): p is ZonePoint {
  return !!p && Number.isFinite(p.latitude) && Number.isFinite(p.longitude) && !(p.latitude === 0 && p.longitude === 0);
}

function circlePoints(center: ZonePoint, radiusKm: number, steps = 24): ZonePoint[] {
  const latR = radiusKm / 111.32;
  const lngR = radiusKm / (111.32 * Math.max(0.2, Math.cos((center.latitude * Math.PI) / 180)));
  return Array.from({ length: steps }, (_, i) => {
    const a = (2 * Math.PI * i) / steps;
    return { latitude: center.latitude + latR * Math.sin(a), longitude: center.longitude + lngR * Math.cos(a) };
  });
}

function outline(zone: ServedZone): ZonePoint[] {
  if (zone.polygon.length >= 3) return zone.polygon;
  if (zone.center && (zone.radius_km ?? 0) > 0) return circlePoints(zone.center, zone.radius_km as number);
  return [];
}

function pinIcon(): string {
  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="34" height="42" viewBox="0 0 36 44"><path fill="${PINK}" stroke="#ffffff" stroke-width="1.5" d="M18 1C9.7 1 3 7.7 3 16c0 11.2 15 27 15 27s15-15.8 15-27C33 7.7 26.3 1 18 1z"/><circle cx="18" cy="16" r="5" fill="#ffffff"/></svg>`,
  )}`;
}

/**
 * Served zones (green polygons / radius circles) with the customer's pin on
 * Google Maps; a schematic SVG of the same geometry when no browser key is
 * configured or the map fails to load.
 */
export function ServedZonesMap({ apiKey, zones, pin }: { apiKey: string | null; zones: ServedZone[]; pin: ZonePoint | null }) {
  const containerRef = useRef<HTMLDivElement>(null);
  const mapRef = useRef<google.maps.Map | null>(null);
  const overlaysRef = useRef<Array<google.maps.Polygon | google.maps.Circle | google.maps.Marker>>([]);
  const [ready, setReady] = useState(false);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (!apiKey) return;
    let cancelled = false;
    loadGoogleMaps(apiKey)
      .then(() => {
        if (cancelled || !containerRef.current || mapRef.current) return;
        mapRef.current = new google.maps.Map(containerRef.current, {
          ...mapAppearanceOptions(),
          center: ODISHA_CENTER,
          zoom: 6,
          disableDefaultUI: true,
          zoomControl: true,
          gestureHandling: 'cooperative',
        });
        bindMapAppearance(mapRef.current);
        setReady(true);
      })
      .catch(() => {
        if (!cancelled) setFailed(true);
      });
    return () => {
      cancelled = true;
    };
  }, [apiKey]);

  useEffect(() => {
    const map = mapRef.current;
    if (!ready || !map) return;
    overlaysRef.current.forEach((o) => o.setMap(null));
    overlaysRef.current = [];
    const bounds = new google.maps.LatLngBounds();
    let any = false;

    for (const zone of zones) {
      if (zone.polygon.length >= 3) {
        overlaysRef.current.push(
          new google.maps.Polygon({
            map,
            paths: zone.polygon.map((p) => ({ lat: p.latitude, lng: p.longitude })),
            strokeColor: SERVED,
            strokeWeight: 2,
            fillColor: SERVED,
            fillOpacity: 0.28,
            clickable: false,
          }),
        );
      } else if (zone.center && zone.radius_km) {
        overlaysRef.current.push(
          new google.maps.Circle({
            map,
            center: { lat: zone.center.latitude, lng: zone.center.longitude },
            radius: zone.radius_km * 1000,
            strokeColor: SERVED,
            strokeWeight: 2,
            fillColor: SERVED,
            fillOpacity: 0.28,
            clickable: false,
          }),
        );
      }
      outline(zone).forEach((p) => {
        bounds.extend({ lat: p.latitude, lng: p.longitude });
        any = true;
      });
    }

    if (validPoint(pin)) {
      overlaysRef.current.push(
        new google.maps.Marker({
          map,
          position: { lat: pin.latitude, lng: pin.longitude },
          title: 'Your area',
          icon: { url: pinIcon(), scaledSize: new google.maps.Size(34, 42), anchor: new google.maps.Point(17, 42) },
        }),
      );
      bounds.extend({ lat: pin.latitude, lng: pin.longitude });
      any = true;
    }

    if (any) map.fitBounds(bounds, 32);
  }, [ready, zones, pin]);

  if (!apiKey || failed) return <SchematicMap zones={zones} pin={pin} />;

  return (
    <div className="relative h-56 w-full overflow-hidden rounded-2xl bg-neutral-100 sm:h-72">
      <div ref={containerRef} className="h-full w-full" data-testid="served-zones-map" />
    </div>
  );
}

/** Map-less fallback: zones and pin projected into an SVG box. */
function SchematicMap({ zones, pin }: { zones: ServedZone[]; pin: ZonePoint | null }) {
  const width = 320;
  const height = 210;
  const points = zones.flatMap(outline).filter(validPoint);
  if (validPoint(pin)) points.push(pin);
  const lats = points.length ? points.map((p) => p.latitude) : [17.8, 22.6];
  const lngs = points.length ? points.map((p) => p.longitude) : [81.4, 87.5];
  const padLat = Math.max(0.05, (Math.max(...lats) - Math.min(...lats)) * 0.2);
  const padLng = Math.max(0.05, (Math.max(...lngs) - Math.min(...lngs)) * 0.2);
  const minLat = Math.min(...lats) - padLat;
  const maxLat = Math.max(...lats) + padLat;
  const minLng = Math.min(...lngs) - padLng;
  const maxLng = Math.max(...lngs) + padLng;
  const project = (p: ZonePoint) => ({
    x: ((p.longitude - minLng) / (maxLng - minLng)) * width,
    y: ((maxLat - p.latitude) / (maxLat - minLat)) * height,
  });
  const pinXY = validPoint(pin) ? project(pin) : null;

  return (
    <div className="w-full overflow-hidden rounded-2xl bg-neutral-100" data-testid="served-zones-schematic">
      <svg viewBox={`0 0 ${width} ${height}`} className="h-56 w-full sm:h-72" role="img" aria-label="Map of areas Vooket serves">
        {zones.map((zone) => {
          const pts = outline(zone).map(project);
          if (pts.length < 3) return null;
          return (
            <polygon
              key={zone.id}
              points={pts.map((p) => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' ')}
              fill="rgba(34,197,94,0.28)"
              stroke={SERVED}
              strokeWidth={1.5}
            />
          );
        })}
        {pinXY && (
          <g>
            <path
              d={`M${pinXY.x} ${pinXY.y} c-6 -8 -10 -12 -10 -18 a10 10 0 1 1 20 0 c0 6 -4 10 -10 18z`}
              fill={PINK}
              stroke="#fff"
              strokeWidth={1.5}
            />
            <circle cx={pinXY.x} cy={pinXY.y - 18} r={3.5} fill="#fff" />
          </g>
        )}
      </svg>
    </div>
  );
}
