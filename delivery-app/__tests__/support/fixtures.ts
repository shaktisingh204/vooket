/** Minimal API payloads shared by the delivery-app smoke tests. */
export const partnerUser = {
  id: 31,
  name: 'Vikram Singh',
  email: 'vikram@partners.test',
  phone: '9822222222',
  user_type: 'delivery_partner',
  roles: [{ id: 4, name: 'Delivery Partner', slug: 'delivery_partner' }],
};

export function partnerProfile(overrides: Record<string, unknown> = {}) {
  return { id: 9, user_id: 31, status: 'approved', is_online: true, service_type: 'food', ...overrides };
}

export function deliveryOrder(overrides: Record<string, unknown> = {}) {
  return {
    id: 4401,
    order_number: 'VK-4401',
    order_type: 'food',
    status: 'PARTNER_ASSIGNED',
    payment_status: 'paid',
    payment_method: 'wallet',
    total_amount: '533.50',
    ready_for_pickup: true,
    vendor: { id: 3, business_name: 'Spice Route Kitchen', address: 'Connaught Place', phone: '9811111111' },
    address: { id: 12, address_line_1: '12 MG Road', city: 'New Delhi', contact_name: 'Asha Rao', contact_phone: '9876543210' },
    user: { id: 7, name: 'Asha Rao', phone: '9876543210' },
    ...overrides,
  };
}

export const dispatchOffer = {
  id: 55,
  order_id: 4401,
  status: 'offered',
  expires_at: null,
  distance_km: '2.4',
  meta: { service_label: 'Food order', estimated_partner_earning: '48.00' },
  order: deliveryOrder({ status: 'READY' }),
};

export const earningsToday = { today: 320, this_week: 2150, total_deliveries: 88, payout: { cash_payable: 0, cash_payable_limit: 2000 } };
