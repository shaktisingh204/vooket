import { useEffect, useRef, useState } from 'react';
import { Loader2, MapPin } from 'lucide-react';
import { loadGoogleMaps } from '@/lib/googleMaps';
import type { AreaRequest } from '@/repositories/areaRequests';

interface AreaRequestsMapProps {
  publicKey: string | null;
  areas: AreaRequest[];
  selectedKey?: string | null;
  onSelect?: (area: AreaRequest) => void;
}

/** Odisha, where Vooket launched: the map's view before any vote arrives. */
const DEFAULT_CENTER = { lat: 20.5, lng: 84.6 };

/**
 * Requested areas as circles sized by their vote count (Vooket pink), so the
 * hottest unserved areas stand out. Clicking a circle selects that row.
 */
export function AreaRequestsMap({ publicKey, areas, selectedKey, onSelect }: AreaRequestsMapProps) {
  const containerRef = useRef<HTMLDivElement>(null);
  const mapRef = useRef<google.maps.Map | null>(null);
  const circlesRef = useRef<google.maps.Circle[]>([]);
  const onSelectRef = useRef(onSelect);
  const [ready, setReady] = useState(false);
  const [error, setError] = useState<string | null>(null);

  onSelectRef.current = onSelect;

  useEffect(() => {
    let cancelled = false;
    if (!publicKey) return;
    loadGoogleMaps(publicKey)
      .then(() => {
        if (cancelled || !containerRef.current || mapRef.current) return;
        mapRef.current = new window.google.maps.Map(containerRef.current, {
          center: DEFAULT_CENTER,
          zoom: 6,
          mapTypeControl: false,
          streetViewControl: false,
          fullscreenControl: true,
        });
        setReady(true);
      })
      .catch(() => {
        if (!cancelled) setError('Could not load Google Maps. Check the browser key and network.');
      });
    return () => {
      cancelled = true;
    };
  }, [publicKey]);

  useEffect(() => {
    const map = mapRef.current;
    if (!ready || !map) return;

    circlesRef.current.forEach((c) => c.setMap(null));
    circlesRef.current = [];

    const located = areas.filter((a) => Number.isFinite(a.latitude) && Number.isFinite(a.longitude) && (a.latitude !== 0 || a.longitude !== 0));
    if (located.length === 0) return;

    const max = Math.max(...located.map((a) => a.votes), 1);
    const bounds = new window.google.maps.LatLngBounds();

    for (const area of located) {
      const selected = area.area_key === selectedKey;
      const circle = new window.google.maps.Circle({
        map,
        center: { lat: area.latitude, lng: area.longitude },
        // 1.5 km for a single vote up to 8 km for the most-voted area.
        radius: 1500 + 6500 * Math.sqrt(area.votes / max),
        strokeColor: '#db2777',
        strokeOpacity: selected ? 1 : 0.8,
        strokeWeight: selected ? 3 : 1.5,
        fillColor: '#ec4899',
        fillOpacity: selected ? 0.45 : 0.25,
        clickable: true,
      });
      circle.addListener('click', () => onSelectRef.current?.(area));
      circlesRef.current.push(circle);
      bounds.extend({ lat: area.latitude, lng: area.longitude });
    }

    if (located.length === 1) {
      map.setCenter({ lat: located[0].latitude, lng: located[0].longitude });
      map.setZoom(11);
    } else {
      map.fitBounds(bounds, 48);
    }
  }, [areas, ready, selectedKey]);

  if (!publicKey) {
    return (
      <div className="flex h-72 flex-col items-center justify-center gap-2 rounded-2xl border border-dashed border-ink-200 text-sm text-neutral-500">
        <MapPin className="h-5 w-5" />
        Google Maps browser key not configured; the map is unavailable.
      </div>
    );
  }

  return (
    <div className="relative h-72 overflow-hidden rounded-2xl border border-ink-100">
      <div ref={containerRef} className="h-full w-full" data-testid="area-requests-map" />
      {!ready && !error && (
        <div className="absolute inset-0 flex items-center justify-center bg-white/70">
          <Loader2 className="h-5 w-5 animate-spin text-neutral-400" />
        </div>
      )}
      {error && <div className="absolute inset-0 flex items-center justify-center bg-white/90 p-4 text-center text-sm text-red-600">{error}</div>}
    </div>
  );
}
