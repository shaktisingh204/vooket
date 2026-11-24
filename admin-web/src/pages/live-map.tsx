import { useEffect, useMemo, useRef, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Bike, Car, MapPinned, Package, RefreshCw, Route as RouteIcon } from 'lucide-react';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { StatCard } from '@/components/ui/stat';
import { ErrorState, Skeleton } from '@/components/ui/state';
import { loadGoogleMaps } from '@/lib/googleMaps';
import { timeFromNow } from '@/lib/utils';
import { mapsApi } from '@/repositories/admin';
import { LIVE_MAP_LAYERS, liveMapApi } from '@/repositories/live-map';
import type { LiveMapLayer, LiveMapSnapshot } from '@/repositories/live-map';

/** How often the map refreshes positions. */
const REFRESH_MS = 12_000;

const DEFAULT_CENTER = { lat: 20.2961, lng: 85.8245 };

const LAYER_LABELS: Record<LiveMapLayer, string> = {
  partners: 'Delivery partners',
  drivers: 'Ride drivers',
  orders: 'Customers with active orders',
  rides: 'Active rides',
};

/** Marker colours, also used by the legend. */
const COLORS = {
  partnerIdle: '#16a34a',
  partnerBusy: '#f59e0b',
  driverIdle: '#2563eb',
  driverBusy: '#7c3aed',
  customer: '#dc2626',
  customerLive: '#db2777',
  pickup: '#0891b2',
  drop: '#111827',
};

function dot(color: string, scale = 8): google.maps.Symbol {
  return {
    path: window.google.maps.SymbolPath.CIRCLE,
    fillColor: color,
    fillOpacity: 0.95,
    strokeColor: '#ffffff',
    strokeWeight: 2,
    scale,
  };
}

function escapeHtml(value: string | null | undefined): string {
  return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] ?? c);
}

function seen(at: string | null): string {
  return at ? `Last location ${timeFromNow(at)}` : 'Location time unknown';
}

export interface LiveMapMarker {
  position: { lat: number; lng: number };
  color: string;
  title: string;
  html: string;
  scale?: number;
}

function customerSeen(at: string | null | undefined): string {
  return at ? `Updated ${timeFromNow(at)}` : 'Update time unknown';
}

