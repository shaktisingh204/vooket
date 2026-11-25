/**
 * Customer Refer & Earn API (backend: GET /referral, POST /referral/apply,
 * GET /referral/code/{code}).
 *
 * A friend who opens a referral link (https://new.vooket.com/?ref=CODE or the
 * app link vooket://auth/register?ref=CODE) has the code parked here until
 * they sign up; sign-up sends it, and an OTP / Google sign-in applies it right
 * after, so the code is never lost whichever way the friend joins.
 */
import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Crypto from 'expo-crypto';
import { apiClient } from '@/shared/services/client';

export type ReferralFriendStatus = 'pending' | 'credited' | 'expired' | 'not_eligible';

export interface ReferralFriend {
  id: number;
  friend_name: string;
  status: ReferralFriendStatus;
  reward: number;
  capped: boolean;
  joined_at: string | null;
  expires_at: string | null;
  rewarded_at: string | null;
}

export interface ReferralRuleSummary {
  referrer_reward: number;
  referee_reward: number;
  min_orders: number;
  min_order_amount: number;
  window_days: number;
  apply_within_days: number;
  max_rewards_per_referrer: number | null;
  max_earnings_per_referrer: number | null;
}

export interface ReferralOverview {
  referral_code: string;
  share_url: string;
  app_link: string;
  share_message: string;
  is_active: boolean;
  rule: ReferralRuleSummary;
  cap_reached: boolean;
  total_referrals: number;
  successful_referrals: number;
  pending_referrals: number;
  total_earned: number;
  pending_amount: number;
  referrals: ReferralFriend[];
  referred_by: { name: string; status: ReferralFriendStatus; reward: number; expires_at: string | null; rewarded_at: string | null } | null;
  can_apply_code: boolean;
}

export interface ReferralCodeLookup {
  valid: boolean;
  is_active: boolean;
  referrer_name: string | null;
  referee_reward: number;
  min_order_amount: number;
}

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};

const numOrNull = (v: unknown): number | null => (v === null || v === undefined || v === '' ? null : num(v));

export function normalizeOverview(raw: Record<string, unknown>): ReferralOverview {
  const rule = (raw.rule ?? {}) as Record<string, unknown>;
  const by = raw.referred_by as Record<string, unknown> | null | undefined;
  return {
    referral_code: String(raw.referral_code ?? ''),
    share_url: String(raw.share_url ?? ''),
    app_link: String(raw.app_link ?? ''),
    share_message: String(raw.share_message ?? ''),
    is_active: raw.is_active !== false,
    rule: {
      referrer_reward: num(rule.referrer_reward),
      referee_reward: num(rule.referee_reward),
      min_orders: num(rule.min_orders) || 1,
      min_order_amount: num(rule.min_order_amount),
      window_days: num(rule.window_days),
      apply_within_days: num(rule.apply_within_days),
      max_rewards_per_referrer: numOrNull(rule.max_rewards_per_referrer),
      max_earnings_per_referrer: numOrNull(rule.max_earnings_per_referrer),
    },
    cap_reached: raw.cap_reached === true,
    total_referrals: num(raw.total_referrals),
    successful_referrals: num(raw.successful_referrals),
    pending_referrals: num(raw.pending_referrals),
    total_earned: num(raw.total_earned),
    pending_amount: num(raw.pending_amount),
    referrals: ((Array.isArray(raw.referrals) ? raw.referrals : []) as Record<string, unknown>[]).map((r) => ({
      id: num(r.id),
      friend_name: String(r.friend_name ?? 'Your friend'),
      status: (r.status as ReferralFriendStatus) ?? 'pending',
      reward: num(r.reward),
      capped: r.capped === true,
      joined_at: (r.joined_at as string) ?? null,
      expires_at: (r.expires_at as string) ?? null,
      rewarded_at: (r.rewarded_at as string) ?? null,
    })),
    referred_by: by
      ? {
          name: String(by.name ?? 'your friend'),
          status: (by.status as ReferralFriendStatus) ?? 'pending',
          reward: num(by.reward),
          expires_at: (by.expires_at as string) ?? null,
          rewarded_at: (by.rewarded_at as string) ?? null,
        }
      : null,
    can_apply_code: raw.can_apply_code === true,
  };
}

export const referralApi = {
  async overview(): Promise<ReferralOverview> {
    return normalizeOverview(await apiClient.get<Record<string, unknown>>('/referral'));
  },
  async apply(code: string): Promise<{ status: string; reward: number; referrer_name: string }> {
    const deviceId = await getDeviceId();
    const data = await apiClient.post<Record<string, unknown>>('/referral/apply', { referral_code: normalizeCode(code), device_id: deviceId });
    return { status: String(data.status ?? 'pending'), reward: num(data.reward), referrer_name: String(data.referrer_name ?? '') };
  },
  async lookup(code: string): Promise<ReferralCodeLookup> {
    const data = await apiClient.get<Record<string, unknown>>(`/referral/code/${encodeURIComponent(normalizeCode(code))}`);
    return {
      valid: data.valid === true,
      is_active: data.is_active !== false,
      referrer_name: (data.referrer_name as string) ?? null,
      referee_reward: num(data.referee_reward),
      min_order_amount: num(data.min_order_amount),
    };
  },
};

/** Codes are 1–20 letters / digits, upper-cased (the backend matches case-insensitively). */
export function normalizeCode(code: string | null | undefined): string {
  return String(code ?? '').replace(/[^a-z0-9]/gi, '').slice(0, 20).toUpperCase();
}

/** Whole rupees for reward copy (₹50, ₹99.50). */
export function rupees(value: number): string {
  return `₹${Number.isInteger(value) ? value.toLocaleString('en-IN') : value.toFixed(2)}`;
}

const PENDING_KEY = 'vooket-referral-code';
const DEVICE_KEY = 'vooket-install-id';

/** Park a code from a referral link until the friend signs up. */
export async function rememberReferralCode(code: string | null | undefined): Promise<void> {
  const clean = normalizeCode(code);
  if (!clean) return;
  try {
    await AsyncStorage.setItem(PENDING_KEY, clean);
  } catch {
    // storage unavailable — the code can still be typed in
  }
}

export async function pendingReferralCode(): Promise<string | null> {
  try {
    return normalizeCode(await AsyncStorage.getItem(PENDING_KEY)) || null;
  } catch {
    return null;
  }
}

export async function clearPendingReferralCode(): Promise<void> {
  try {
    await AsyncStorage.removeItem(PENDING_KEY);
  } catch {
    // ignore
  }
}

/**
 * A random id for this install, sent with sign-up and code redemption so the
 * backend can stop a customer referring themselves from the same phone.
 */
export async function getDeviceId(): Promise<string | undefined> {
  try {
    const existing = await AsyncStorage.getItem(DEVICE_KEY);
    if (existing) return existing;
    const id = `app-${Crypto.randomUUID()}`;
    await AsyncStorage.setItem(DEVICE_KEY, id);
    return id;
  } catch {
    return undefined;
  }
}

/**
 * After an OTP or Google sign-in: apply a code parked from a referral link.
 * Silent on failure (the code may be invalid, the account too old, or
 * already referred); the code is dropped either way.
 */
export async function applyPendingReferralCode(): Promise<boolean> {
  const code = await pendingReferralCode();
  if (!code) return false;
  try {
    await referralApi.apply(code);
    return true;
  } catch {
    return false;
  } finally {
    await clearPendingReferralCode();
  }
}
