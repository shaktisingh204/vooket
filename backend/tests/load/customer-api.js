/**
 * k6 load test for the customer API: the main read paths of the customer
 * app (home, restaurant and store browsing, search, cart, orders) and
 * cash-on-delivery order placement.
 *
 *   k6 run -e BASE_URL=http://127.0.0.1:8091 -e FIXTURES=/tmp/vooket-load.json \
 *          -e SUMMARY_OUT=/tmp/vooket-load-summary.json tests/load/customer-api.js
 *
 * FIXTURES is written by tests/load/prepare-fixtures.php (one token and
 * address per simulated customer). See tests/load/README.md for the full
 * procedure. Never point this at production: it places real orders.
 *
 * A third, lighter scenario ("staff") polls the screens the vendor app, the
 * delivery app (partner and driver mode) and the admin panel refresh while
 * the customer load runs, so their read paths are measured under the same
 * pressure.
 *
 * Tunables (env): BROWSE_VUS (20), CHECKOUT_VUS (5), STAFF_VUS (4),
 * HOLD (60s), RAMP (20s).
 */
import http from 'k6/http';
import { check, group, sleep } from 'k6';
import exec from 'k6/execution';
import { Trend, Rate, Counter } from 'k6/metrics';

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const API = `${BASE_URL}/api/v1`;
const fixtures = JSON.parse(open(__ENV.FIXTURES || './load-fixtures.json'));

const BROWSE_VUS = Number(__ENV.BROWSE_VUS || 20);
const CHECKOUT_VUS = Number(__ENV.CHECKOUT_VUS || 5);
const STAFF_VUS = Number(__ENV.STAFF_VUS || 4);
const staff = fixtures.staff || {};
const HOLD = __ENV.HOLD || '60s';
const RAMP = __ENV.RAMP || '20s';

const ENDPOINTS = [
  'app_config', 'discovery_home', 'food_restaurants', 'restaurant_detail', 'restaurant_menu',
  'grocery_stores', 'store_products', 'search', 'cart_show', 'orders_list', 'unread_count',
  'cart_clear', 'cart_add', 'order_place', 'order_detail',
  'vendor_orders', 'vendor_order_detail', 'partner_incoming', 'partner_active_job',
  'driver_incoming', 'driver_active_trip', 'admin_dashboard', 'admin_orders', 'admin_order_detail',
];
const trends = Object.fromEntries(ENDPOINTS.map((name) => [name, new Trend(`ep_${name}`, true)]));
const businessErrors = new Rate('business_errors');
const ordersPlaced = new Counter('orders_placed');

export const options = {
  scenarios: {
    browse: {
      executor: 'ramping-vus',
      exec: 'browse',
      startVUs: 1,
      stages: [
        { duration: RAMP, target: BROWSE_VUS },
        { duration: HOLD, target: BROWSE_VUS },
        { duration: '10s', target: 0 },
      ],
      gracefulRampDown: '5s',
    },
    checkout: {
      executor: 'constant-vus',
      exec: 'checkout',
      vus: CHECKOUT_VUS,
      startTime: '5s',
      duration: HOLD,
    },
    staff: {
      executor: 'constant-vus',
      exec: 'staffApps',
      vus: STAFF_VUS,
      startTime: '5s',
      duration: HOLD,
    },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    business_errors: ['rate<0.01'],
    'http_req_duration{flow:browse}': ['p(95)<800'],
    'http_req_duration{flow:checkout}': ['p(95)<1500'],
    'http_req_duration{flow:staff}': ['p(95)<1000'],
  },
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max', 'count'],
};

export function setup() {
  const needed = BROWSE_VUS + CHECKOUT_VUS + STAFF_VUS; // VU ids are global across scenarios
  if (fixtures.users.length < needed) {
    throw new Error(`FIXTURES has ${fixtures.users.length} users; need at least ${needed} so no two VUs share a cart.`);
  }
  const res = http.get(`${API}/app-config`);
  if (res.status !== 200) {
    throw new Error(`API not reachable at ${API} (status ${res.status})`);
  }
}

function userForThisVu() {
  // VU ids are unique across scenarios, so each VU owns one customer.
  return fixtures.users[(exec.vu.idInTest - 1) % fixtures.users.length];
}

function call(method, name, flow, path, body, token, extraHeaders) {
  const headers = { Accept: 'application/json', 'Content-Type': 'application/json', ...(extraHeaders || {}) };
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  const params = { headers, tags: { name, flow } };
  const url = `${API}${path}`;
  const payload = body === null || body === undefined ? null : JSON.stringify(body);
  const res = http.request(method, url, payload, params);

  trends[name].add(res.timings.duration);
  const ok = check(res, {
    [`${name} 2xx`]: (r) => r.status >= 200 && r.status < 300,
    [`${name} success`]: (r) => {
      try {
        return r.json('success') === true;
      } catch (e) {
        return false;
      }
    },
  });
  businessErrors.add(!ok);

  return res;
}

