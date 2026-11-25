import { useEffect } from 'react';
import * as Linking from 'expo-linking';
import { rememberReferralCode } from '../services/referralApi';

/** The `ref` query parameter of an incoming link, if any. */
export function referralCodeFromUrl(url: string | null | undefined): string | null {
  if (!url) return null;
  try {
    const ref = Linking.parse(url).queryParams?.ref;
    return typeof ref === 'string' && ref.trim() ? ref : null;
  } catch {
    return null;
  }
}

/**
 * Parks the code of any referral link that opens the app
 * (vooket://auth/register?ref=CODE, or any screen with `?ref=`), so the
 * sign-up screen pre-fills it and an OTP / Google sign-up still applies it.
 * Renders nothing.
 */
export function ReferralLinkCapture() {
  useEffect(() => {
    void Linking.getInitialURL()
      .then((url) => rememberReferralCode(referralCodeFromUrl(url)))
      .catch(() => undefined);
    const subscription = Linking.addEventListener('url', ({ url }) => {
      void rememberReferralCode(referralCodeFromUrl(url));
    });
    return () => subscription.remove();
  }, []);

  return null;
}
