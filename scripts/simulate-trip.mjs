#!/usr/bin/env node
/**
 * Simulated GPS trip for live tracking demos.
 *
 * Drives a delivery partner along a route by posting a series of location
 * pings to the real API, exactly as the delivery app does, and shows what the
 * customer sees after every ping: the tracking API's marker position, ETA and
 * remaining distance, and the realtime pushes that arrive on the customer's
 * order channels over Reverb.
 *
 * It is the manual counterpart of
 * backend/tests/Feature/PartnerTripSimulationTest.php, which runs the same
 * flow in the PHPUnit suite.
 *
 * Requirements: Node 22+ (global fetch and WebSocket). No npm install.
 *
 * Usage
 *   node scripts/simulate-trip.mjs --order 123 --yes
 *   node scripts/simulate-trip.mjs --help
 *
 * Credentials come from the environment (test accounts only):
 *   PARTNER_TOKEN                          Sanctum token of the assigned delivery partner, or
 *   PARTNER_EMAIL / PARTNER_PHONE + PARTNER_PASSWORD   to log in
 *   CUSTOMER_TOKEN                         token of the order's customer (optional), or
 *   CUSTOMER_EMAIL / CUSTOMER_PHONE + CUSTOMER_PASSWORD
 * Without customer credentials the script still drives the partner, but it
 * cannot read the tracking API or subscribe to the customer's channels.
 *
 * Demo recipe
 *   1. Place an order from the customer app and let the vendor accept it.
 *   2. Have the test partner accept the offer in the delivery app.
 *   3. Open the order's tracking screen in the customer app (and the admin
 *      live board).
 *   4. Run: PARTNER_PHONE=... PARTNER_PASSWORD=... CUSTOMER_PHONE=... \
 *        CUSTOMER_PASSWORD=... node scripts/simulate-trip.mjs --advance --yes
 *      The marker moves along the road route and the ETA counts down.
 *   5. Finish the hand-off (delivery OTP) in the delivery app.
 */

const DEFAULT_API = 'https://vooket-api.sabnode.com/api/v1';

const HELP = `Simulated GPS trip against the Vooket API (live tracking demo).

Options
  --api URL           API base (default: $VOOKET_API or ${DEFAULT_API})
  --order ID          Order to drive. Default: the partner's active job
  --advance           Post picked_up and out_for_delivery before driving and
                      arrived at the end (the delivery OTP step stays manual)
  --from LAT,LNG      Start point. Default: the partner's current position
  --to LAT,LNG        End point. Default: the order's drop-off
  --speed KMH         Simulated speed (default 36). Must stay under the
                      server's plausible-speed guard (150 km/h)
  --interval SEC      Seconds between pings (default 5, minimum 3: the server
                      drops faster pings)
  --max-pings N       Stop after N pings (default 200)
  --straight          Ignore the road polyline and drive a straight line
  --no-ws             Do not subscribe to the realtime channels
  --ws URL            Reverb socket base (default wss://<api host>)
  --origin URL        Origin header for the socket (default $REVERB_ORIGIN or
                      https://vooket.sabnode.com; Reverb checks allowed origins)
  --dry-run           Print the planned waypoints and exit without calling
                      anything that writes
  --yes               Required to send pings to a non-local API
  --help              This text

Environment
  PARTNER_TOKEN | PARTNER_EMAIL/PARTNER_PHONE + PARTNER_PASSWORD   (required)
  CUSTOMER_TOKEN | CUSTOMER_EMAIL/CUSTOMER_PHONE + CUSTOMER_PASSWORD (optional)

Exit code is 0 when every ping was accepted and, with customer credentials,
the tracking API ended on the last simulated position. Use test accounts only:
the pings move a real partner on the target environment.`;

// ---------------------------------------------------------------- arguments

