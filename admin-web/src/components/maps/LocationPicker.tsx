import { useCallback, useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Crosshair, Loader2, MapPin, Search } from 'lucide-react';
import { loadGoogleMaps } from '@/lib/googleMaps';
import { mapsApi } from '@/repositories/admin';
import { geocodeApi } from '@/repositories/adminTools';
import type { GeocodePlace } from '@/repositories/adminTools';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';

interface LocationPickerProps {
  latitude: string;
  longitude: string;
  onChange: (point: { latitude: string; longitude: string }) => void;
  /** Called with the resolved street address when the admin chooses to use it. */
  onAddress?: (address: string) => void;
  required?: boolean;
  className?: string;
}

const FALLBACK_CENTER = { lat: 26.9124, lng: 75.7873 };

function parse(value: string): number | null {
  if (value.trim() === '') return null;
  const n = Number(value);
  return Number.isFinite(n) ? n : null;
}

const fixed = (n: number) => n.toFixed(6);

/**
 * Pin an outlet's location on a Google map: search an address, click the map
 * or drag the pin. Latitude / longitude stay editable as plain inputs so the
 * form still works when no browser Maps key is configured.
 */
export function LocationPicker({ latitude, longitude, onChange, onAddress, required, className }: LocationPickerProps) {
  const containerRef = useRef<HTMLDivElement>(null);
  const mapRef = useRef<google.maps.Map | null>(null);
  const markerRef = useRef<google.maps.Marker | null>(null);
  const onChangeRef = useRef(onChange);
  onChangeRef.current = onChange;

  const [mapError, setMapError] = useState<string | null>(null);
  const [ready, setReady] = useState(false);
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<GeocodePlace[]>([]);
  const [searching, setSearching] = useState(false);
  const [suggested, setSuggested] = useState<string | null>(null);

  const { data: mapsConfig, isLoading: configLoading } = useQuery({
    queryKey: ['maps-config'],
    queryFn: () => mapsApi.config(),
    staleTime: 5 * 60 * 1000,
  });
  const publicKey = mapsConfig?.public_key ?? null;

  const lat = parse(latitude);
  const lng = parse(longitude);

  const resolveAddress = useCallback(
    (point: { lat: number; lng: number }) => {
      if (!onAddress) return;
      geocodeApi
        .reverse(point.lat, point.lng)
        .then((place) => setSuggested(place.formatted_address ?? place.address ?? null))
        .catch(() => setSuggested(null));
    },
    [onAddress]
  );

  const place = useCallback(
    (point: { lat: number; lng: number }, pan = false) => {
      onChangeRef.current({ latitude: fixed(point.lat), longitude: fixed(point.lng) });
      if (pan && mapRef.current) {
        mapRef.current.panTo(point);
        mapRef.current.setZoom(Math.max(mapRef.current.getZoom() ?? 15, 16));
      }
      resolveAddress(point);
    },
    [resolveAddress]
  );

  useEffect(() => {
    if (configLoading) return;
    if (!publicKey) {
      setMapError('Map preview needs the Google Maps browser key (Integrations → Maps). You can still type coordinates.');
      return;
    }
    let cancelled = false;
    loadGoogleMaps(publicKey)
      .then(() => {
        if (cancelled || !containerRef.current || mapRef.current) return;
        const start = lat !== null && lng !== null ? { lat, lng } : mapsConfig?.default_center
          ? { lat: mapsConfig.default_center.latitude, lng: mapsConfig.default_center.longitude }
          : FALLBACK_CENTER;
        const map = new window.google.maps.Map(containerRef.current, {
          center: start,
          zoom: lat !== null ? 16 : (mapsConfig?.default_zoom ?? 12),
          mapTypeControl: false,
          streetViewControl: false,
          fullscreenControl: true,
          clickableIcons: false,
        });
        const marker = new window.google.maps.Marker({
          map,
          position: lat !== null && lng !== null ? { lat, lng } : undefined,
          draggable: true,
          title: 'Outlet location',
        });
        marker.addListener('dragend', () => {
          const p = marker.getPosition();
          if (p) place({ lat: p.lat(), lng: p.lng() });
        });
        map.addListener('click', (e: google.maps.MapMouseEvent) => {
          if (!e.latLng) return;
          marker.setPosition(e.latLng);
          place({ lat: e.latLng.lat(), lng: e.latLng.lng() });
        });
        mapRef.current = map;
        markerRef.current = marker;
        setReady(true);
      })
      .catch(() => {
        if (!cancelled) setMapError('Could not load Google Maps. Check the browser key and network.');
      });
    return () => {
      cancelled = true;
    };
    // Initialise once per key; later coordinate edits sync through the effect below.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [publicKey, configLoading]);

  useEffect(
    () => () => {
      markerRef.current?.setMap(null);
      markerRef.current = null;
      mapRef.current = null;
    },
    []
  );

  // Typed coordinates move the pin.
  useEffect(() => {
    if (!ready || !markerRef.current || lat === null || lng === null) return;
    const current = markerRef.current.getPosition();
    if (current && Math.abs(current.lat() - lat) < 1e-7 && Math.abs(current.lng() - lng) < 1e-7) return;
    markerRef.current.setPosition({ lat, lng });
    mapRef.current?.panTo({ lat, lng });
  }, [ready, lat, lng]);

  const runSearch = async () => {
    const q = query.trim();
    if (q.length < 3) return;
    setSearching(true);
    try {
      const res = await geocodeApi.search(q);
      setResults((res?.results ?? []).slice(0, 6));
    } catch {
      setResults([]);
    } finally {
      setSearching(false);
    }
  };

  const choose = async (result: GeocodePlace) => {
    setResults([]);
    let resolved = result;
    if ((resolved.latitude === null || resolved.longitude === null) && resolved.place_id) {
      try {
        resolved = await geocodeApi.details(resolved.place_id);
      } catch {
        return;
      }
    }
    if (resolved.latitude === null || resolved.longitude === null) return;
    const point = { lat: resolved.latitude, lng: resolved.longitude };
    markerRef.current?.setPosition(point);
    onChangeRef.current({ latitude: fixed(point.lat), longitude: fixed(point.lng) });
    mapRef.current?.panTo(point);
    mapRef.current?.setZoom(17);
    const address = resolved.formatted_address ?? resolved.address ?? result.formatted_address ?? null;
    setSuggested(address);
  };

  const useMyLocation = () => {
    if (!navigator.geolocation) return;
    navigator.geolocation.getCurrentPosition((pos) => {
      const point = { lat: pos.coords.latitude, lng: pos.coords.longitude };
      markerRef.current?.setPosition(point);
      place(point, true);
    });
  };

  return (
    <div className={className}>
      <div className="relative mb-2 flex gap-2">
        <div className="relative flex-1">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault();
                void runSearch();
              }
            }}
            placeholder="Search an address or landmark…"
            className="pl-9"
            aria-label="Search location"
          />
          {results.length > 0 && (
            <ul className="absolute left-0 right-0 top-11 z-10 max-h-60 overflow-y-auto rounded-lg border border-ink-200 bg-white py-1 shadow-lg">
              {results.map((r, i) => (
                <li key={r.place_id ?? i}>
                  <button
                    type="button"
                    className="block w-full px-3 py-2 text-left text-sm hover:bg-ink-50"
                    onClick={() => void choose(r)}
                  >
                    <span className="block font-medium text-neutral-900">{r.main ?? r.formatted_address}</span>
                    {r.secondary && <span className="block text-xs text-neutral-500">{r.secondary}</span>}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
        <Button type="button" variant="outline" size="sm" className="h-10" onClick={() => void runSearch()} disabled={searching}>
          {searching ? <Loader2 className="h-4 w-4 animate-spin" /> : 'Find'}
        </Button>
        <Button type="button" variant="ghost" size="sm" className="h-10" onClick={useMyLocation} title="Use my current location" aria-label="Use my current location">
          <Crosshair className="h-4 w-4" />
        </Button>
      </div>

      {mapError ? (
        <p className="mb-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">{mapError}</p>
      ) : (
        <div className="relative mb-2 h-64 overflow-hidden rounded-xl border border-ink-200 bg-ink-50">
          <div ref={containerRef} className="h-full w-full" />
          {!ready && (
            <div className="absolute inset-0 flex items-center justify-center text-sm text-neutral-400">
              <Loader2 className="mr-2 h-4 w-4 animate-spin" /> Loading map…
            </div>
          )}
        </div>
      )}

      {onAddress && suggested && (
        <div className="mb-2 flex items-start justify-between gap-2 rounded-lg bg-brand-50 px-3 py-2 text-xs text-neutral-700">
          <span className="flex items-start gap-1.5">
            <MapPin className="mt-0.5 h-3.5 w-3.5 shrink-0 text-brand-600" />
            {suggested}
          </span>
          <button
            type="button"
            className="shrink-0 font-semibold text-brand-700 hover:underline"
            onClick={() => {
              onAddress(suggested);
              setSuggested(null);
            }}
          >
            Use address
          </button>
        </div>
      )}

      <div className="grid grid-cols-2 gap-3">
        <label className="block">
          <span className="mb-1.5 block text-sm font-medium text-neutral-700">Latitude{required && <span className="ml-0.5 text-red-500">*</span>}</span>
          <Input
            type="number"
            step="any"
            min={-90}
            max={90}
            required={required}
            value={latitude}
            onChange={(e) => onChange({ latitude: e.target.value, longitude })}
          />
        </label>
        <label className="block">
          <span className="mb-1.5 block text-sm font-medium text-neutral-700">Longitude{required && <span className="ml-0.5 text-red-500">*</span>}</span>
          <Input
            type="number"
            step="any"
            min={-180}
            max={180}
            required={required}
            value={longitude}
            onChange={(e) => onChange({ latitude, longitude: e.target.value })}
          />
        </label>
      </div>
      <p className="mt-1.5 text-xs text-neutral-400">Click the map or drag the pin to set the exact pickup point.</p>
    </div>
  );
}
