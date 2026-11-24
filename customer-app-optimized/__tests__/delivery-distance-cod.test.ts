import { withDistanceCodRule } from '@/shared/hooks/useCodAvailability';

const allowed = { codAllowed: true, message: null, loading: false };

describe('cash on delivery and the delivery distance rule', () => {
  it('keeps cash on delivery when the cart is inside the COD radius', () => {
    expect(withDistanceCodRule(allowed, { cod_available: true })).toEqual(allowed);
    expect(withDistanceCodRule(allowed, null)).toEqual(allowed);
  });

  it('turns cash on delivery off beyond the COD radius with the backend message', () => {
    const result = withDistanceCodRule(allowed, {
      cod_available: false,
      cod_unavailable_message: 'Cash on delivery is available only within 5 km. Please pay online for this order.',
    });

    expect(result.codAllowed).toBe(false);
    expect(result.message).toBe('Cash on delivery is available only within 5 km. Please pay online for this order.');
  });

  it('keeps the account-level reason when COD is already off for the account', () => {
    const disabled = { codAllowed: false, message: 'Cash on delivery is disabled after 2 cancellations', loading: false };

    expect(withDistanceCodRule(disabled, { cod_available: false, cod_unavailable_message: 'Too far' })).toEqual(disabled);
  });
});
