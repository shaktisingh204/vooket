/**
 * In-app store onboarding: registration (POST /auth/vendor/register), KYC
 * documents (GET/POST /vendor/documents) and re-applying after a rejection
 * (POST /auth/vendor/reapply). Pure helpers so the rules are unit-tested and
 * match the backend validation in VendorAuthController.
 */
import type { VendorProfile } from './types';

export type VendorKind = 'restaurant' | 'grocery';

export interface RegistrationForm {
  vendor_type: VendorKind;
  business_name: string;
  owner_name: string;
  address: string;
  email: string;
  phone: string;
  password: string;
  otp: string;
  otp_token: string | null;
  gst_number: string;
  pan_number: string;
  fssai_number: string;
  bank_account_name: string;
  bank_name: string;
  bank_account_number: string;
  bank_ifsc: string;
  referral_code: string;
  /** Restaurants only. */
  avg_prep_time_min: string;
  opens_at: string;
  closes_at: string;
}

export const EMPTY_REGISTRATION: RegistrationForm = {
  vendor_type: 'restaurant',
  business_name: '',
  owner_name: '',
  address: '',
  email: '',
  phone: '',
  password: '',
  otp: '',
  otp_token: null,
  gst_number: '',
  pan_number: '',
  fssai_number: '',
  bank_account_name: '',
  bank_name: '',
  bank_account_number: '',
  bank_ifsc: '',
  referral_code: '',
  avg_prep_time_min: '20',
  opens_at: '',
  closes_at: '',
};

export type RegistrationErrors = Partial<Record<keyof RegistrationForm, string>>;

const TIME_RE = /^([01]\d|2[0-3]):[0-5]\d$/;
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export const digitsOnly = (v: string): string => v.replace(/\D/g, '');

/** An FSSAI licence number with the spaces removed ("1234 5678 901234" → "12345678901234"). */
export const normaliseFssai = (v: string): string => v.replace(/\s+/g, '');

/** Exactly 14 digits once spaces are removed, as the backend requires. */
export const isValidFssai = (v: string): boolean => /^\d{14}$/.test(normaliseFssai(v));

/** A referral code from a deep link (`?ref=`) or typed by hand: trimmed, upper case, at most 20 characters. */
export function normaliseReferralCode(raw: unknown): string {
  const value = Array.isArray(raw) ? raw[0] : raw;
  return typeof value === 'string' ? value.trim().toUpperCase().slice(0, 20) : '';
}

/** "9:5" / "0930" / "09:30" → "09:30"; anything else is returned trimmed for validation to reject. */
export function normaliseTime(raw: string): string {
  const v = raw.trim();
  const compact = v.match(/^(\d{1,2})[:.]?(\d{2})$/);
  if (!compact) return v;
  return `${compact[1]!.padStart(2, '0')}:${compact[2]}`;
}

/** Client-side checks mirroring the backend rules, so the vendor fixes mistakes before the OTP is spent. */
export function validateRegistration(form: RegistrationForm): RegistrationErrors {
  const e: RegistrationErrors = {};
  if (!form.business_name.trim()) e.business_name = 'Business name is required.';
  if (!form.owner_name.trim()) e.owner_name = 'Owner name is required.';
  if (!EMAIL_RE.test(form.email.trim())) e.email = 'Enter a valid email address.';
  const phone = digitsOnly(form.phone);
  if (phone.length < 7 || phone.length > 15) e.phone = 'Enter a valid mobile number.';
  if (form.password.length < 8) e.password = 'Use at least 8 characters.';
  if (!form.otp_token) e.otp = 'Send the OTP to your phone first.';
  else if (!/^\d{6}$/.test(form.otp)) e.otp = 'Enter the 6-digit OTP.';

  if (form.vendor_type === 'restaurant') {
    if (!form.fssai_number.trim()) e.fssai_number = 'FSSAI number is required for food businesses.';
    else if (!isValidFssai(form.fssai_number)) e.fssai_number = 'Enter the 14-digit FSSAI licence number.';
    const minutes = Number(form.avg_prep_time_min);
    if (!form.avg_prep_time_min.trim() || !Number.isInteger(minutes) || minutes < 1 || minutes > 180) {
      e.avg_prep_time_min = 'Enter whole minutes between 1 and 180.';
    }
    const opens = normaliseTime(form.opens_at);
    const closes = normaliseTime(form.closes_at);
    if (!TIME_RE.test(opens)) e.opens_at = 'Use 24-hour HH:MM, e.g. 09:00.';
    if (!TIME_RE.test(closes)) e.closes_at = 'Use 24-hour HH:MM, e.g. 23:00.';
    else if (opens === closes) e.closes_at = 'Closing time must differ from opening time.';
  }
  return e;
}

