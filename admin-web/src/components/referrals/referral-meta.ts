import type { ReferralStatus, ReferrerType } from '@/repositories/referrals';
import { hasPermission } from '@/lib/permissions';
import type { AdminUser } from '@/typings/models';

export const REFERRAL_STATUS_LABELS: Record<ReferralStatus, string> = {
  pending: 'Pending',
  approved: 'Approved',
  completed: 'Completed',
  rejected: 'Rejected',
  expired: 'Expired',
};

export const REFERRAL_STATUS_TONES: Record<ReferralStatus, 'warning' | 'info' | 'success' | 'danger' | 'slate'> = {
  pending: 'warning',
  approved: 'info',
  completed: 'success',
  rejected: 'danger',
  expired: 'slate',
};

export const REFERRER_TYPE_LABELS: Record<ReferrerType, string> = {
  vendor: 'Restaurant / store',
  delivery_partner: 'Delivery partner',
  driver: 'Rider (driver)',
};

/** Which wallet the incentive lands in for each referrer type. */
export const REFERRER_WALLET_LABELS: Record<ReferrerType, string> = {
  vendor: 'vendor wallet',
  delivery_partner: 'delivery partner wallet',
  driver: 'driver wallet',
};

/**
 * Mirrors the backend module `referrals` (EnsureAdminAccess): approve covers
 * the review actions (approve / reject / complete), create attaches a
 * referral to an existing vendor, update edits the rules.
 */
export function canReviewReferrals(profile: AdminUser | null | undefined): boolean {
  return hasPermission(profile, 'referrals.approve');
}

export function canCreateReferrals(profile: AdminUser | null | undefined): boolean {
  return hasPermission(profile, 'referrals.create');
}

export function canEditReferralRules(profile: AdminUser | null | undefined): boolean {
  return hasPermission(profile, 'referrals.update');
}
