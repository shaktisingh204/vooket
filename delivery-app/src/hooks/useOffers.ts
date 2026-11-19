import { useEffect, useMemo, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import * as Notifications from 'expo-notifications';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import type { DispatchLog, PartnerRole, RideRequest } from '@/api/types';
import { OFFER_POLL_MS, OFFER_POLL_REALTIME_MS } from '@/config';
import { formatAddress, toNum } from '@/lib/format';
import { isConnected, listenPrivate, onConnectionChange } from '@/services/realtime';

export interface Offer {
  id: number;
  kind: 'delivery' | 'ride';
  expiresAt: string | null;
  receivedAt: number;
  title: string;
  pickup: string;
  drop: string;
  earning: number | null;
  distanceKm: number | null;
  /** Ride offers: estimated trip duration in minutes. */
  durationMin?: number | null;
  /** Ride offers: customer's fare, shown next to the driver's net earning. */
  fare?: number | null;
  cashToCollect: number | null;
  note?: string | null;
}

function fromDispatch(log: DispatchLog): Offer {
  const order = log.order;
  const cod = ['cash_on_delivery', 'cod'].includes((order?.payment_method ?? '').toLowerCase()) && order?.payment_status !== 'paid';
  const earning = log.meta?.estimated_partner_earning ?? log.meta?.estimated_earning;
  const trip = log.meta?.trip;
  return {
    id: log.id,
    kind: 'delivery',
    expiresAt: log.expires_at ?? null,
    receivedAt: Date.now(),
    title: `${log.meta?.service_label ?? (order?.order_type ? `${order.order_type} order` : 'Delivery')} · #${order?.order_number ?? log.order_id}`,
    pickup: order?.vendor?.business_name ? `${order.vendor.business_name}${order.vendor.address ? `, ${order.vendor.address}` : ''}` : '—',
    drop: formatAddress(order?.address),
    earning: earning != null ? toNum(earning) : null,
    distanceKm: log.meta?.delivery_distance_km != null ? toNum(log.meta.delivery_distance_km) : log.distance_km != null ? toNum(log.distance_km) : null,
    cashToCollect: cod ? toNum(order?.total_amount) : null,
    note: trip?.mode === 'extend' ? `Adds a stop to your current trip (${trip.current_stops ?? 0}/${trip.max_stops ?? '?'})` : null,
  };
}

function fromRideRequest(req: RideRequest): Offer {
  const ride = req.ride;
  return {
    id: req.id,
    kind: 'ride',
    expiresAt: req.expires_at ?? null,
    receivedAt: Date.now(),
    title: `Ride · ${ride?.vehicle_type?.name ?? 'Trip'} · #${ride?.ride_number ?? req.ride_id}`,
    pickup: ride?.pickup_address ?? '—',
    drop: ride?.destination_address ?? '—',
    // Net of commission when the server sent it; the gross fare is shown separately.
    earning: req.estimated_earning ? toNum(req.estimated_earning.earning) : toNum(ride?.estimated_fare) || null,
    fare: toNum(ride?.estimated_fare) || null,
    distanceKm: ride?.distance_km != null ? toNum(ride.distance_km) : null,
    durationMin: ride?.duration_min != null ? toNum(ride.duration_min) : null,
    cashToCollect: (ride?.payment_method ?? 'cash') === 'cash' ? toNum(ride?.estimated_fare) : null,
    note: req.distance_km != null ? `${toNum(req.distance_km).toFixed(1)} km to pickup` : null,
  };
}

/**
 * Incoming offers for the signed-in role. Realtime `offer.new` on
 * partner.{id}/driver.{id} and push notifications trigger an immediate refetch;
 * polling stays on as the fallback (faster when the socket is down).
 */
export function useOffers(role: PartnerRole | null, profileId: number | null, online: boolean) {
  const qc = useQueryClient();
  const [rt, setRt] = useState(isConnected());
  const key = ['offers', role];

  useEffect(() => onConnectionChange(setRt), []);

  useEffect(() => {
    if (!online || !role || !profileId) return;
    const channel = role === 'driver' ? `driver.${profileId}` : `partner.${profileId}`;
    return listenPrivate(channel, 'offer.new', () => {
      void qc.invalidateQueries({ queryKey: ['offers', role] });
    });
  }, [online, role, profileId, qc]);

  useEffect(() => {
    if (!online) return;
    const sub = Notifications.addNotificationReceivedListener((n) => {
      const data = (n.request.content.data ?? {}) as { type?: string };
      if (!data.type || /offer|dispatch|ride_request|order_request/i.test(String(data.type))) {
        void qc.invalidateQueries({ queryKey: ['offers', role] });
      }
    });
    return () => sub.remove();
  }, [online, role, qc]);

  const query = useQuery({
    queryKey: key,
    enabled: online && !!role,
    refetchInterval: online ? (rt ? OFFER_POLL_REALTIME_MS : OFFER_POLL_MS) : false,
    refetchIntervalInBackground: true,
    queryFn: async (): Promise<Offer[]> => {
      if (role === 'driver') {
        const list = await driverApi.incomingRequests();
        return (list ?? []).map(fromRideRequest);
      }
      const list = await partnerApi.incomingOrders();
      return (list ?? []).map(fromDispatch);
    },
  });

  const offers = useMemo(() => query.data ?? [], [query.data]);
  return { offers, refetch: query.refetch, realtime: rt };
}