const optional = (v: string): string | undefined => (v.trim() ? v.trim() : undefined);

/** Request body for POST /auth/vendor/register. Restaurant-only fields are never sent for grocery stores. */
export function buildRegistrationPayload(form: RegistrationForm): Record<string, unknown> {
  const body: Record<string, unknown> = {
    vendor_type: form.vendor_type,
    business_name: form.business_name.trim(),
    owner_name: form.owner_name.trim(),
    email: form.email.trim().toLowerCase(),
    phone: digitsOnly(form.phone),
    country_code: '+91',
    password: form.password,
    otp: form.otp,
    otp_token: form.otp_token ?? undefined,
    address: optional(form.address),
    gst_number: optional(form.gst_number)?.toUpperCase(),
    pan_number: optional(form.pan_number)?.toUpperCase(),
    fssai_number: form.vendor_type === 'restaurant' ? optional(normaliseFssai(form.fssai_number)) : undefined,
    bank_account_name: optional(form.bank_account_name),
    bank_name: optional(form.bank_name),
    bank_account_number: optional(digitsOnly(form.bank_account_number)),
    bank_ifsc: optional(form.bank_ifsc)?.toUpperCase(),
    referral_code: normaliseReferralCode(form.referral_code) || undefined,
  };
  if (form.vendor_type === 'restaurant') {
    body.avg_prep_time_min = Number(form.avg_prep_time_min);
    body.opens_at = normaliseTime(form.opens_at);
    body.closes_at = normaliseTime(form.closes_at);
  }
  return Object.fromEntries(Object.entries(body).filter(([, v]) => v !== undefined));
}

/** Map server field errors (422) onto the form; unknown keys are dropped. */
export function serverErrors(errors: Record<string, string[]> | undefined): RegistrationErrors {
  const out: RegistrationErrors = {};
  if (!errors) return out;
  for (const [key, messages] of Object.entries(errors)) {
    const field = (key === 'otp_token' ? 'otp' : key === 'country_code' ? 'phone' : key) as keyof RegistrationForm;
    if (field in EMPTY_REGISTRATION && messages?.[0]) out[field] = messages[0];
  }
  return out;
}

// ---------------------------------------------------------------------------
// Re-apply after rejection
// ---------------------------------------------------------------------------

export const REAPPLY_FIELDS = [
  'business_name',
  'owner_name',
  'address',
  'gst_number',
  'pan_number',
  'fssai_number',
  'bank_account_name',
  'bank_name',
  'bank_account_number',
  'bank_ifsc',
] as const;

export type ReapplyField = (typeof REAPPLY_FIELDS)[number];
export type ReapplyForm = Record<ReapplyField, string>;

export const REAPPLY_LABELS: Record<ReapplyField, string> = {
  business_name: 'Business name',
  owner_name: 'Owner / contact person',
  address: 'Business address',
  gst_number: 'GST number',
  pan_number: 'PAN number',
  fssai_number: 'FSSAI number',
  bank_account_name: 'Account holder name',
  bank_name: 'Bank name',
  bank_account_number: 'Account number',
  bank_ifsc: 'IFSC',
};

/** Prefill the re-apply form from the owner's profile (GET /vendor/me reveals these to the owner). */
export function reapplyFormFrom(vendor: VendorProfile | null | undefined): ReapplyForm {
  const v = (vendor ?? {}) as unknown as Record<string, unknown>;
  return Object.fromEntries(REAPPLY_FIELDS.map((f) => [f, typeof v[f] === 'string' ? (v[f] as string) : ''])) as ReapplyForm;
}

