import { api } from '@/lib/api';
import type { AuthUser, JobProfile } from '@/typings/models';

export interface PartnerRegistrationPayload {
  role: 'driver' | 'delivery_partner';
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
  /** Phone OTP (from sendOtp(phone, 'verify')) proving the applicant owns the number. */
  otp?: string;
  otp_token?: string;
}

export const authApi = {
  sendOtp: async (phone: string, purpose: 'login' | 'verify' = 'verify'): Promise<{ token: string }> =>
    api('/auth/otp/send', { method: 'POST', body: { phone, country_code: '+91', purpose } }),
  login: async (email: string, password: string): Promise<{ user: AuthUser; token: string }> =>
    api('/auth/login/email', { method: 'POST', body: { email, password } }),
  register: async (body: PartnerRegistrationPayload): Promise<{ user: AuthUser; profile: JobProfile }> =>
    api('/auth/partner/register', { method: 'POST', body }),
  /** Current user's account details (contact info is not kept in localStorage). */
  me: async (): Promise<AuthUser> => api('/profile'),
  reapply: async (body: Partial<PartnerRegistrationPayload>) => api<JobProfile>('/auth/partner/reapply', { method: 'POST', body }),
};