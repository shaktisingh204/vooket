import { useEffect, useRef, useState } from 'react';
import { bindMapAppearance, loadGoogleMaps, mapAppearanceOptions } from '@/shared/services/googleMaps';
import type { OrderTracking } from '@/shared/types/models';
import { cn } from '@/shared/utils/utils';
import { Loader2 } from 'lucide-react';

interface OrderTrackingMapProps {
  tracking: OrderTracking;
  apiKey: string;
  /** Order service, so the partner marker and route paint the right theme. */
  tone?: 'brand' | 'food' | 'grocery';
  className?: string;
}

const FALLBACK_CENTER = { lat: 21.284, lng: 86.692 };
// Service accent used for the partner marker and the route line, chosen dark
// enough to stay legible on the map surface.
const ACCENT_COLORS: Record<'brand' | 'food' | 'grocery', string> = {
  brand: '#2563eb',
  food: '#d42021',
  grocery: '#e0a008',
};

const GLYPHS: Record<'store' | 'home' | 'partner', string> = {
  store: '<path d="M4 9.5 5.5 5h13L20 9.5M5 9.5V19h14V9.5M4 9.5h16M10 19v-5h4v5"/>',
  home: '<path d="M4 11 12 4.5l8 6.5V19a1 1 0 0 1-1 1h-4.5v-5.5h-5V20H5a1 1 0 0 1-1-1z"/>',
  partner: '<circle cx="6.5" cy="16" r="3"/><circle cx="17.5" cy="16" r="3"/><path d="M6.5 16 10 9h5l2.5 7M10 9 8.5 6H7M15 9l1-3h2"/>',
};