/** Every marker the live map draws for one snapshot (pure, so it is testable without Google Maps). */
export function liveMapMarkers(data: LiveMapSnapshot): LiveMapMarker[] {
  const list: LiveMapMarker[] = [];

  for (const p of data.partners) {
    const busy = p.status === 'on_order';
    list.push({
      position: { lat: p.latitude, lng: p.longitude },
      color: busy ? COLORS.partnerBusy : COLORS.partnerIdle,
      title: `Partner: ${p.name ?? '#' + p.id}`,
      html: `<strong>Delivery partner: ${escapeHtml(p.name)}</strong><br/>${escapeHtml(p.phone)}<br/>${busy ? `On order ${escapeHtml(p.orders.map((o) => o.order_number).join(', '))}` : 'Idle'}<br/><small>${escapeHtml(seen(p.last_location_at))}</small>`,
    });
  }

  for (const d of data.drivers) {
    const busy = d.status === 'on_ride';
    list.push({
      position: { lat: d.latitude, lng: d.longitude },
      color: busy ? COLORS.driverBusy : COLORS.driverIdle,
      title: `Driver: ${d.name ?? '#' + d.id}`,
      html: `<strong>Ride driver: ${escapeHtml(d.name)}</strong><br/>${escapeHtml(d.phone)}<br/>${busy && d.ride ? `On ride ${escapeHtml(d.ride.ride_number)}` : 'Idle'}<br/><small>${escapeHtml(seen(d.last_location_at))}</small>`,
    });
  }

  for (const o of data.orders) {
    list.push({
      position: { lat: o.delivery_latitude, lng: o.delivery_longitude },
      color: COLORS.customer,
      scale: 7,
      title: `Order ${o.order_number}`,
      html: `<strong>Order ${escapeHtml(o.order_number)}</strong> (${escapeHtml(o.order_type)})<br/>Customer: ${escapeHtml(o.customer_name)}<br/>Status: ${escapeHtml(o.status.replace(/_/g, ' ').toLowerCase())}<br/>${escapeHtml(o.delivery_address)}${o.live_updated_at ? `<br/><small>Courier location ${escapeHtml(timeFromNow(o.live_updated_at))}</small>` : ''}`,
    });
  }

  // The ordering customer's own live location (separate from the delivery
  // address pin), only while their app shares it and it is fresh.
  for (const o of data.orders) {
    if (o.customer_live_latitude == null || o.customer_live_longitude == null) continue;
    list.push({
      position: { lat: o.customer_live_latitude, lng: o.customer_live_longitude },
      color: COLORS.customerLive,
      scale: 6,
      title: `Customer live location · Order ${o.order_number}`,
      html: `<strong>Customer live location</strong><br/>${escapeHtml(o.customer_name)} · Order ${escapeHtml(o.order_number)}<br/><small>${escapeHtml(customerSeen(o.customer_live_updated_at))}</small>`,
    });
  }

  for (const r of data.rides) {
    if (r.customer_live_latitude != null && r.customer_live_longitude != null) {
      list.push({
        position: { lat: r.customer_live_latitude, lng: r.customer_live_longitude },
        color: COLORS.customerLive,
        scale: 6,
        title: `Customer live location · Ride ${r.ride_number}`,
        html: `<strong>Customer live location</strong><br/>${escapeHtml(r.customer_name)} · Ride ${escapeHtml(r.ride_number)}<br/><small>${escapeHtml(customerSeen(r.customer_live_updated_at))}</small>`,
      });
    }

    list.push({
      position: { lat: r.pickup.latitude, lng: r.pickup.longitude },
      color: COLORS.pickup,
      scale: 7,
      title: `Ride ${r.ride_number} pickup`,
      html: `<strong>Ride ${escapeHtml(r.ride_number)} pickup</strong><br/>Customer: ${escapeHtml(r.customer_name)}<br/>Status: ${escapeHtml(r.status.replace(/_/g, ' ').toLowerCase())}<br/>${escapeHtml(r.pickup.address)}`,
    });
    if (r.drop) {
      list.push({
        position: { lat: r.drop.latitude, lng: r.drop.longitude },
        color: COLORS.drop,
        scale: 6,
        title: `Ride ${r.ride_number} drop`,
        html: `<strong>Ride ${escapeHtml(r.ride_number)} drop</strong><br/>${escapeHtml(r.drop.address)}`,
      });
    }
  }

  return list;
}

/**
 * Live operations map: every online delivery partner and ride driver at their
 * last location (idle / on order / on ride), customers with an active order
 * and the pickup / drop of active rides. Refreshes every 12 seconds.
 */
