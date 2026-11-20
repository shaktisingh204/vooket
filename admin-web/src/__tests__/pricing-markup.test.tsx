import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';
import { markupCustomerPaise, markupQuote, rateToBasisPoints } from '@/repositories/pricing';
import { validateRate } from '@/pages/pricing-markup';

const overview = {
  settings: { markup_enabled: true, markup_percent: '20.00', food_markup_percent: null, grocery_markup_percent: null, markup_stack_commission: false, markup_cap_at_mrp: true },
  effective: { food: { rate: '20.00', source: 'platform' }, grocery: { rate: '20.00', source: 'platform' } },
  default_rate: '20.00',
  rounding_examples: [
    { calculated: '100.30', customer_price: '100.00' },
    { calculated: '100.50', customer_price: '100.00' },
    { calculated: '100.51', customer_price: '101.00' },
    { calculated: '100.75', customer_price: '101.00' },
    { calculated: '101.20', customer_price: '101.00' },
  ],
  vendor_overrides: [
    { vendor_id: 3, business_name: 'Spice Route Kitchen', vendor_type: 'restaurant', service: 'food', price_markup_rate: '15.00', effective: { rate: '15.00', source: 'vendor' } },
  ],
  catalogue: { markup_priced: 4, legacy_priced: 2, capped_at_mrp: 1 },
};

describe('markup math (mirrors the backend integer rule)', () => {
  it('rounds a fraction above 50 paise up and 50 paise or below down', () => {
    expect(markupCustomerPaise(8375, '20')).toBe(10000); // 100.50 -> 100
    expect(markupCustomerPaise(8376, '20')).toBe(10100); // 100.512 -> 101
    expect(markupCustomerPaise(10000, '20')).toBe(12000);
    // 124.50 exactly is 124.50000000000001 as a float: must still round down.
    expect(markupCustomerPaise(12000, '3.75')).toBe(12400);
    expect(markupCustomerPaise(975, '18')).toBe(1200); // 11.505 -> 12
    expect(markupCustomerPaise(1045, '10')).toBe(1100); // 11.495 -> 11
  });

  it('caps at the MRP and rejects bad rates', () => {
    expect(markupQuote('95', '20', '110')).toEqual({ vendorPaise: 9500, customerPaise: 11000, markupPaise: 1500, capped: true });
    expect(markupQuote('99', '20', '105.50')?.customerPaise).toBe(10500);
    // Never paise, never above MRP, even when that undercuts the vendor price.
    expect(markupQuote('99.50', '20', '99.50')).toEqual({ vendorPaise: 9950, customerPaise: 9900, markupPaise: -50, capped: true });
    expect(markupQuote('abc', '20')).toBeNull();
    expect(rateToBasisPoints('100.01')).toBeNull();
    expect(rateToBasisPoints('-1')).toBeNull();
    expect(rateToBasisPoints('12.345')).toBeNull();
    expect(validateRate('', { allowBlank: true })).toBeNull();
    expect(validateRate('', { allowBlank: false })).not.toBeNull();
    expect(validateRate('150', { allowBlank: true })).not.toBeNull();
  });
});

describe('Vendor pricing & markup page', () => {
  beforeEach(() => signInAs());

  it('shows the rounding rule, previews a price and saves the settings', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/pricing-markup': overview,
      'PUT /admin/pricing-markup': (c: ApiCall) => ({ ...overview, settings: { ...overview.settings, ...(c.body as object) } }),
    });
    renderApp('/pricing-markup');

    const settings = await screen.findByRole('group', { name: 'Markup settings' });
    expect(within(settings).getByLabelText(/^Platform markup/)).toHaveValue(20);

    const preview = screen.getByRole('group', { name: 'Price preview' });
    expect(within(preview).getByText('₹100.50')).toBeInTheDocument();
    await userEvent.clear(within(preview).getByLabelText('Vendor price (₹)'));
    await userEvent.type(within(preview).getByLabelText('Vendor price (₹)'), '83.76');
    expect(within(preview).getByTestId('preview-result')).toHaveTextContent('Customer pays ₹101.00');

    expect(screen.getByText('Spice Route Kitchen')).toBeInTheDocument();

    await userEvent.clear(within(settings).getByLabelText(/^Grocery markup/));
    await userEvent.type(within(settings).getByLabelText(/^Grocery markup/), '12.5');
    await userEvent.click(within(settings).getByRole('button', { name: 'Save markup' }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT')).toBe(true));
    expect(api.calls.find((c) => c.method === 'PUT')!.body).toEqual({
      markup_enabled: true,
      markup_stack_commission: false,
      markup_cap_at_mrp: true,
      markup_percent: 20,
      food_markup_percent: null,
      grocery_markup_percent: 12.5,
    });
  });

  it('blocks an out-of-range markup without calling the API', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/pricing-markup': overview });
    renderApp('/pricing-markup');

    const settings = await screen.findByRole('group', { name: 'Markup settings' });
    await userEvent.clear(within(settings).getByLabelText(/^Platform markup/));
    await userEvent.type(within(settings).getByLabelText(/^Platform markup/), '150');
    await userEvent.click(within(settings).getByRole('button', { name: 'Save markup' }));

    expect(await within(settings).findByRole('alert')).toHaveTextContent(/0 to 100/);
    expect(api.calls.some((c) => c.method === 'PUT')).toBe(false);
  });
});
