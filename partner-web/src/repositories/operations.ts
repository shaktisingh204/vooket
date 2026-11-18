import { api, apiPayload } from '@/lib/api';
import type { AuthUser, DeliveryServiceType, PartnerRole } from '@/typings/models';

export interface RideEarningRow {
  id: number;
  ride_id: number;
  ride_number: string | null;
  created_at: string | null;
  pickup: string | null;
  drop: string | null;
  distance_km: number | null;
  duration_min: number | null;
  payment_method: string | null;
  trip_fare: number;
  commission: number;
  earning: number;
  status: string;
}

export interface PageResult<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}

export interface SupportTicketRow {
  id: number;
  ticket_number: string;
  subject: string;
  description: string;
  category: string | null;
  priority: string;
  status: string;
  created_at: string | null;
  updated_at: string | null;
  messages?: { id: number; user_id: number | null; message: string; is_from_customer: boolean; created_at: string }[];
}

export interface FleetRoles {
  driver: { id: number; status: string } | null;
  delivery_partner: { id: number; status: string; service_types: DeliveryServiceType[] } | null;
}

export const SUPPORT_CATEGORIES = [
  ['payout', 'Payout'],
  ['wallet', 'Wallet'],
  ['order_issue', 'Order / delivery issue'],
  ['ride_issue', 'Ride issue'],
  ['account', 'Account'],
  ['documents', 'Documents / KYC'],
  ['safety', 'Safety'],
  ['app_issue', 'App problem'],
  ['other', 'Other'],
] as const;

const supportBase = (role: PartnerRole) => (role === 'driver' ? '/driver/support-tickets' : '/partner/support-tickets');

export const rideEarningsApi = {
  list: async (page = 1): Promise<PageResult<RideEarningRow>> => {
    const payload = await apiPayload<RideEarningRow[]>(`/driver/earnings/rides?page=${page}&per_page=15`);
    const p = (payload.meta?.pagination ?? {}) as Partial<PageResult<RideEarningRow>>;
    const rows = payload.data ?? [];
    return { data: rows, current_page: p.current_page ?? page, last_page: p.last_page ?? 1, total: p.total ?? rows.length };
  },
};

export const fleetSupportApi = {
  list: async (role: PartnerRole, page = 1): Promise<PageResult<SupportTicketRow>> => {
    const res = await api<{ data: SupportTicketRow[]; current_page: number; last_page: number; total: number }>(
      `${supportBase(role)}?page=${page}`
    );
    return { data: res.data ?? [], current_page: res.current_page ?? 1, last_page: res.last_page ?? 1, total: res.total ?? 0 };
  },
  show: (role: PartnerRole, id: number) => api<SupportTicketRow>(`${supportBase(role)}/${id}`),
  create: (role: PartnerRole, body: { subject: string; description: string; category: string }) =>
    api<SupportTicketRow>(supportBase(role), { method: 'POST', body }),
  reply: (role: PartnerRole, id: number, message: string) =>
    api<unknown>(`${supportBase(role)}/${id}/messages`, { method: 'POST', body: { message } }),
};

export const fleetRoleApi = {
  roles: () => api<FleetRoles>('/auth/partner/roles'),
  addRole: (body: Record<string, unknown>) =>
    api<{ user: AuthUser; role: PartnerRole }>('/auth/partner/add-role', { method: 'POST', body }),
  updateServiceTypes: (serviceTypes: DeliveryServiceType[]) =>
    api<{ service_type: DeliveryServiceType; service_types: DeliveryServiceType[] }>('/delivery-partner/service-types', {
      method: 'PUT',
      body: { service_types: serviceTypes },
    }),
};
