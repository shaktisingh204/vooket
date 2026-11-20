import { Platform } from 'react-native';
import { api, appendFile, type LocalFile } from './client';
import type { AuthUser, JobProfile, OtpSendResult, PartnerRole, Session } from './types';

export interface PartnerRegistrationPayload {
  role: PartnerRole;
  name: string;
  email: string;
  phone: string;
  password: string;
  country_code?: string;
  service_type?: 'food' | 'grocery';
  zone_id?: number | null;
  vehicle_type_id?: number;
  vehicle_type?: string;
  vehicle_number: string;
  vehicle_model?: string;
  vehicle_color?: string;
  license_number: string;
  license_expiry: string;
  aadhar_number: string;
  pan_number?: string;
  bank_account_name?: string;
  bank_account_number?: string;
  bank_ifsc?: string;
  bank_name?: string;
  /** Code of the approved partner / rider who referred this applicant. */
  referral_code?: string;
}

export const authApi = {
  loginWithEmail: (email: string, password: string) =>
    api<Session>('/auth/login/email', { method: 'POST', body: { email, password }, noRefresh: true }),

  /** C9: customer OTP endpoints accept an optional role for partners/drivers. */
  sendOtp: (phone: string, role: PartnerRole, countryCode = '+91') =>
    api<OtpSendResult>('/auth/otp/send', {
      method: 'POST',
      body: { phone, country_code: countryCode, purpose: 'login', role },
      noRefresh: true,
    }),

  /** Logs into the EXISTING user with that role; the backend answers 404 when none exists. */
  verifyOtp: (phone: string, otp: string, token: string, role: PartnerRole, countryCode = '+91') =>
    api<Session>('/auth/otp/verify', {
      method: 'POST',
      body: { phone, otp, token, country_code: countryCode, role },
      noRefresh: true,
    }),

  register: (body: PartnerRegistrationPayload) =>
    api<{ user: AuthUser; profile: JobProfile }>('/auth/partner/register', { method: 'POST', body, noRefresh: true }),

  reapply: (body: Partial<PartnerRegistrationPayload>) =>
    api<JobProfile>('/auth/partner/reapply', { method: 'POST', body }),

  me: () => api<AuthUser>('/profile'),

  logout: () => api<null>('/auth/logout', { method: 'POST', noRefresh: true }),
};

/** Account profile photo (POST /profile/avatar; JPEG/PNG/WebP up to 2 MB). Shown to admins and on tracking. */
export const profilePhotoApi = {
  upload: (file: LocalFile) => {
    const form = new FormData();
    appendFile(form, 'avatar', file);
    return api<{ avatar: string }>('/profile/avatar', { method: 'POST', body: form });
  },
};

/** C2 push tokens (see backend/tests/Feature/PushTokensTest.php). */
export const pushApi = {
  register: (token: string, provider: 'expo' | 'fcm', appId: string) =>
    api<unknown>('/push-tokens', {
      method: 'POST',
      body: {
        token,
        platform: Platform.OS === 'ios' ? 'ios' : 'android',
        provider,
        app_id: appId,
      },
    }),
  revoke: (token: string) => api<unknown>('/push-tokens', { method: 'DELETE', body: { token } }),
};

export function buildDocumentsForm(documents: { type: string; file: LocalFile }[]): FormData {
  const form = new FormData();
  documents.forEach((doc, i) => {
    form.append(`documents[${i}][type]`, doc.type);
    appendFile(form, `documents[${i}][file]`, doc.file);
  });
  return form;
}
