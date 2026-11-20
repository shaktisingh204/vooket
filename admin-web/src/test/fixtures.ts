import type { AdminDashboard } from '@/typings/models';

/** Minimal API payloads shared by the admin smoke tests. */
export const dashboard: AdminDashboard = {
  counts: {
    total_users: 1520,
    active_users: 1311,
    total_vendors: 64,
    pending_vendors: 5,
    suspended_vendors: 1,
    total_restaurants: 40,
    total_stores: 20,
    total_products: 2300,
    total_orders: 9800,
    total_drivers: 75,
    total_delivery_partners: 120,
    today_orders: 342,
    today_gross_order_value: 152000,
    total_gross_order_value: 9800000,
    today_platform_revenue: 21000,
    total_platform_revenue: 1200000,
    today_ride_fare_value: 31500,
    total_ride_fare_value: 765000,
    today_gross_value: 183500,
    total_gross_value: 10565000,
    delivered_orders: 9400,
    total_dark_stores: 4,
    total_rides: 5100,
    today_rides: 210,
  },
  service_split: { food: 200, grocery: 100, ride: 42 },
  pending_issues: {
    pending_vendors: 5,
    pending_drivers: 3,
    pending_delivery_partners: 2,
    open_sos: 1,
    open_support_tickets: 7,
    pending_refunds: 4,
    failed_payments_today: 0,
  },
  revenue_series: [{ date: '2026-11-18', gross_order_value: 152000, commission: 21000, orders: 342, rides: 210, ride_fare_value: 31500 }],
  order_status_distribution: [{ status: 'DELIVERED', total: 300 }],
  recent_orders: [],
  top_vendors: [
    { id: 3, business_name: 'Spice Route Kitchen', vendor_type: 'restaurant', status: 'approved', orders_count: 88, gross_order_value: 42000, commission: 6300 },
  ],
} as AdminDashboard;

export function adminOrder(overrides: Record<string, unknown> = {}) {
  return {
    id: 4401,
    order_number: 'VK-4401',
    order_type: 'food',
    service: 'food',
    status: 'CONFIRMED',
    payment_method: 'wallet',
    payment_status: 'PAID',
    total_amount: '533.50',
    created_at: '2026-11-18T10:00:00Z',
    manual_assignable: false,
    user: { id: 7, name: 'Asha Rao' },
    vendor: { id: 3, business_name: 'Spice Route Kitchen' },
    ...overrides,
  };
}

export function zone(overrides: Record<string, unknown> = {}) {
  return {
    id: 1,
    name: 'Jaipur Central',
    code: 'JAI-CENTRAL',
    city: 'Jaipur',
    type: 'city',
    food_enabled: true,
    grocery_enabled: true,
    ride_enabled: false,
    priority: 10,
    is_active: true,
    restaurant_count: 12,
    store_count: 4,
    online_food_partners: 6,
    online_grocery_partners: 2,
    online_drivers: 0,
    delivery_configs_count: 3,
    ...overrides,
  };
}

/** Laravel paginator envelope payload. */
export function page<T>(data: T[]) {
  return { data, current_page: 1, last_page: 1, per_page: 25, total: data.length };
}

export const liveSnapshot = {
  active_orders: 12,
  active_rides: 3,
  online_partners: 18,
  online_drivers: 9,
  orders: [],
  rides: [],
};
