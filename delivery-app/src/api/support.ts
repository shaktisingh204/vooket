import { ApiError, api, queryString } from './client';
import type { Paginated, PartnerRole, SupportTicket } from './types';

function rolePrefix(role: PartnerRole): string {
  return role === 'driver' ? '/driver' : '/partner';
}

/** Lists come back either paginated or as a bare array depending on the endpoint. */
function rows(data: Paginated<SupportTicket> | SupportTicket[] | null): SupportTicket[] {
  if (!data) return [];
  return Array.isArray(data) ? data : data.data ?? [];
}

/**
 * C9 role-scoped support tickets (`/partner/support-tickets`, `/driver/support-tickets`).
 * Falls back to the generic `/support-tickets` resource while the scoped route is not deployed.
 */
export const supportApi = {
  list: async (role: PartnerRole, page = 1): Promise<SupportTicket[]> => {
    try {
      return rows(await api<Paginated<SupportTicket> | SupportTicket[]>(`${rolePrefix(role)}/support-tickets${queryString({ page })}`));
    } catch (err) {
      if (err instanceof ApiError && (err.status === 404 || err.status === 405)) {
        return rows(await api<Paginated<SupportTicket> | SupportTicket[]>(`/support-tickets${queryString({ page })}`));
      }
      throw err;
    }
  },
  create: async (
    role: PartnerRole,
    body: { subject: string; description: string; ticket_type?: string; priority?: string },
  ): Promise<SupportTicket> => {
    const payload = { ticket_type: 'general', ...body };
    try {
      return await api<SupportTicket>(`${rolePrefix(role)}/support-tickets`, { method: 'POST', body: payload });
    } catch (err) {
      if (err instanceof ApiError && (err.status === 404 || err.status === 405)) {
        return api<SupportTicket>('/support-tickets', { method: 'POST', body: payload });
      }
      throw err;
    }
  },
  show: (id: number) => api<SupportTicket>(`/support-tickets/${id}`),
  reply: (id: number, message: string) =>
    api<unknown>(`/support-tickets/${id}/messages`, { method: 'POST', body: { message } }),
};