function parseArgs(argv) {
  const flags = new Set(['advance', 'straight', 'no-ws', 'dry-run', 'yes', 'help']);
  const out = {};

  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i];
    if (!arg.startsWith('--')) {
      throw new Error(`Unexpected argument: ${arg}`);
    }
    const [key, inline] = arg.slice(2).split('=', 2);
    if (flags.has(key)) {
      out[key] = true;
      continue;
    }
    const value = inline ?? argv[++i];
    if (value === undefined) {
      throw new Error(`--${key} needs a value`);
    }
    out[key] = value;
  }

  return out;
}

function parsePoint(text, name) {
  const parts = String(text).split(',').map(Number);
  if (parts.length !== 2 || parts.some((n) => !Number.isFinite(n))) {
    throw new Error(`--${name} must be LAT,LNG`);
  }
  return { lat: parts[0], lng: parts[1] };
}

// ---------------------------------------------------------------- geometry

const EARTH_KM = 6371.0088;
const rad = (deg) => (deg * Math.PI) / 180;

function distanceKm(a, b) {
  const dLat = rad(b.lat - a.lat);
  const dLng = rad(b.lng - a.lng);
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.lat)) * Math.cos(rad(b.lat)) * Math.sin(dLng / 2) ** 2;
  return 2 * EARTH_KM * Math.asin(Math.sqrt(h));
}

function bearing(a, b) {
  const y = Math.sin(rad(b.lng - a.lng)) * Math.cos(rad(b.lat));
  const x = Math.cos(rad(a.lat)) * Math.sin(rad(b.lat)) - Math.sin(rad(a.lat)) * Math.cos(rad(b.lat)) * Math.cos(rad(b.lng - a.lng));
  return ((Math.atan2(y, x) * 180) / Math.PI + 360) % 360;
}

/** Google encoded polyline -> points. */
function decodePolyline(encoded) {
  const points = [];
  let index = 0;
  let lat = 0;
  let lng = 0;

  while (index < encoded.length) {
    for (const axis of ['lat', 'lng']) {
      let result = 0;
      let shift = 0;
      let byte;
      do {
        byte = encoded.charCodeAt(index++) - 63;
        result |= (byte & 0x1f) << shift;
        shift += 5;
      } while (byte >= 0x20 && index < encoded.length);
      const delta = result & 1 ? ~(result >> 1) : result >> 1;
      if (axis === 'lat') lat += delta;
      else lng += delta;
    }
    points.push({ lat: lat / 1e5, lng: lng / 1e5 });
  }

  return points;
}

/** Evenly spaced points every `stepKm` along a path, ending on its last point. */
function resample(path, stepKm) {
  const out = [];
  let carried = 0;

  for (let i = 1; i < path.length; i++) {
    const a = path[i - 1];
    const b = path[i];
    const segment = distanceKm(a, b);
    if (segment === 0) continue;

    let at = stepKm - carried;
    while (at <= segment) {
      const t = at / segment;
      out.push({ lat: a.lat + (b.lat - a.lat) * t, lng: a.lng + (b.lng - a.lng) * t });
      at += stepKm;
    }
    carried = segment - (at - stepKm);
  }

  const last = path[path.length - 1];
  if (out.length === 0 || distanceKm(out[out.length - 1], last) > 0.005) {
    out.push({ ...last });
  }

  return out.map((p) => ({ lat: Number(p.lat.toFixed(6)), lng: Number(p.lng.toFixed(6)) }));
}

// ---------------------------------------------------------------- HTTP

