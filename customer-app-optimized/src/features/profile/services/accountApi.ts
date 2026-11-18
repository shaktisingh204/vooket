/**
 * Account-area API calls (deletion, avatar, phone change, CMS pages, support
 * tickets). Kept beside the profile feature instead of the shared repository
 * index so account work stays self-contained.
 */
import { Platform } from 'react-native';
import { ApiError, apiClient } from '@/shared/services/client';
import type { Paginated } from '@/shared/types/api';
import type { User } from '@/shared/types/catalog';

/** C1: DELETE /profile {reason?}. Falls back to the legacy DELETE /account. */
export async function deleteAccount(reason?: string): Promise<void> {
  const body = reason?.trim() ? { reason: reason.trim() } : {};
  try {
    await apiClient.delete('/profile', body);
  } catch (error) {
    if (error instanceof ApiError && (error.status === 404 || error.status === 405)) {
      await apiClient.delete('/account', body);
      return;
    }
    throw error;
  }
}

/** POST /profile/avatar (multipart, field `avatar`, jpeg/png/webp ≤ 2 MB). */
export async function uploadAvatar(file: { uri: string; name: string; type: string }): Promise<{ avatar: string | null }> {
  const form = new FormData();
  if (Platform.OS === 'web') {
    const response = await fetch(file.uri);
    form.append('avatar', await response.blob(), file.name);
  } else {
    form.append('avatar', { uri: file.uri, name: file.name, type: file.type } as unknown as Blob);
  }
  return apiClient.postForm('/profile/avatar', form);
}

/** POST /profile/phone/otp — sends an OTP to the new number. */
export function sendPhoneChangeOtp(phone: string, countryCode: string): Promise<{ token: string; expires_at?: string }> {
  return apiClient.post('/profile/phone/otp', { phone, country_code: countryCode });
}

/** POST /profile/phone — verifies the OTP and saves the new number. */
export function confirmPhoneChange(payload: {
  phone: string;
  country_code: string;
  otp: string;
  token: string;
}): Promise<User> {
  return apiClient.post('/profile/phone', payload);
}

export interface CmsPage {
  slug: string;
  title: string;
  content: string;
}

/** GET /cms/{slug}. Resolves null when the backend has no CMS endpoint/page. */
export async function getCmsPage(slug: string): Promise<CmsPage | null> {
  try {
    const page = await apiClient.get<CmsPage | { data?: CmsPage }>(`/cms/${encodeURIComponent(slug)}`);
    const resolved = (page && 'content' in page ? page : (page as { data?: CmsPage })?.data) as CmsPage | undefined;
    return resolved?.content ? resolved : null;
  } catch {
    return null;
  }
}

export interface SupportTicketRow {
  id: number;
  ticket_number?: string | null;
  subject: string;
  description?: string | null;
  status: string;
  priority?: string | null;
  ticket_type?: string | null;
  reference_type?: string | null;
  reference_id?: number | null;
  created_at: string;
  updated_at?: string;
}

/** GET /support-tickets — the signed-in customer's own tickets, newest first. */
export function getMyTickets(page = 1): Promise<Paginated<SupportTicketRow>> {
  return apiClient.get(`/support-tickets?page=${page}`);
}

export interface SupportTicketMessage {
  id: number;
  message: string;
  is_from_customer: boolean;
  created_at: string;
}

export interface SupportTicketDetail extends SupportTicketRow {
  messages?: SupportTicketMessage[];
}

/** GET /support-tickets/{id} — one ticket with its customer-visible thread. */
export function getMyTicket(id: number): Promise<SupportTicketDetail> {
  return apiClient.get(`/support-tickets/${id}`);
}

/** POST /support-tickets/{id}/messages {message} — customer reply. */
export function replyToTicket(id: number, message: string): Promise<SupportTicketMessage> {
  return apiClient.post(`/support-tickets/${id}/messages`, { message });
}

/** Avatar paths are stored relative to the public disk (`avatars/x.jpg`). */
export function avatarSource(avatar: string | null | undefined): string | null {
  if (!avatar) return null;
  if (/^(https?:|data:|file:)/i.test(avatar) || avatar.startsWith('/') || avatar.startsWith('storage/')) return avatar;
  return `storage/${avatar}`;
}

/** POST /profile/email/verify {code} — confirms a pending email change. */
export function verifyEmailChange(code: string): Promise<User> {
  return apiClient.post('/profile/email/verify', { code });
}
