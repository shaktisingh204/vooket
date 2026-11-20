import { customerPaise, customerPriceFor, effectiveMarkupFor, rateBasisPoints, toPaise } from '@/lib/markup';

const info = { enabled: true, service: 'food' as const, markup_percent: '20.00', mrp_cap: false };

describe('customer price preview (same rule as the server)', () => {
  it('rounds a fraction above 50 paise up and 50 paise or below down', () => {
    expect(customerPaise(8375, '20')).toBe(10000); // 100.50 -> 100
    expect(customerPaise(8376, '20')).toBe(10100); // 100.512 -> 101
    expect(customerPaise(12000, '3.75')).toBe(12400); // exactly 124.50 (float 124.50000000000001)
    expect(customerPaise(975, '18')).toBe(1200); // 11.505 -> 12
    expect(customerPaise(1045, '10')).toBe(1100); // 11.495 -> 11
  });

  it('caps grocery prices at the MRP and shows whole rupees when markup is off', () => {
    expect(customerPriceFor('95', { ...info, service: 'grocery', mrp_cap: true }, '110')).toBe(110);
    expect(customerPriceFor('99', { ...info, service: 'grocery', mrp_cap: true }, '105.50')).toBe(105);
    // Never paise and never above MRP, even inside the same rupee as the vendor price.
    expect(customerPriceFor('99.50', { ...info, service: 'grocery', mrp_cap: true }, '99.50')).toBe(99);
    expect(customerPriceFor('100.43', info)).toBe(121);
    expect(customerPriceFor('100.43', { ...info, enabled: false })).toBe(100);
    expect(customerPriceFor('100.51', { ...info, enabled: false })).toBe(101);
    expect(customerPriceFor('abc', info)).toBeNull();
    expect(rateBasisPoints('100.01')).toBeNull();
    expect(toPaise('-1')).toBeNull();
  });
});

describe('effective markup for the product being edited', () => {
  it('always uses the current markup, because every save re-prices automatically', () => {
    const legacy = { price: '100.00', vendor_price: '100.00', markup_rate: null };
    expect(customerPriceFor('100', effectiveMarkupFor(info, legacy, '100'))).toBe(120);
    expect(customerPriceFor('110', effectiveMarkupFor(info, legacy, '110'))).toBe(132);

    const oldRate = { price: '110.00', vendor_price: '100.00', markup_rate: '10.00' };
    expect(customerPriceFor('100', effectiveMarkupFor(info, oldRate, '100'))).toBe(120);
    expect(customerPriceFor('100', effectiveMarkupFor({ ...info, enabled: false }, oldRate, '100'))).toBe(100);
    expect(effectiveMarkupFor(info, null, '100')).toBe(info);
  });
});