function makeClient(api) {
  return async function call(method, path, token, body) {
    const response = await fetch(api + path, {
      method,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    let json = null;
    try {
      json = await response.json();
    } catch {
      // Non-JSON error page; the status code is reported instead.
    }
    return { status: response.status, ok: response.ok, json };
  };
}

async function tokenFor(call, role) {
  const prefix = role.toUpperCase();
  const env = process.env;

  if (env[`${prefix}_TOKEN`]) {
    return env[`${prefix}_TOKEN`];
  }

  const password = env[`${prefix}_PASSWORD`];
  if (!password) {
    return null;
  }

  let result;
  if (env[`${prefix}_EMAIL`]) {
    result = await call('POST', '/auth/login/email', null, { email: env[`${prefix}_EMAIL`], password });
  } else if (env[`${prefix}_PHONE`]) {
    result = await call('POST', '/auth/login', null, { phone: env[`${prefix}_PHONE`], password });
  } else {
    return null;
  }

  const token = result.json?.data?.token;
  if (!token) {
    throw new Error(`${role} login failed (HTTP ${result.status}): ${result.json?.message ?? 'no token returned'}`);
  }
  return token;
}

// ---------------------------------------------------------------- realtime

/**
 * Pusher-protocol client for Reverb. Authorises each private channel through
 * POST {api}/broadcasting/auth with the customer's bearer token, then counts
 * the events that arrive on it.
 */
async function subscribeRealtime({ wsBase, key, origin, call, token, channels, onEvent }) {
  const url = `${wsBase}/app/${key}?protocol=7&client=js&version=8.4.0&flash=false`;
  const ws = new WebSocket(url, { headers: { Origin: origin } });

  const socketId = await new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('no connection_established within 10 s')), 10_000);
    ws.addEventListener('error', (event) => {
      clearTimeout(timer);
      reject(new Error(event.message || 'socket error'));
    });
    ws.addEventListener('message', function first(event) {
      const message = JSON.parse(String(event.data));
      if (message.event === 'pusher:connection_established') {
        clearTimeout(timer);
        ws.removeEventListener('message', first);
        resolve(JSON.parse(message.data).socket_id);
      } else if (message.event === 'pusher:error') {
        clearTimeout(timer);
        reject(new Error(`Reverb refused the connection: ${message.data}`));
      }
    });
  });

  ws.addEventListener('message', (event) => {
    const message = JSON.parse(String(event.data));
    if (message.event === 'pusher:ping') {
      ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
      return;
    }
    if (message.event?.startsWith('pusher')) {
      if (message.event === 'pusher_internal:subscription_succeeded') {
        console.log(`  realtime: subscribed to ${message.channel}`);
      } else if (message.event === 'pusher:error') {
        console.log(`  realtime error: ${message.data}`);
      }
      return;
    }
    let data = message.data;
    try {
      data = typeof data === 'string' ? JSON.parse(data) : data;
    } catch {
      // keep raw
    }
    onEvent(message.channel, message.event, data);
  });

  for (const channel of channels) {
    const auth = await call('POST', '/broadcasting/auth', token, { socket_id: socketId, channel_name: channel });
    if (!auth.ok || !auth.json?.auth) {
      console.log(`  realtime: channel ${channel} not authorised (HTTP ${auth.status})`);
      continue;
    }
    ws.send(JSON.stringify({ event: 'pusher:subscribe', data: { auth: auth.json.auth, channel } }));
  }

  return ws;
}

