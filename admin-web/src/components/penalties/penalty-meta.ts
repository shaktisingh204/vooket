import type { PenaltyReason, PenaltyStatus, VendorPenaltyRule } from '@/repositories/penalties';
import { hasPermission } from '@/lib/permissions';
import type { AdminUser } from '@/typings/models';

export const REASON_LABELS: Record<PenaltyReason, string> = {
  out_of_stock: 'Out of stock',
  store_closed: 'Store closed',
  other: 'Other issue',
};

export const REASON_HINTS: Record<PenaltyReason, string> = {
  out_of_stock: 'Vendor rejected or cancelled an order, or removed items, because they were unavailable.',
  store_closed: 'Vendor rejected for being closed or too busy, or let an order expire while marked open within hours.',
  other: 'Any other vendor-side issue. Admins enter the amount each time.',
};

export const STATUS_LABELS: Record<PenaltyStatus, string> = {
  applied: 'Applied',
  waived: 'Waived',
  reversed: 'Reversed',
};

export const STATUS_TONES: Record<PenaltyStatus, 'danger' | 'success' | 'slate'> = {
  applied: 'danger',
  waived: 'success',
  reversed: 'slate',
};

/**
 * The charge the rule implies for an order of `orderValue` rupees: fixed
 * rupees, or a percent clamped to the rule's min/max. Without an order a
 * percent rule falls back to its minimum. Returns null when nothing sensible
 * can be prefilled (e.g. the "other" rule with amount 0).
 */
export function ruleAmount(rule: VendorPenaltyRule | undefined, orderValue?: number | null): number | null {
  if (!rule) return null;
  let amount: number;
  if (rule.charge_type === 'fixed') {
    amount = rule.amount;
  } else if (orderValue != null && Number.isFinite(orderValue) && orderValue > 0) {
    amount = (orderValue * rule.amount) / 100;
  } else {
    amount = 0;
  }
  // Same clamp as the backend (VendorPenaltyService::computeAmount): a bound of
  // 0 or blank means "no bound".
  if (rule.min_amount != null && rule.min_amount > 0) amount = Math.max(amount, rule.min_amount);
  if (rule.max_amount != null && rule.max_amount > 0) amount = Math.min(amount, rule.max_amount);
  amount = Math.round(amount * 100) / 100;
  return amount > 0 ? amount : null;
}

/** Short human description of a rule, e.g. "10% of order value, min ₹50, max ₹200". */
export function describeRule(rule: VendorPenaltyRule): string {
  if (!rule.is_enabled) return 'Not charged automatically';
  const rupee = (n: number) => `₹${Number.isInteger(n) ? n : n.toFixed(2)}`;
  const parts: string[] = [];
  if (rule.charge_type === 'fixed') {
    parts.push(rule.amount > 0 ? `${rupee(rule.amount)} per incident` : 'Amount set by admin each time');
  } else {
    parts.push(`${rule.amount}% of order value`);
  }
  if (rule.min_amount != null && rule.min_amount > 0) parts.push(`min ${rupee(rule.min_amount)}`);
  if (rule.max_amount != null && rule.max_amount > 0) parts.push(`max ${rupee(rule.max_amount)}`);
  if (rule.free_per_month > 0) parts.push(`first ${rule.free_per_month} per month free`);
  if (rule.applies_to !== 'all') parts.push(`${rule.applies_to} only`);
  return parts.join(', ');
}

/**
 * Mirrors the backend module `vendor_penalties` (EnsureAdminAccess):
 * create charges a penalty, adjust waives one, update edits the rules.
 */
export function canManagePenalties(profile: AdminUser | null | undefined): boolean {
  return hasPermission(profile, 'vendor_penalties.create');
}

export function canWaivePenalties(profile: AdminUser | null | undefined): boolean {
  return hasPermission(profile, 'vendor_penalties.adjust');
}

export function canEditPenaltyRules(profile: AdminUser | null | undefined): boolean {
  return hasPermission(profile, 'vendor_penalties.update');
}
