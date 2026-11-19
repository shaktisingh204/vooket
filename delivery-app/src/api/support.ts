import { api, queryString } from './client';
import type { Paginated, PartnerRole, SupportMessage, SupportTicket } from './types';

/** Categories accepted by the role-scoped support endpoints (PartnerOperationsController::SUPPORT_CATEGORIES). */
export const SUPPORT_CATEGORIES = [
  { value: 'payout', label: 'Payout' },
  { value: 'wallet', label: 'Wallet' },
  { value: 'order_issue', label: 'Order issue' },
  { value: 'ride_issue', label: 'Ride issue' },
  { value: 'account', label: 'Account' },
  { value: 'documents', label: 'Documents' },
  { value: 'safety', label: 'Safety' },
  { value: 'app_issue', label: 'App issue' },
  { value: 'other', label: 'Other' },
] as const;

export type SupportCategory = (typeof SUPPORT_CATEGORIES)[number]['value'];

/** Categories that make sense for the role (rides for drivers, orders for partners). */
export function categoriesFor(role: PartnerRole) {
  return SUPPORT_CATEGORIES.filter((c) => (role === 'driver' ? c.value !== 'order_issue' : c.value !== 'ride_issue'));
}

function rolePrefix(role: PartnerRole): string {
  return role === 'driver' ? '/driver' : '/partner';
}

/** Lists come back either paginated or as a bare array depending on the endpoint. */
function rows(data: Paginated<SupportTicket> | SupportTicket[] | null): SupportTicket[] {
  if (!data) return [];
  return Array.isArray(data) ? data : data.data ?? [];
}

/**
 * An admin reply is any message not written by the partner. The role-scoped
 * endpoints flag the partner's own messages with `is_from_customer`.
 */
export function isFromSupport(message: SupportMessage): boolean {
  if (message.is_admin || message.sender_type === 'admin') return true;
  return message.is_from_customer === false;
}

/**
 * C9 role-scoped support tickets (`/partner/support-tickets`, `/driver/support-tickets`).
 * Every call (list, create, show, reply) uses the scoped route so a ticket is
 * always filed and read under the role in use, with its category.
 */
export const supportApi = {
  list: async (role: PartnerRole, page = 1): Promise<SupportTicket[]> =>
    rows(await api<Paginated<SupportTicket> | SupportTicket[]>(`${rolePrefix(role)}/support-tickets${queryString({ page })}`)),
  create: (
    role: PartnerRole,
    body: { subject: string; description: string; category: SupportCategory; priority?: string; reference_id?: number },
  ): Promise<SupportTicket> => api<SupportTicket>(`${rolePrefix(role)}/support-tickets`, { method: 'POST', body }),
  show: (role: PartnerRole, id: number) => api<SupportTicket>(`${rolePrefix(role)}/support-tickets/${id}`),
  reply: (role: PartnerRole, id: number, message: string) =>
    api<SupportMessage>(`${rolePrefix(role)}/support-tickets/${id}/messages`, { method: 'POST', body: { message } }),
};
