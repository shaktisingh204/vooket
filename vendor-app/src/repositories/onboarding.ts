/**
 * Store onboarding endpoints: registration (public), KYC documents and
 * re-apply (signed in, allowed while the application is not yet approved:
 * see EnsureVendorApproved::ALLOWED_PATHS).
 */
import { api, upload } from '@/lib/api';
import { normaliseKyc, type KycDocument, type KycDocuments } from '@/lib/onboarding';
import type { VendorProfile } from '@/lib/types';

export const onboardingApi = {
  /** OTP that proves the applicant owns the phone (purpose "verify"; no account needed yet). */
  sendPhoneOtp: (phone: string, countryCode = '+91') =>
    api<{ token: string; expires_at?: string }>('/auth/otp/send', {
      method: 'POST',
      body: { phone, country_code: countryCode, purpose: 'verify' },
      noRefresh: true,
    }),
  register: (body: Record<string, unknown>) =>
    api<{ user: unknown; profile: VendorProfile | null }>('/auth/vendor/register', { method: 'POST', body, noRefresh: true }),
  reapply: (body: Record<string, unknown>) => api<VendorProfile>('/auth/vendor/reapply', { method: 'POST', body }),
  documents: async (): Promise<KycDocuments> => normaliseKyc(await api<unknown>('/vendor/documents')),
  /**
   * Ten-minute signed link to one of the store's private KYC files, for the
   * phone's browser / PDF viewer (which cannot send the bearer token).
   */
  documentLink: (downloadPath: string) => api<{ url: string; expires_at: string }>(`${downloadPath}/link`),
  uploadDocument: (type: string, file: { uri: string; name: string; mimeType: string; file?: Blob }) => {
    const form = new FormData();
    form.append('documents[0][type]', type);
    if (file.file) {
      // Web: post the browser File itself.
      form.append('documents[0][file]', file.file, file.name);
    } else {
      // Native: React Native FormData accepts a {uri,name,type} file descriptor.
      form.append('documents[0][file]', { uri: file.uri, name: file.name, type: file.mimeType } as unknown as Blob);
    }
    return upload<KycDocument[]>('/vendor/documents', form);
  },
};
