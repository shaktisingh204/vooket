/**
 * Customer account controls: payment permissions, rank/level, profile edits,
 * password actions and the customer account history. Kept apart from
 * `admin.ts` / `management.ts` so parallel work stays conflict-free.
 */
import { api, apiClient, apiPayload } from '@/lib/api';
import type { Paginated } from '@/typings/api';

export interface CustomerLevelStats {
  completed_orders: number;
  completed_rides: number;
  completed_count: number;
  spend: number;
}

export interface CustomerLevel {
  slug: string | null;
  name: string | null;
  is_override: boolean;
  computed_slug: string | null;
  computed_name: string | null;
  stats: CustomerLevelStats;
  next: {
    slug: string;
    name: string;
    min_completed: number;
    min_spend: number;
    remaining_completed: number;
    remaining_spend: number;
  } | null;
}

/** Columns the backend adds to every customer in the admin list and detail. */
export interface CustomerColumns {
  customer_id?: number;
  profile_photo?: string | null;
  has_password?: boolean;
  cod_enabled?: boolean;
  online_enabled?: boolean;
  wallet_balance?: number;
  customer_level?: CustomerLevel;
  /** Detail only: tiers an admin may pin (no settings permission needed). */
  customer_level_options?: { slug: string; name: string }[];
}

export type CustomerAccountEventType =
  | 'payment_permission_changed'
  | 'account_banned'
  | 'account_activated'
  | 'profile_updated'
  | 'wallet_adjusted'
  | 'level_overridden'
  | 'password_reset_sent'
  | 'temporary_password_set'
  | (string & {});

export interface CustomerAccountEvent {
  id: number;
  user_id: number;
  event: CustomerAccountEventType;
  actor_type: 'admin' | 'system' | 'customer';
  actor_id: number | null;
  actor_name: string | null;
  actor_role: string | null;
  /** Staff ID and mobile of the admin who made the change (admin actors only). */
  actor_staff_code?: string | null;
  actor_phone?: string | null;
  actor_designation?: string | null;
  reason: string | null;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
  meta: Record<string, unknown> | null;
  created_at: string;
}

export interface CustomerLevelTier {
  id?: number;
  slug: string;
  name: string;
  min_completed: number;
  min_spend: number | string;
  sort_order?: number;
}

type PageMeta = { current_page: number; last_page: number; per_page: number; total: number };

export const customersApi = {
  history: async (id: number, page = 1): Promise<Paginated<CustomerAccountEvent>> => {
    const payload = await apiPayload<CustomerAccountEvent[]>(`/admin/users/${id}/history?page=${page}`);
    const items = Array.isArray(payload.data) ? payload.data : [];
    const meta = ((payload.meta as { pagination?: Partial<PageMeta> } | undefined)?.pagination ?? {}) as Partial<PageMeta>;
    return {
      data: items,
      current_page: meta.current_page ?? 1,
      last_page: meta.last_page ?? 1,
      per_page: meta.per_page ?? items.length,
      total: meta.total ?? items.length,
    };
  },
  setPaymentPermissions: (id: number, body: { cod_enabled?: boolean; online_enabled?: boolean; reason: string }) =>
    apiClient.put<{ user_id: number; cod_enabled: boolean; online_enabled: boolean }>(`/admin/users/${id}/payment-permissions`, body),
  setLevel: (id: number, level: string | null, reason: string) =>
    apiClient.put<CustomerLevel>(`/admin/users/${id}/level`, { level, reason }),
  updateProfile: (id: number, body: { name: string; reason: string }) =>
    apiClient.put(`/admin/users/${id}/profile`, body),
  sendPasswordReset: (id: number, reason?: string) =>
    apiClient.post(`/admin/users/${id}/password-reset`, reason ? { reason } : {}),
  setTemporaryPassword: (id: number, reason: string) =>
    apiClient.post<{ temporary_password: string }>(`/admin/users/${id}/temporary-password`, { reason }),
  activate: (id: number, reason?: string) =>
    apiClient.put(`/admin/users/${id}/status`, { action: 'activate', reason: reason || undefined }),
  adjustWallet: (id: number, body: { amount: number; type: 'credit' | 'debit'; note: string; idempotency_key: string }) =>
    apiClient.post(`/admin/users/${id}/wallet`, { wallet_type: 'customer', ...body }),
  levelTiers: () => api<CustomerLevelTier[]>('/admin/settings/customer-levels'),
  saveLevelTiers: (tiers: CustomerLevelTier[]) =>
    apiClient.put<CustomerLevelTier[]>('/admin/settings/customer-levels', {
      tiers: tiers.map(({ slug, name, min_completed, min_spend }) => ({ slug, name, min_completed, min_spend })),
    }),
};

export const CUSTOMER_EVENT_LABELS: Record<string, string> = {
  payment_permission_changed: 'Payment permissions changed',
  account_banned: 'Account banned',
  account_activated: 'Account activated',
  profile_updated: 'Profile updated',
  wallet_adjusted: 'Wallet adjusted',
  level_overridden: 'Level changed',
  password_reset_sent: 'Password reset link sent',
  temporary_password_set: 'Temporary password set',
  role_assigned: 'Role assigned',
  role_removed: 'Role removed',
  phone_changed: 'Mobile number changed',
  email_changed: 'Email changed',
  avatar_changed: 'Profile photo changed',
  account_deleted: 'Account deleted',
  gold_membership_purchased: 'Joined Vooket Gold',
  gold_membership_granted: 'Vooket Gold given',
  gold_membership_cancelled: 'Vooket Gold ended',
};

/** Exact rupee amount with paise (wallet balances must not be rounded). */
export function formatRupees(value: number | string | null | undefined): string {
  const num = Number(value) || 0;
  return new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(num);
}