// ---------------------------------------------------------------- main

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function main() {
  const args = parseArgs(process.argv.slice(2));
  if (args.help) {
    console.log(HELP);
    return 0;
  }

  const api = String(args.api ?? process.env.VOOKET_API ?? DEFAULT_API).replace(/\/+$/, '');
  const apiUrl = new URL(api);
  const isLocal = ['localhost', '127.0.0.1', '::1'].includes(apiUrl.hostname) || apiUrl.hostname.endsWith('.test');
  const speedKmh = Number(args.speed ?? 36);
  const intervalSec = Number(args.interval ?? 5);
  const maxPings = Number(args['max-pings'] ?? 200);

  if (!(speedKmh > 0 && speedKmh < 150)) throw new Error('--speed must be between 0 and 150 km/h');
  if (!(intervalSec >= 3)) throw new Error('--interval must be at least 3 seconds');

  const call = makeClient(api);
  const partnerToken = await tokenFor(call, 'partner');
  if (!partnerToken) {
    throw new Error('Set PARTNER_TOKEN, or PARTNER_EMAIL/PARTNER_PHONE and PARTNER_PASSWORD');
  }
  const customerToken = await tokenFor(call, 'customer');

  // Order: explicit, or the partner's active job.
  const activeJob = await call('GET', '/delivery-partner/active-job', partnerToken);
  if (!activeJob.ok) {
    throw new Error(`Cannot read the partner's active job (HTTP ${activeJob.status}): ${activeJob.json?.message ?? ''}`);
  }
  const job = activeJob.json?.data ?? null;
  const jobOrders = Array.isArray(job?.orders) ? job.orders : job ? [job] : [];
  const orderId = Number(args.order ?? jobOrders[0]?.id);
  if (!orderId) {
    throw new Error('The partner has no active job. Assign an order first or pass --order.');
  }
  const jobOrder = jobOrders.find((o) => Number(o.id) === orderId) ?? null;

  console.log(`API ${api}  order #${orderId}  speed ${speedKmh} km/h  ping every ${intervalSec}s`);

  if (!isLocal && !args.yes && !args['dry-run']) {
    throw new Error(`${apiUrl.host} is not local. Re-run with --yes to send live pings (test accounts only).`);
  }

  const tracking = async () => {
    if (!customerToken) return null;
    const result = await call('GET', `/orders/${orderId}/tracking`, customerToken);
    return result.ok ? result.json?.data ?? null : null;
  };

  if (args.advance && !args['dry-run']) {
    for (const status of ['picked_up', 'out_for_delivery']) {
      const result = await call('POST', `/delivery-partner/orders/${orderId}/status`, partnerToken, { status });
      console.log(`status ${status}: HTTP ${result.status}${result.ok ? '' : ` ${result.json?.message ?? ''}`}`);
    }
  }

  // Start: explicit, the position the customer currently sees, or the
  // partner's profile. Starting from the stored position keeps the first
  // ping inside the server's jump guard.
  const before = await tracking();
  let start = args.from ? parsePoint(args.from, 'from') : null;
  if (!start && before?.location?.lat != null) {
    start = { lat: before.location.lat, lng: before.location.lng };
  }
  if (!start) {
    const profile = await call('GET', '/delivery-partner/profile', partnerToken);
    const p = profile.json?.data?.partner ?? profile.json?.data ?? {};
    if (p.latitude != null && p.longitude != null) {
      start = { lat: Number(p.latitude), lng: Number(p.longitude) };
    }
  }

  const snapshot = jobOrder?.delivery_address_snapshot ?? {};
  let end = args.to ? parsePoint(args.to, 'to') : null;
  if (!end && before?.order?.dropoff) {
    end = { lat: before.order.dropoff.latitude, lng: before.order.dropoff.longitude };
  }
  if (!end && snapshot.latitude != null) {
    end = { lat: Number(snapshot.latitude), lng: Number(snapshot.longitude) };
  }
  if (!start || !end) {
    throw new Error('Could not work out the start or end point; pass --from and --to.');
  }

  // Path: the road polyline the server computed for this stage when it
  // starts near our start point, otherwise a straight line.
  let path = [start, end];
  let pathSource = 'straight line';
  const polyline = before?.route?.polyline;
  if (!args.straight && !args.to && typeof polyline === 'string' && polyline.length > 0) {
    const road = decodePolyline(polyline);
    if (road.length > 1 && distanceKm(road[0], start) < 0.5) {
      path = [start, ...road];
      pathSource = `road route (${road.length} polyline points, ${before.route.source ?? 'provider'})`;
    }
  }

  const stepKm = (speedKmh * intervalSec) / 3600;
  const waypoints = resample(path, stepKm).slice(0, maxPings);
  const totalKm = path.slice(1).reduce((sum, p, i) => sum + distanceKm(path[i], p), 0);
  console.log(`route: ${pathSource}, ${totalKm.toFixed(2)} km, ${waypoints.length} pings, ~${Math.round((waypoints.length * intervalSec) / 60)} min`);

  if (args['dry-run']) {
    waypoints.forEach((p, i) => console.log(`  ${String(i + 1).padStart(3)}  ${p.lat}, ${p.lng}`));
    return 0;
  }

  // Realtime subscription on the customer's order channels.
  const pushes = { LOCATION_UPDATED: 0, location: 0, other: 0, lastEta: undefined };
  let socket = null;
  if (customerToken && !args['no-ws']) {
    try {
      const config = await call('GET', '/app-config', null);
      const key = config.json?.data?.realtime?.key;
      if (!key) throw new Error('app-config has no realtime key');
      const wsBase = String(args.ws ?? `wss://${apiUrl.host}`).replace(/\/+$/, '');
      const origin = String(args.origin ?? process.env.REVERB_ORIGIN ?? 'https://vooket.sabnode.com');
      socket = await subscribeRealtime({
        wsBase,
        key,
        origin,
        call,
        token: customerToken,
        channels: [`private-orders.${orderId}`, `private-order.${orderId}`],
        onEvent: (channel, event, data) => {
          if (event === 'LOCATION_UPDATED') {
            pushes.LOCATION_UPDATED++;
            pushes.lastEta = data?.eta;
          } else if (event === 'location') {
            pushes.location++;
          } else {
            pushes.other++;
            console.log(`  realtime ${channel} ${event}`);
          }
        },
      });
    } catch (error) {
      console.log(`realtime: not subscribed (${error.message}); continuing with polling only`);
    }
  }

  console.log('\n ping  position               ping  marker               eta  km     pushes');
  let rejected = 0;
  let previous = start;
  let last = null;

  for (const [index, point] of waypoints.entries()) {
    await sleep(intervalSec * 1000);

    const ping = await call('POST', '/delivery-partner/location', partnerToken, {
      latitude: point.lat,
      longitude: point.lng,
      heading: Math.round(bearing(previous, point)),
      speed: Number((speedKmh / 3.6).toFixed(1)),
      accuracy: 8,
    });
    if (!ping.ok) rejected++;
    previous = point;

    const now = await tracking();
    last = now;
    // Give the queued broadcast a moment to arrive before printing.
    if (socket) await sleep(300);

    const marker = now?.location ? `${now.location.lat?.toFixed(5)},${now.location.lng?.toFixed(5)}` : '-';
    console.log(
      [
        String(index + 1).padStart(5),
        `${point.lat.toFixed(5)},${point.lng.toFixed(5)}`.padEnd(21),
        String(ping.status).padEnd(5),
        marker.padEnd(21),
        String(now?.eta ?? '-').padEnd(4),
        String(now?.route?.distance_km ?? '-').padEnd(6),
        socket ? `${pushes.LOCATION_UPDATED}/${pushes.location}` : '-',
      ].join(' ') + (ping.ok ? '' : `  ${ping.json?.message ?? ''}`),
    );
  }

  if (args.advance) {
    const result = await call('POST', `/delivery-partner/orders/${orderId}/status`, partnerToken, { status: 'arrived' });
    console.log(`\nstatus arrived: HTTP ${result.status}${result.ok ? '' : ` ${result.json?.message ?? ''}`}`);
    const after = await tracking();
    if (after) console.log(`ETA after arrival: ${after.eta}`);
  }

  socket?.close();

  const final = waypoints[waypoints.length - 1];
  const markerOk = !customerToken
    || (last?.location && Math.abs(last.location.lat - final.lat) < 1e-5 && Math.abs(last.location.lng - final.lng) < 1e-5);

  console.log('\nsummary');
  console.log(`  pings accepted      ${waypoints.length - rejected}/${waypoints.length}`);
  if (customerToken) {
    console.log(`  marker on last ping ${markerOk ? 'yes' : 'no'}`);
    console.log(`  tracking source     ${last?.tracking?.source ?? '-'}`);
  }
  if (socket) {
    console.log(`  realtime pushes     LOCATION_UPDATED ${pushes.LOCATION_UPDATED}, location ${pushes.location}, other ${pushes.other}`);
    console.log('  (pushes per ping can be lower than pings: the server throttles broadcasts per partner)');
  }

  return rejected === 0 && markerOk ? 0 : 1;
}

main().then(
  (code) => process.exit(code),
  (error) => {
    console.error(`simulate-trip: ${error.message}`);
    process.exit(2);
  },
);