/**
 * Only the fields the vendor changed. Required business fields are never
 * cleared (the server would refuse an empty name); optional ones may be.
 */
export function reapplyChanges(initial: ReapplyForm, current: ReapplyForm): Partial<Record<ReapplyField, string | null>> {
  const out: Partial<Record<ReapplyField, string | null>> = {};
  for (const f of REAPPLY_FIELDS) {
    const next = current[f].trim();
    if (next === initial[f].trim()) continue;
    if (!next && (f === 'business_name' || f === 'owner_name')) continue;
    const upper = f === 'gst_number' || f === 'pan_number' || f === 'bank_ifsc';
    const value = f === 'fssai_number' ? normaliseFssai(next) : upper ? next.toUpperCase() : next;
    out[f] = next ? value : null;
  }
  return out;
}

// ---------------------------------------------------------------------------
// KYC documents
// ---------------------------------------------------------------------------

export type KycStatus = 'pending' | 'approved' | 'rejected' | string;

export interface KycDocument {
  id: number;
  type: string;
  filename: string | null;
  status: KycStatus;
  rejection_reason: string | null;
  created_at: string | null;
  /** Authenticated API path of the file (`/kyc-documents/vendor/{vendor}/{id}`); files are private. */
  download_path: string | null;
}

export interface KycDocuments {
  types: string[];
  documents: KycDocument[];
}

export const KYC_TYPE_LABELS: Record<string, string> = {
  gst_certificate: 'GST certificate',
  pan_card: 'PAN card',
  fssai_license: 'FSSAI licence',
  trade_license: 'Trade licence',
  cancelled_cheque: 'Cancelled cheque',
  id_proof: 'Owner ID proof',
  address_proof: 'Address proof',
  other: 'Other document',
};

export const kycLabel = (type: string): string => KYC_TYPE_LABELS[type] ?? type.replace(/_/g, ' ');

/** Documents a food or grocery business is asked for first. */
export function recommendedKycTypes(kind: VendorKind | undefined): string[] {
  return kind === 'restaurant'
    ? ['fssai_license', 'pan_card', 'id_proof', 'cancelled_cheque']
    : ['pan_card', 'id_proof', 'cancelled_cheque', 'gst_certificate'];
}

export function normaliseKyc(raw: unknown): KycDocuments {
  const r = (raw ?? {}) as Record<string, unknown>;
  const types = Array.isArray(r.types) ? (r.types as unknown[]).filter((t): t is string => typeof t === 'string') : [];
  const docs = (Array.isArray(r.documents) ? r.documents : []) as Record<string, unknown>[];
  return {
    types,
    documents: docs.map((d) => ({
      id: Number(d.id) || 0,
      type: String(d.type ?? 'other'),
      filename: (d.filename as string | null) ?? null,
      status: String(d.status ?? 'pending'),
      rejection_reason: (d.rejection_reason as string | null) ?? null,
      created_at: (d.created_at as string | null) ?? null,
      download_path: typeof d.download_path === 'string' && d.download_path.startsWith('/kyc-documents/') ? d.download_path : null,
    })),
  };
}

/** The newest upload per type (the API lists newest first). */
export function latestByType(docs: KycDocument[]): Record<string, KycDocument> {
  const out: Record<string, KycDocument> = {};
  for (const d of docs) if (!out[d.type]) out[d.type] = d;
  return out;
}

/** Max upload size the server accepts (KycDocumentService::MAX_KILOBYTES). */
export const KYC_MAX_BYTES = 5 * 1024 * 1024;
export const KYC_MIME_TYPES = ['image/jpeg', 'image/png', 'application/pdf'];

/** Guess a MIME type the server accepts from the picker's answer or the file name. */
export function kycMimeType(mimeType: string | null | undefined, name: string | null | undefined): string | null {
  const m = (mimeType ?? '').toLowerCase();
  if (m === 'image/jpg') return 'image/jpeg';
  if (KYC_MIME_TYPES.includes(m)) return m;
  const ext = (name ?? '').toLowerCase().split('.').pop();
  if (ext === 'jpg' || ext === 'jpeg') return 'image/jpeg';
  if (ext === 'png') return 'image/png';
  if (ext === 'pdf') return 'application/pdf';
  return null;
}
