/**
 * Wallet top-up through Razorpay Checkout (native SDK `react-native-razorpay`).
 *
 * The backend decides whether a top-up intent is real or mock: with Razorpay
 * keys configured it creates a Razorpay order and returns the public key id;
 * without them it returns a mock intent. Mock intents are verified here with
 * the same deterministic payment id MockPaymentProvider expects, so demos work
 * before the client adds keys. Real intents open the native checkout and the
 * signed response is verified on the server — the wallet is credited only by
 * the server, exactly once, never by the app.
 */
import * as Crypto from 'expo-crypto';
import Constants from 'expo-constants';
import { NativeModules, TurboModuleRegistry } from 'react-native';
import type { PaymentCheckoutPayload, WalletTopupVerifyResult } from '@/api/types';
import { colors } from '@/components/ui';

export type TopupVerifier = (body: {
  payment_number: string;
  provider_order_id: string;
  provider_payment_id: string;
  signature: string;
}) => Promise<WalletTopupVerifyResult>;

export type TopupOutcome = { status: 'paid'; result: WalletTopupVerifyResult } | { status: 'cancelled' };

export async function completeWalletTopup(
  checkout: PaymentCheckoutPayload,
  verify: TopupVerifier,
  context: { name?: string | null; email?: string | null; phone?: string | null } = {},
): Promise<TopupOutcome> {
  const paymentNumber = checkout.payment_number;
  const providerOrderId = checkout.provider_order_id ?? '';

  if (!providerOrderId) {
    throw new Error('Could not start the payment. Please try again.');
  }

  if (checkout.mock) {
    const result = await verify({
      payment_number: paymentNumber,
      provider_order_id: providerOrderId,
      provider_payment_id: await mockPaymentIdForOrder(providerOrderId),
      signature: 'mock',
    });
    return { status: 'paid', result };
  }

  if (!checkout.key_id) {
    throw new Error('Online payments are not configured yet. Please contact support.');
  }

  const RazorpayCheckout = loadRazorpayCheckout();
  if (!RazorpayCheckout) {
    throw new Error('Online payments need the installed app build (not Expo Go). Update the app and try again.');
  }

  let response: Record<string, unknown>;
  try {
    response = await RazorpayCheckout.open({
      key: checkout.key_id,
      amount: checkout.amount_paise,
      currency: checkout.currency,
      name: Constants.expoConfig?.name ?? 'Partner wallet',
      description: 'Wallet top-up',
      order_id: providerOrderId,
      prefill: {
        name: context.name ?? undefined,
        email: context.email ?? undefined,
        contact: context.phone ?? undefined,
      },
      theme: { color: colors.brand },
    });
  } catch (err) {
    if (isUserCancellation(err)) return { status: 'cancelled' };
    throw new Error(paymentErrorMessage(err));
  }

  const providerPaymentId = nonEmptyString(response.razorpay_payment_id);
  const signature = nonEmptyString(response.razorpay_signature);

  if (!providerPaymentId || !signature) {
    throw new Error('The payment did not return a verifiable response. Please try again.');
  }

  const result = await verify({
    payment_number: paymentNumber,
    provider_order_id: nonEmptyString(response.razorpay_order_id) ?? providerOrderId,
    provider_payment_id: providerPaymentId,
    signature,
  });
  return { status: 'paid', result };
}

/** Deterministic mock payment id: mirrors MockPaymentProvider::paymentIdForOrder. */
async function mockPaymentIdForOrder(orderId: string): Promise<string> {
  const hex = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, orderId, {
    encoding: Crypto.CryptoEncoding.HEX,
  });
  return `pay_${hex.slice(0, 16)}`;
}

interface RazorpayCheckoutModule {
  open: (options: Record<string, unknown>) => Promise<Record<string, unknown>>;
}

/**
 * `react-native-razorpay` touches native modules at import time, which throws
 * in Expo Go. Requiring it lazily behind a native-module check keeps the app
 * bootable everywhere.
 */
function loadRazorpayCheckout(): RazorpayCheckoutModule | undefined {
  if (!isRazorpayNativeLinked()) return undefined;
  try {
    // eslint-disable-next-line @typescript-eslint/no-require-imports -- optional native module
    const mod = require('react-native-razorpay') as { default?: RazorpayCheckoutModule } & Partial<RazorpayCheckoutModule>;
    const candidate = mod?.default ?? mod;
    return candidate && typeof candidate.open === 'function' ? (candidate as RazorpayCheckoutModule) : undefined;
  } catch {
    return undefined;
  }
}

function isRazorpayNativeLinked(): boolean {
  try {
    if (TurboModuleRegistry.get?.('RNRazorpayCheckout')) return true;
  } catch {
    // get() throws for unknown modules on some versions.
  }
  return Boolean((NativeModules as Record<string, unknown>).RNRazorpayCheckout);
}

/** Razorpay reports a dismissal through `description`/`reason`, not a stable code. */
function isUserCancellation(err: unknown): boolean {
  const e = err as { code?: unknown } | null;
  // Checkout.PAYMENT_CANCELED is code 2 on both platforms.
  if (e && e.code === 2) return true;
  return stringify(err).toLowerCase().includes('cancel');
}

function paymentErrorMessage(err: unknown): string {
  const e = err as { description?: unknown; error?: { description?: unknown } } | null;
  const raw = typeof e?.description === 'string' ? e.description : typeof e?.error?.description === 'string' ? e.error.description : '';
  const trimmed = raw.trim();
  if (trimmed.startsWith('{')) {
    try {
      const parsed = JSON.parse(trimmed) as { error?: { description?: unknown } };
      if (typeof parsed?.error?.description === 'string' && parsed.error.description.trim()) return parsed.error.description.trim();
    } catch {
      // Not JSON, use the raw text.
    }
  }
  return trimmed || 'Payment could not be completed. Please try again.';
}

function stringify(value: unknown): string {
  if (typeof value === 'string') return value;
  if (value && typeof value === 'object') {
    try {
      return JSON.stringify(value);
    } catch {
      return '';
    }
  }
  return '';
}

function nonEmptyString(value: unknown): string | undefined {
  return typeof value === 'string' && value.length > 0 ? value : undefined;
}
