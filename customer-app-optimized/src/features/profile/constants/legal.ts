/**
 * Fallback legal and support copy for the customer app.
 *
 * The Terms and Privacy screens first ask the backend for a CMS page
 * (`GET /cms/terms`, `GET /cms/privacy`). When none is published, the text
 * below is shown instead.
 *
 * TODO(client): replace every placeholder below with the client's final,
 * lawyer-approved Terms of Service, Privacy Policy and support contact details
 * before store submission (or publish them as CMS pages with the slugs above).
 */

export const SUPPORT_EMAIL = 'support@example.com'; // TODO(client): real support inbox
export const SUPPORT_PHONE = ''; // TODO(client): real support phone, e.g. '+911234567890'

export type LegalSlug = 'terms' | 'privacy';

export const LEGAL_FALLBACK: Record<LegalSlug, { title: string; content: string }> = {
  terms: {
    title: 'Terms of Service',
    content: [
      'PLACEHOLDER — to be supplied by the client.',
      '',
      '1. Acceptance of terms',
      'By creating an account or using the app to order food, groceries or rides, you agree to these terms.',
      '',
      '2. Orders and payments',
      'Prices, fees and taxes are shown before you confirm an order. Payments are processed by our payment partner. Refunds follow the refund policy shown at checkout.',
      '',
      '3. Rides',
      'Ride fares are estimates until the trip completes. Cancellation fees may apply once a driver has been assigned.',
      '',
      '4. Your account',
      'Keep your login details secure. You can delete your account at any time from Profile → Settings → Delete account.',
      '',
      '5. Contact',
      `Questions about these terms can be sent to ${SUPPORT_EMAIL}.`,
    ].join('\n'),
  },
  privacy: {
    title: 'Privacy Policy',
    content: [
      'PLACEHOLDER — to be supplied by the client.',
      '',
      'What we collect',
      'Your name, phone number, email, delivery addresses, order and ride history, and your device location while you use location-based features.',
      '',
      'How we use it',
      'To deliver orders, match rides, process payments and refunds, provide support, and keep the platform safe.',
      '',
      'Sharing',
      'We share only what is needed with restaurants, stores, delivery partners and drivers to fulfil your order or ride, and with payment processors to take payment.',
      '',
      'Your choices',
      'You can edit your profile, manage notification preferences in Settings, and permanently delete your account from Settings → Delete account. Financial records are kept as required by law.',
      '',
      'Contact',
      `Privacy questions can be sent to ${SUPPORT_EMAIL}.`,
    ].join('\n'),
  },
};
