/** Minimal API payloads shared by the vendor smoke tests. */
export const vendorUser = {
  id: 21,
  name: 'Ravi Kumar',
  email: 'ravi@spiceroute.test',
  phone: '9811111111',
  user_type: 'vendor',
  vendor: {
    id: 3,
    user_id: 21,
    business_name: 'Spice Route Kitchen',
    vendor_type: 'restaurant',
    owner_name: 'Ravi Kumar',
    email: 'ravi@spiceroute.test',
    phone: '9811111111',
    status: 'approved',
    commission_rate: '15.00',
    is_active: true,
    is_open: true,
  },
};

export const dashboard = {
  counts: {
    today_orders: 14,
    pending_orders: 2,
    active_orders: 3,
    delivered_orders: 9,
    cancelled_orders: 0,
    today_revenue: 5320.5,
    total_revenue: 120000,
    total_products: 40,
    active_products: 37,
    out_of_stock: 3,
    low_stock: 1,
    ready_orders: 1,
  },
  recent_orders: [
    { id: 701, order_number: 'VK-701', status: 'PLACED', total_amount: '533.50', created_at: '2026-11-18T10:00:00Z', user: { name: 'Asha Rao' } },
  ],
};

export function vendorOrder(status = 'PLACED', extra: Record<string, unknown> = {}) {
  return {
    id: 701,
    order_number: 'VK-701',
    status,
    order_type: 'food',
    payment_method: 'wallet',
    payment_status: 'paid',
    created_at: '2026-11-18T10:00:00Z',
    subtotal: '480.00',
    discount_amount: '0.00',
    packaging_fee: '0.00',
    tax_amount: '24.00',
    delivery_fee: '25.00',
    total_amount: '529.00',
    customer_note: 'Less spicy please',
    user: { id: 7, name: 'Asha Rao', phone: '9876543210' },
    items: [
      { id: 1, product_name: 'Paneer Butter Masala', quantity: 2, unit_price: '240.00', total_price: '480.00', line_total: '480.00' },
    ],
    status_history: [{ id: 1, status: status, created_at: '2026-11-18T10:00:00Z' }],
    ...extra,
  };
}

/** GET /vendor/penalties: seeded default rules, this month's summary and a page of penalties. */
export const penaltyRules = [
  { reason: 'out_of_stock', is_enabled: true, charge_type: 'fixed', amount: '50.00', min_amount: null, max_amount: null, free_per_month: 0, applies_to: 'all' },
  { reason: 'store_closed', is_enabled: true, charge_type: 'percent', amount: '10.00', min_amount: '50.00', max_amount: '200.00', free_per_month: 0, applies_to: 'all' },
  { reason: 'other', is_enabled: true, charge_type: 'fixed', amount: '0.00', min_amount: null, max_amount: null, free_per_month: 0, applies_to: 'all' },
];

export function penaltiesResponse(extra: Record<string, unknown> = {}) {
  return {
    penalties: {
      data: [
        {
          id: 91,
          order_id: 701,
          order_number: 'VK-701',
          reason: 'out_of_stock',
          description: 'Rejected: Out of stock',
          amount: '50.00',
          status: 'applied',
          source: 'auto',
          created_at: '2026-11-18T10:05:00Z',
        },
        {
          id: 92,
          order_id: 702,
          order_number: 'VK-702',
          reason: 'store_closed',
          description: 'Order expired without acceptance',
          amount: '120.00',
          status: 'waived',
          source: 'auto',
          waived_reason: 'Power cut in the area',
          created_at: '2026-11-17T09:00:00Z',
        },
      ],
      current_page: 1,
      last_page: 1,
      per_page: 20,
      total: 2,
    },
    summary: {
      month: '2026-11',
      total_amount: 50,
      count: 1,
      waived_amount: 120,
      waived_count: 1,
      by_reason: [{ reason: 'out_of_stock', count: 1, amount: 50 }],
    },
    rules: penaltyRules,
    ...extra,
  };
}