export function browse() {
  const { token } = userForThisVu();
  const geo = `latitude=${fixtures.latitude}&longitude=${fixtures.longitude}`;

  group('home', () => {
    call('GET', 'app_config', 'browse', '/app-config');
    call('GET', 'discovery_home', 'browse', `/discovery/home?${geo}`, null, token);
  });

  group('food', () => {
    call('GET', 'food_restaurants', 'browse', `/food/restaurants?${geo}`, null, token);
    call('GET', 'restaurant_detail', 'browse', `/food/restaurants/${fixtures.restaurant_id}?${geo}`, null, token);
    call('GET', 'restaurant_menu', 'browse', `/food/restaurants/${fixtures.restaurant_id}/menu`, null, token);
  });

  group('grocery', () => {
    call('GET', 'grocery_stores', 'browse', `/grocery/stores?${geo}`, null, token);
    if (fixtures.grocery_store_id) {
      call('GET', 'store_products', 'browse', `/grocery/stores/${fixtures.grocery_store_id}/products`, null, token);
    }
  });

  group('account', () => {
    call('GET', 'search', 'browse', `/discovery/search?q=paneer&${geo}`, null, token);
    call('GET', 'cart_show', 'browse', '/cart', null, token);
    call('GET', 'orders_list', 'browse', '/orders?per_page=10', null, token);
    call('GET', 'unread_count', 'browse', '/notifications/unread-count', null, token);
  });

  sleep(1 + Math.random());
}

export function checkout() {
  const { token, address_id: addressId } = userForThisVu();

  call('DELETE', 'cart_clear', 'checkout', '/cart', null, token);
  call('POST', 'cart_add', 'checkout', '/cart/items', {
    product_id: fixtures.food_product_id,
    quantity: 1,
    cart_type: 'food',
  }, token);

  const idempotencyKey = `load-${exec.vu.idInTest}-${exec.scenario.iterationInTest}-${Date.now()}`;
  const placed = call('POST', 'order_place', 'checkout', '/orders', {
    order_type: 'food',
    payment_method: 'cash_on_delivery',
    address_id: addressId,
  }, token, { 'Idempotency-Key': idempotencyKey });

  if (placed.status === 201) {
    ordersPlaced.add(1);
    const orderId = placed.json('data.id');
    call('GET', 'order_detail', 'checkout', `/orders/${orderId}`, null, token);
  }

  sleep(1 + Math.random());
}

/**
 * The polling the staff apps do: vendor order queue, delivery-app offers and
 * active job (partner and driver mode), admin dashboard and order board.
 */
export function staffApps() {
  // Rotate through the four apps so each gets an equal share of polls.
  const lane = exec.scenario.iterationInTest % 4;

  if (lane === 0 && staff.vendor) {
    const list = call('GET', 'vendor_orders', 'staff', '/vendor/orders?per_page=20', null, staff.vendor);
    const first = list.status === 200 ? (list.json('data.data.0.id') || list.json('data.0.id')) : null;
    if (first) {
      call('GET', 'vendor_order_detail', 'staff', `/vendor/orders/${first}`, null, staff.vendor);
    }
  } else if (lane === 1 && staff.partner) {
    call('GET', 'partner_incoming', 'staff', '/delivery-partner/incoming-orders', null, staff.partner);
    call('GET', 'partner_active_job', 'staff', '/delivery-partner/active-job', null, staff.partner);
  } else if (lane === 2 && staff.driver) {
    call('GET', 'driver_incoming', 'staff', '/driver/incoming-requests', null, staff.driver);
    call('GET', 'driver_active_trip', 'staff', '/driver/trips/active', null, staff.driver);
  } else if (staff.admin) {
    call('GET', 'admin_dashboard', 'staff', '/admin/dashboard', null, staff.admin);
    const board = call('GET', 'admin_orders', 'staff', '/admin/orders?per_page=20', null, staff.admin);
    const first = board.status === 200 ? board.json('data.0.id') : null;
    if (first) {
      call('GET', 'admin_order_detail', 'staff', `/admin/orders/${first}`, null, staff.admin);
    }
  }

  // The apps poll every few seconds.
  sleep(2 + Math.random());
}

function fmt(value) {
  return value === undefined || value === null ? '-' : Number(value).toFixed(1);
}

export function handleSummary(data) {
  const rows = ENDPOINTS
    .map((name) => [name, data.metrics[`ep_${name}`]])
    .filter(([, metric]) => metric && metric.values && metric.values.count > 0)
    .map(([name, metric]) => {
      const v = metric.values;
      return `${name.padEnd(20)} ${String(v.count).padStart(6)} ${fmt(v.med).padStart(8)} ${fmt(v['p(95)']).padStart(8)} ${fmt(v['p(99)']).padStart(8)} ${fmt(v.max).padStart(8)}`;
    });

  const failed = data.metrics.http_req_failed ? data.metrics.http_req_failed.values.rate : 0;
  const business = data.metrics.business_errors ? data.metrics.business_errors.values.rate : 0;
  const reqs = data.metrics.http_reqs ? data.metrics.http_reqs.values : { count: 0, rate: 0 };
  const orders = data.metrics.orders_placed ? data.metrics.orders_placed.values.count : 0;
  const overall = data.metrics.http_req_duration.values;

  const text = [
    '',
    'Vooket customer API load test',
    `requests: ${reqs.count} (${fmt(reqs.rate)} req/s)   orders placed: ${orders}`,
    `http error rate: ${(failed * 100).toFixed(2)}%   business error rate: ${(business * 100).toFixed(2)}%`,
    `overall latency ms: p50 ${fmt(overall.med)}  p95 ${fmt(overall['p(95)'])}  p99 ${fmt(overall['p(99)'])}`,
    '',
    `${'endpoint'.padEnd(20)} ${'count'.padStart(6)} ${'p50 ms'.padStart(8)} ${'p95 ms'.padStart(8)} ${'p99 ms'.padStart(8)} ${'max ms'.padStart(8)}`,
    ...rows,
    '',
  ].join('\n');

  const out = { stdout: text };
  if (__ENV.SUMMARY_OUT) {
    out[__ENV.SUMMARY_OUT] = JSON.stringify(data, null, 2);
  }

  return out;
}