export function LiveMapPage() {
  const [zoneId, setZoneId] = useState('');
  const [layers, setLayers] = useState<LiveMapLayer[]>(LIVE_MAP_LAYERS);

  const mapsQuery = useQuery({ queryKey: ['maps-config'], queryFn: () => mapsApi.config(), staleTime: 5 * 60 * 1000 });
  const publicKey = mapsQuery.data?.public_key ?? null;

  const snapshot = useQuery({
    queryKey: ['admin-live-map', zoneId, layers],
    queryFn: () => liveMapApi.snapshot({ zone_id: zoneId ? Number(zoneId) : null, types: layers }),
    refetchInterval: REFRESH_MS,
    refetchIntervalInBackground: false,
    placeholderData: keepPreviousData,
    enabled: layers.length > 0,
  });

  const toggleLayer = (layer: LiveMapLayer) =>
    setLayers((current) => (current.includes(layer) ? current.filter((l) => l !== layer) : [...current, layer]));

  const data = snapshot.data;
  const zones = data?.zones ?? [];
  const selectedZone = zones.find((z) => String(z.id) === zoneId) ?? null;

  return (
    <>
      <PageHeader
        title="Live map"
        description="Online delivery partners and ride drivers, customers with an active order and active rides. Updates every few seconds."
        actions={
          <Button variant="outline" size="sm" onClick={() => void snapshot.refetch()} loading={snapshot.isFetching}>
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </Button>
        }
      />

      {data && (
        <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
          <StatCard label="Partners online" value={`${data.counts.partners_online} (${data.counts.partners_on_order} on order)`} icon={Bike} tone="success" />
          <StatCard label="Drivers online" value={`${data.counts.drivers_online} (${data.counts.drivers_on_ride} on ride)`} icon={Car} />
          <StatCard label="Active orders" value={data.counts.active_orders} icon={Package} tone="warning" />
          <StatCard label="Active rides" value={data.counts.active_rides} icon={RouteIcon} tone="violet" />
        </div>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select aria-label="Filter by zone" className="w-56" value={zoneId} onChange={(e) => setZoneId(e.target.value)}>
          <option value="">All zones</option>
          {zones.map((zone) => (
            <option key={zone.id} value={zone.id}>
              {zone.name}
            </option>
          ))}
        </Select>
        <div className="flex flex-wrap gap-2" role="group" aria-label="Show on map">
          {LIVE_MAP_LAYERS.map((layer) => (
            <label key={layer} className="flex cursor-pointer items-center gap-2 rounded-lg border border-ink-200 bg-white px-3 py-1.5 text-sm">
              <input type="checkbox" checked={layers.includes(layer)} onChange={() => toggleLayer(layer)} />
              {LAYER_LABELS[layer]}
            </label>
          ))}
        </div>
        {data && <span className="text-xs text-neutral-400">Updated {timeFromNow(data.generated_at)}</span>}
      </div>

      <Card className="px-0 py-0">
        {mapsQuery.isLoading ? (
          <Skeleton className="p-6" />
        ) : !publicKey ? (
          <div className="p-8 text-center text-sm text-neutral-500">
            <MapPinned className="mx-auto mb-2 h-8 w-8 text-neutral-400" />
            Google Maps browser key is not configured, so the live map cannot be shown.
          </div>
        ) : snapshot.isError ? (
          <ErrorState message="Could not load live positions." onRetry={() => void snapshot.refetch()} />
        ) : (
          <LiveMapCanvas
            publicKey={publicKey}
            data={layers.length > 0 ? data ?? null : null}
            focus={selectedZone && selectedZone.latitude !== null && selectedZone.longitude !== null ? { lat: selectedZone.latitude, lng: selectedZone.longitude } : null}
          />
        )}
        <Legend />
      </Card>
    </>
  );
}

function Legend() {
  const items: [string, string][] = [
    [COLORS.partnerIdle, 'Partner idle'],
    [COLORS.partnerBusy, 'Partner on order'],
    [COLORS.driverIdle, 'Driver idle'],
    [COLORS.driverBusy, 'Driver on ride'],
    [COLORS.customer, 'Customer delivery address'],
    [COLORS.customerLive, 'Customer live location'],
    [COLORS.pickup, 'Ride pickup'],
    [COLORS.drop, 'Ride drop'],
  ];

  return (
    <div className="flex flex-wrap gap-4 border-t border-ink-100 px-4 py-3 text-xs text-neutral-600">
      {items.map(([color, label]) => (
        <span key={label} className="flex items-center gap-1.5">
          <span className="inline-block h-3 w-3 rounded-full border border-white shadow" style={{ backgroundColor: color }} />
          {label}
        </span>
      ))}
    </div>
  );
}

function LiveMapCanvas({
  publicKey,
  data,
  focus,
}: {
  publicKey: string;
  data: LiveMapSnapshot | null;
  focus: google.maps.LatLngLiteral | null;
}) {
  const containerRef = useRef<HTMLDivElement>(null);
  const mapRef = useRef<google.maps.Map | null>(null);
  const infoRef = useRef<google.maps.InfoWindow | null>(null);
  const overlaysRef = useRef<Array<google.maps.Marker | google.maps.Polyline>>([]);
  const fittedRef = useRef(false);
  const [ready, setReady] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    const container = containerRef.current;

    loadGoogleMaps(publicKey)
      .then(() => {
        if (cancelled || !containerRef.current || mapRef.current) return;
        mapRef.current = new window.google.maps.Map(containerRef.current, {
          center: DEFAULT_CENTER,
          zoom: 12,
          mapTypeControl: false,
          streetViewControl: false,
          fullscreenControl: true,
        });
        infoRef.current = new window.google.maps.InfoWindow();
        setReady(true);
      })
      .catch(() => setError('Could not load Google Maps. Check the browser key and network.'));

    return () => {
      cancelled = true;
      overlaysRef.current.forEach((o) => o.setMap(null));
      overlaysRef.current = [];
      mapRef.current = null;
      if (container) container.innerHTML = '';
    };
  }, [publicKey]);

  // Pan to the selected zone.
  useEffect(() => {
    if (ready && focus && mapRef.current) {
      mapRef.current.panTo(focus);
      mapRef.current.setZoom(13);
    }
  }, [ready, focus]);

  const markers = useMemo(() => (data ? liveMapMarkers(data) : []), [data]);

  // Redraw overlays whenever new positions arrive.
  useEffect(() => {
    const map = mapRef.current;
    if (!ready || !map) return;

    overlaysRef.current.forEach((o) => o.setMap(null));
    overlaysRef.current = [];

    const bounds = new window.google.maps.LatLngBounds();

    for (const m of markers) {
      const marker = new window.google.maps.Marker({ map, position: m.position, title: m.title, icon: dot(m.color, m.scale) });
      marker.addListener('click', () => {
        infoRef.current?.setContent(m.html);
        infoRef.current?.open({ map, anchor: marker });
      });
      overlaysRef.current.push(marker);
      bounds.extend(m.position);
    }

    // Courier to customer, and ride pickup to drop.
    for (const o of data?.orders ?? []) {
      if (o.live_latitude === null || o.live_longitude === null) continue;
      overlaysRef.current.push(
        new window.google.maps.Polyline({
          map,
          path: [
            { lat: o.live_latitude, lng: o.live_longitude },
            { lat: o.delivery_latitude, lng: o.delivery_longitude },
          ],
          strokeColor: COLORS.customer,
          strokeOpacity: 0.5,
          strokeWeight: 2,
        })
      );
    }

    for (const r of data?.rides ?? []) {
      if (!r.drop) continue;
      overlaysRef.current.push(
        new window.google.maps.Polyline({
          map,
          path: [
            { lat: r.pickup.latitude, lng: r.pickup.longitude },
            { lat: r.drop.latitude, lng: r.drop.longitude },
          ],
          strokeColor: COLORS.pickup,
          strokeOpacity: 0.6,
          strokeWeight: 2,
        })
      );
    }

    // Fit the map to everything once; later refreshes keep the admin's view.
    if (!fittedRef.current && markers.length > 0 && !focus) {
      map.fitBounds(bounds, 48);
      fittedRef.current = true;
    }
  }, [ready, markers, data, focus]);

  return (
    <div className="relative">
      <div ref={containerRef} className="h-[65vh] min-h-[420px] w-full rounded-t-2xl bg-ink-50" />
      {error && <div className="absolute inset-0 flex items-center justify-center bg-white/80 p-6 text-center text-sm text-red-600">{error}</div>}
      {ready && markers.length === 0 && (
        <div className="pointer-events-none absolute left-1/2 top-4 -translate-x-1/2 rounded-full bg-white px-4 py-1.5 text-xs text-neutral-600 shadow">
          Nothing to show for these filters right now.
        </div>
      )}
    </div>
  );
}