/** Rounded marker badge with a restaurant / home / partner glyph (inline SVG, no assets). */
function badgeIcon(kind: 'store' | 'home' | 'partner', color: string): google.maps.Icon {
  const filled = kind === 'partner';
  const bg = filled ? color : '#ffffff';
  const fg = filled ? '#ffffff' : '#17140f';
  const svg =
    `<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 40 40">` +
    `<rect x="2" y="2" width="36" height="36" rx="12" fill="${bg}" stroke="${filled ? '#ffffff' : '#d6d3cc'}" stroke-width="2"/>` +
    `<g transform="translate(8 8)" fill="none" stroke="${fg}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">${GLYPHS[kind]}</g>` +
    `</svg>`;
  return {
    url: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(svg)}`,
    scaledSize: new google.maps.Size(36, 36),
    anchor: new google.maps.Point(18, 18),
  };
}

export function OrderTrackingMap({ tracking, apiKey, tone = 'brand', className }: OrderTrackingMapProps) {
  const accent = ACCENT_COLORS[tone];
  const containerRef = useRef<HTMLDivElement>(null);
  const mapRef = useRef<google.maps.Map | null>(null);
  const markersRef = useRef<google.maps.Marker[]>([]);
  const routeRef = useRef<google.maps.Polyline | null>(null);
  const [mapReady, setMapReady] = useState(false);
  const [mapError, setMapError] = useState(false);

  // Bootstrap the map once per apiKey.
  useEffect(() => {
    const el = containerRef.current;
    if (!el) return;
    let cancelled = false;

    loadGoogleMaps(apiKey)
      .then(() => {
        if (cancelled) return;
        const pickup = tracking.order?.pickup;
        const map = new google.maps.Map(el, {
          ...mapAppearanceOptions(),
          zoom: 14,
          center: pickup ? { lat: pickup.latitude, lng: pickup.longitude } : FALLBACK_CENTER,
          disableDefaultUI: true,
          zoomControl: true,
          clickableIcons: false,
        });
        bindMapAppearance(map);
        mapRef.current = map;
        setMapReady(true);
      })
      .catch(() => {
        if (!cancelled) setMapError(true);
      });

    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- mount once per apiKey
  }, [apiKey]);

  // Google Maps measures its container only when the map is created. The same
  // surface is shown first as a small card preview and then full-bleed in the
  // expanded layout, so observe the container and ask the existing instance to
  // re-measure whenever its box changes — the supported way to resize a live
  // map. No second map instance is ever created.
  useEffect(() => {
    const el = containerRef.current;
    const map = mapRef.current;
    if (!el || !map || !mapReady) return;
    let frame = 0;
    const observer = new ResizeObserver(() => {
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(() => {
        google.maps.event.trigger(map, 'resize');
      });
    });
    observer.observe(el);
    return () => {
      cancelAnimationFrame(frame);
      observer.disconnect();
    };
  }, [mapReady]);

  // Draw markers + route whenever the snapshot changes.
  useEffect(() => {
    const map = mapRef.current;
    if (!map || !mapReady) return;

    markersRef.current.forEach((m) => m.setMap(null));
    markersRef.current = [];
    routeRef.current?.setMap(null);
    routeRef.current = null;

    const pickup = tracking.order?.pickup;
    const dropoff = tracking.order?.dropoff;
    const location = tracking.location;
    const route = tracking.route?.polyline ?? null;

    const pickupPoint = pickup ? { lat: pickup.latitude, lng: pickup.longitude } : null;
    const dropoffPoint = dropoff ? { lat: dropoff.latitude, lng: dropoff.longitude } : null;
    const partnerPoint =
      location && location.lat !== null && location.lng !== null
        ? { lat: location.lat, lng: location.lng }
        : null;

    const bounds = new google.maps.LatLngBounds();
    const addMarker = (lat: number, lng: number, kind: 'store' | 'home' | 'partner', title: string) => {
      const marker = new google.maps.Marker({
        map,
        position: { lat, lng },
        icon: badgeIcon(kind, accent),
        title,
        zIndex: kind === 'partner' ? 3 : 1,
      });
      markersRef.current.push(marker);
      bounds.extend({ lat, lng });
    };

    if (pickupPoint) addMarker(pickupPoint.lat, pickupPoint.lng, 'store', pickup?.name || 'Restaurant');
    if (partnerPoint) addMarker(partnerPoint.lat, partnerPoint.lng, 'partner', 'Delivery partner');
    if (dropoffPoint) addMarker(dropoffPoint.lat, dropoffPoint.lng, 'home', 'Your location');

    if (route) {
      const path = google.maps.geometry.encoding.decodePath(route);
      routeRef.current = new google.maps.Polyline({
        map,
        path,
        strokeColor: accent,
        strokeOpacity: 0.85,
        strokeWeight: 4,
      });
      path.forEach((p) => bounds.extend(p));
    }

    if (!route && pickupPoint && dropoffPoint) {
      // No server route yet (before dispatch): a dashed straight leg shows where the order travels.
      routeRef.current = new google.maps.Polyline({
        map,
        path: [pickupPoint, dropoffPoint],
        strokeOpacity: 0,
        icons: [{ icon: { path: 'M 0,-1 0,1', strokeOpacity: 0.9, strokeColor: accent, scale: 3 }, offset: '0', repeat: '14px' }],
      });
    }

    if (!bounds.isEmpty()) {
      map.fitBounds(bounds);
    } else if (pickupPoint) {
      map.setCenter(pickupPoint);
      map.setZoom(14);
    }
  }, [mapReady, tracking, accent]);

  if (mapError) {
    return (
      <div className={cn('flex items-center justify-center bg-neutral-100 text-sm text-neutral-500', className)}>
        Map unavailable
      </div>
    );
  }

  return (
    <div className={cn('relative overflow-hidden bg-neutral-100', className)}>
      {!mapReady && (
        <div className="absolute inset-0 z-10 flex items-center justify-center bg-neutral-100">
          <Loader2 className={cn('h-5 w-5 animate-spin', tone === 'food' ? 'text-food-600' : tone === 'grocery' ? 'text-grocery-700' : 'text-brand-600')} />
        </div>
      )}
      <div ref={containerRef} className="absolute inset-0" />
    </div>
  );
}