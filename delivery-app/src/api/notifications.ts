import { api, queryString } from './client';
import type { AppNotification, Paginated, PartnerRole } from './types';

export const notificationKeys = {
  list: (role: PartnerRole | null) => ['notifications', role, 'list'] as const,
  unread: (role: PartnerRole | null) => ['notifications', role, 'unread'] as const,
};

/**
 * In-app notification inbox (shared `/notifications` endpoints, scoped to the
 * signed-in user). `audience` limits the inbox to events for the role in use
 * (partner.* or driver.*), so customer notifications of the same account stay
 * in the customer app.
 */
export const notificationsApi = {
  list: (role: PartnerRole, page = 1, perPage = 20) =>
    api<Paginated<AppNotification>>(`/notifications${queryString({ audience: role, page, per_page: perPage })}`),
  unreadCount: (role: PartnerRole) => api<{ count: number }>(`/notifications/unread-count${queryString({ audience: role })}`),
  markRead: (id: number) => api<AppNotification>(`/notifications/${id}/read`, { method: 'POST' }),
  markAllRead: (role: PartnerRole) => api<null>(`/notifications/read-all${queryString({ audience: role })}`, { method: 'POST' }),
};
