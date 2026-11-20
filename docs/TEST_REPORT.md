# Vooket Test Report

**Run date:** 2026-11-18, backend and app suites re-run 2026-11-20 · **Branch:** `proposal-completion` · **Plan:** [`TEST_PLAN.md`](TEST_PLAN.md)

## 1. Summary

| Area | What was run | Result |
|---|---|---|
| Backend suite (unit + feature + API) | `vendor/bin/phpunit` (all of `backend/tests`), re-run 2026-11-20 | **2,044 tests, 12,664 assertions, 0 failures, 0 errors, 2 skipped** (53 s). The 2 skips are the MySQL-only trigger cases, which pass on MySQL (§7). New this round: `PlatformMarkupPricingTest` (automatic 20% markup on the whole catalogue, deploy re-price, whole-rupee prices, MRP cap switch), `FoodCategoryRailTest`, `CustomerSelfServiceHistoryTest`, `FleetReferralTest`, `VendorPenaltyTest` (default "other issue" charge) |
| Finance immutability (§8.2) | `FinancialRecordGuardsTest`, `WriteOnceFinanceRecordsTest`, `FinanceResetCommandTest` on SQLite **and on MySQL 9.6** | **26/26 pass on MySQL, 163 assertions, including the database-trigger cases**. Details in §7 |
| Location/tracking (§8.4) | `PartnerTripSimulationTest` (simulated drive), plus `OrderLiveTrackingTest`, `PartnerLocationPlausibilityTest`, `DeliveryEtaQuoteTest`, `Realtime/*`; `scripts/simulate-trip.mjs` against a local API + Reverb | **39 tests, 286 assertions, pass**. Scripted trip: 45/45 pings accepted, 45 + 45 realtime pushes received over a real Reverb socket. Details in §8 |
| Cross-app consistency (§8.4) | `CrossAppConsistencyTest`: food order, grocery order and ride end to end through the HTTP API as all four actors, plus an isolation test | **4 tests, 647 assertions, pass** |
| Mobile UI tests | Jest + React Native Testing Library, re-run 2026-11-20 | customer app 103/103, vendor app 70/70, delivery app 49/49 **pass** |
| Admin panel UI | Vitest route harness (`admin-web/src/test`), re-run 2026-11-20 | 126/126 pass |
| Static checks | `tsc -b` (admin-web, vendor-web, partner-web), `tsc --noEmit` (3 Expo apps) | Web panels and customer app clean. Vendor and delivery apps: one `TS7031` each, in test files that were being added in parallel at run time (`__tests__/order-detail.test.tsx`, `__tests__/home.test.tsx`); app source is clean |
| Load test (§8.4 performance) | k6, 3 scenarios (customer browse, COD checkout, staff-app polling), 2 profiles | **0.00 % errors** in the recorded runs; all thresholds met. Details in §4 |

The skipped tests are the trigger checks in `WriteOnceFinanceRecordsTest` and `FinancialRecordGuardsTest`. The triggers exist only on MySQL/MariaDB and the main suite runs on SQLite. Both were run on MySQL 9.6 and pass (§7), and CI now has a `backend-mysql` job that runs the finance tests on MySQL 8.4 with `--fail-on-skipped`.

## 2. Cross-application consistency

`backend/tests/Feature/CrossAppConsistencyTest.php` switches between the customer, vendor, delivery-partner/driver and admin identities exactly as the four apps do, and drives every step through the real endpoints. After **every** step it reads the job back through each actor's own endpoints:

| Actor | Endpoints read after each step |
|---|---|
| Customer app | `GET /orders/{id}`, `GET /orders` (history list), `GET /orders/{id}/tracking`; rides: `GET /rides/{id}`, `GET /rides/{id}/tracking` |
| Vendor app | `GET /vendor/orders/{id}` |
| Delivery app | `GET /delivery-partner/active-job`; driver mode: `GET /driver/trips/active` |
| Admin panel | `GET /admin/orders/{id}`, `GET /admin/orders` (board); rides: `GET /admin/rides/{id}` |

All of them must report the same status, and the order total must match across customer, vendor and database.

| Journey | Steps verified | Extra checks |
|---|---|---|
| Food, COD | PENDING → ACCEPTED → PREPARING → READY → (offer listed in delivery app, accepted) PARTNER_ASSIGNED → PICKED_UP → OUT_FOR_DELIVERY → ARRIVED → customer reads OTP, wrong OTP refused, cash confirmed → DELIVERED | Stored history is exactly the 9 states, once each. The customer and vendor timelines match it. Each status change is broadcast once, in order, with an unbroken `previous_status` chain, on the customer, admin, vendor and partner channels. `order.new` reaches the vendor and the offer is pushed to the partner. Inbox (read through `GET /notifications`) holds placed, accepted, preparing, ready, partner assigned, out for delivery and delivered for the customer, new order for the vendor, and assigned and completed for the partner, each exactly once. The partner is free again afterwards |
| Grocery, COD, instant | PENDING → ACCEPTED (dispatch starts) → PICKING → PARTNER_ASSIGNED → packing → packed → ready (the order stays PARTNER_ASSIGNED for all four actors while the stages are stamped) → PICKED_UP → … → DELIVERED with OTP | History is the 11 recorded stages. Broadcasts match the history except the partner-held stages, which change no status. Notifications as for food |
| Ride, cash | REQUESTING → (request listed in driver app, accepted) DRIVER_ASSIGNED → DRIVER_ARRIVING → DRIVER_ARRIVED → wrong start OTP refused → IN_PROGRESS → cash collected and settled → COMPLETED | The ride history seen by admin equals the stored history. Each transition is broadcast once and in order. The rider's inbox has accepted, arriving, arrived, started and completed. Payment is PAID and the driver is released |
| Isolation (negative) | — | Another customer gets 404 on the order. Another vendor gets 404 reading or accepting it. A customer token gets 403 on the admin API. A second partner cannot accept someone else's offer or move the order. The vendor cannot jump the order to DELIVERED (422). Every actor still sees PARTNER_ASSIGNED afterwards |

Realtime events are captured with `Event::fake` at the broadcast boundary, so the test proves *what* is published and *to which channels*. Delivery over a live Reverb socket to a device is covered by channel-authorisation tests (`Realtime/RealtimeChannelsTest`) and must be checked on devices (see §6).

## 3. Functional coverage by §8.4 item

| §8.4 item | Status | Evidence |
|---|---|---|
| Functional, API, order, grocery, ride, role-based access, location/tracking, regression | Pass | 1,659-test suite, about 150 feature files. Mapping in `TEST_PLAN.md` §5 |
| Authentication | Pass | OTP, password reset, Google, token refresh/expiry, phone binding, throttles |
| Payment | Pass against the mock gateway | Razorpay initiate → verify → webhook, refunds, wallet, settlements, journal. The go-live check refuses the mock gateway in production. A real-key run is still to be done (§6) |
| Notification | Pass for inbox and push payload | Push providers (Expo, FCM v1) are tested with faked HTTP. Delivery to devices is still to be checked (§6) |
| UI | Pass | 34 mobile screen tests + 3 admin route tests. The web panels typecheck |
| Cross-app consistency | Pass | §2 |
| Performance | Pass | §4 |

## 4. Load test

**Script:** `backend/tests/load/customer-api.js` (procedure in `backend/tests/load/README.md`; fixtures from `prepare-fixtures.php`).

**Environment:** Apple M4 Pro (12 cores, 24 GB), PHP 8.5.4 with opcache, PHP-FPM `pm = static` with 16 children behind Apache 2.4 `mod_proxy_fcgi`, MySQL 9.6 (local, default settings), database cache store, `QUEUE_CONNECTION=sync`, mock third parties. Data: the full demo seed (3 Jaipur zones, 13 outlets, 123 products, fleet) plus 100 load-test customers. k6 2.4.0 on the same machine. The machine was shared with other build and test jobs (load average 8–10), so these numbers are a conservative single-node baseline, not a capacity figure.

**Scenarios:** *browse* runs 11 customer read calls per iteration with 1–2 s think time. *checkout* clears the cart, adds an item, places a COD order with an `Idempotency-Key` and reads the order back. *staff* rotates through vendor order queue + detail, delivery-app offers + active job (partner and driver), and admin dashboard + order board + detail, with 2–3 s polling.

**Thresholds:** HTTP errors < 1 %, business errors (`success !== true`) < 1 %, p95 < 800 ms for browse, < 1 500 ms for checkout and < 1 000 ms for staff screens.

### Results

| Profile | VUs (browse / checkout / staff) | Requests | Throughput | Orders placed | Error rate | p50 | p95 | p99 |
|---|---|---|---|---|---|---|---|---|
| Baseline | 20 / 5 / 4 | 11,188 | 123 req/s | 193 | **0.00 %** | 10.6 ms | 22.0 ms | 29.6 ms |
| Stress | 60 / 15 / 8 | 32,777 | 360 req/s | 571 | **0.00 %** | 10.9 ms | 32.6 ms | 85.8 ms |

Per flow, at the stress profile: browse p95 29 ms, checkout p95 66 ms, staff p95 62 ms. Every threshold passed in both profiles.

| Endpoint (stress profile) | p50 ms | p95 ms | p99 ms |
|---|---|---|---|
| `GET /app-config` | 8.4 | 22.7 | 72.0 |
| `GET /discovery/home` | 20.9 | 49.4 | 127.3 |
| `GET /food/restaurants` | 10.5 | 25.7 | 74.4 |
| `GET /food/restaurants/{id}` | 10.7 | 23.6 | 73.6 |
| `GET /food/restaurants/{id}/menu` | 9.9 | 21.6 | 58.4 |
| `GET /grocery/stores` | 11.2 | 24.4 | 60.9 |
| `GET /grocery/stores/{id}/products` | 7.8 | 15.9 | 39.5 |
| `GET /discovery/search` | 16.3 | 37.4 | 108.1 |
| `GET /cart` | 8.3 | 17.7 | 54.1 |
| `GET /orders` | 14.1 | 33.6 | 84.3 |
| `POST /cart/items` | 16.7 | 60.4 | 150.2 |
| **`POST /orders` (COD placement)** | **29.0** | **101.3** | **173.4** |
| `GET /vendor/orders` | 24.2 | 74.3 | 196.4 |
| `GET /delivery-partner/incoming-orders` | 10.5 | 26.3 | 51.3 |
| `GET /driver/incoming-requests` | 11.3 | 38.3 | 56.6 |
| `GET /admin/dashboard` | 41.3 | 116.4 | 150.2 |
| `GET /admin/orders` | 21.9 | 128.5 | 152.9 |

Data integrity under load: the orders table grew by exactly the number of `201` responses (2,028 → 2,776 = 193 + 555 across the two recorded runs), so no order was duplicated or lost.

### Other runs and findings

- **Stress, three runs in total.** A run without the staff scenario (60 / 15 / 0) also finished with 0.00 % errors at 361 req/s, p95 23 ms. One of the three runs (60 / 15 / 8) hit a transient stall: 6 of 31,884 requests failed (0.02 %, connection reset on `DELETE /cart`), and a handful of requests waited 28–250 s. It still passed every threshold but ran 564 s instead of 91 s. The same profile repeated straight afterwards was clean (the table above). No PHP, FPM or MySQL error was logged. This points to resource contention on the shared machine rather than the application, but it should be re-checked on staging (§6).
- **FastCGI connection reuse must stay off.** With Apache `enablereuse=on`, idle proxy connections pinned FPM children and 9 requests timed out at 60 s (0.03 %). Turning reuse off removed the timeouts. This is noted in the load README for whoever configures production.
- **`php artisan serve` is not a benchmark target.** Under the stress profile the built-in server held some connections for 5–8 minutes (p99 0.4 s, max 516 s), although no request failed. All recorded numbers above come from PHP-FPM.

## 5. Defects found in this cycle

No application defect was found by the new tests. The cross-app, UI and load runs passed on first execution once the fixtures matched the app's existing rules: a partner location jump is rejected unless it is physically plausible, and a driver must be inside the ride's pickup zone. Both rules behaved as designed.

Fixed on 2026-11-20 (each with a regression test):

- Existing products kept their pre-markup price until an operator ran the re-price by hand. The catalogue is now re-priced on deploy (migration `2026_11_25_090000`) and whenever a markup rate, switch or vendor override changes; saving a product always prices it with the current markup.
- Customer prices could show paise (grocery MRP with paise, admin-priced dark-store items, markup switched off, legacy option values). Every customer price is now a whole rupee.
- The food category rail listed categories with no restaurant at the customer's location, and seeded placeholder images. It is now limited to categories served there, with a dish photo as fallback.
- The "other issue" vendor penalty rule charged ₹0 automatically; it now defaults to ₹50 (editable in Penalty rules).
- Customer self-service changes (profile, mobile, email, photo, account deletion) and admin role changes were missing from the customer's History tab.

## 6. Known limitations and what still needs a device or client keys

| Item | Why not covered here | How to close |
|---|---|---|
| Push delivery to phones (FCM/APNs) | Needs the client's Firebase project and APNs key. Payloads and audience are tested against faked HTTP | Add keys, install EAS builds, then trigger each lifecycle event and confirm the notification arrives on Android and iOS, with the app in foreground, background and killed |
| Background GPS and live tracking on a moving device | The server side of a moving partner is now covered: an automated simulated drive (`PartnerTripSimulationTest`) and a scripted GPS trip over HTTP and a real Reverb socket (§8). What only real hardware shows is the phone side: OS background-location rules, battery optimisation and GPS quality | Drive a real delivery and a real ride with the delivery app in the background; watch the customer tracking map and the admin live board. For a demo without driving, run `scripts/simulate-trip.mjs` with test accounts (§8) |
| Realtime socket delivery to apps | The PHPUnit tests fake the broadcaster at the publish boundary. Socket delivery was checked with `scripts/simulate-trip.mjs` against a local Reverb (§8). On production (2026-11-20) a socket sending the Origin a React Native WebSocket sends (`https://vooket-api.sabnode.com`) was first refused with `4009 Origin not allowed`; after adding the API host to `REVERB_ALLOWED_ORIGINS` (and making `config/reverb.php` always add it, `ReverbConfigurationTest`) it gets `pusher:connection_established`, a server-side `Broadcast` reached it over `wss://vooket-api.sabnode.com`, and an unlisted origin is still refused. All three `eas.json` profiles now carry the sabnode API URL and the Reverb key/host/port/scheme. Earlier demo APKs had no `EXPO_PUBLIC_REVERB_*` settings and pointed at an older backend, so they poll | Build the preview APKs from this branch, open a tracked order on a phone and confirm that status and the partner marker update without a refresh |
| Real payments, SMS OTP, e-mail, AI | Coded against provider interfaces and tested with mocks. The client's Razorpay, MSG91, SMTP and AI keys are not available | Staging run with test-mode keys; `php artisan go-live:check` must pass |
| Recorded four-app run on devices | The same journey is automated at the API level (§2). A screen recording needs four devices or emulators | Record the food journey in `TEST_PLAN.md` §6 on customer, vendor and delivery apps plus the admin panel |
| Write-once finance triggers | Closed in this cycle: run on MySQL 9.6 locally (26/26 pass) and added to CI as the `backend-mysql` job (§7) | Check that the production database user may create triggers (the migration logs a warning and keeps the model guards if it may not) |
| Load capacity | Single laptop node shared with other jobs. No CDN, Redis cache or queue workers in the loop | Repeat the k6 profiles against staging with production-like PHP-FPM, Redis and queue workers, and raise the VU counts until a threshold breaks |
| iOS UI | Jest screen tests are platform-neutral. No iOS simulator run in this cycle | Smoke the three apps on an iOS simulator or TestFlight build |

## 7. Finance immutability (§8.2)

**What is guarded.** Payments, refunds, payouts and settlements use `GuardsFinancialRecord`; settlement items, payment transactions and the status log use `WriteOnceRecord`.

- **Amounts are write-once.** A money column may go from NULL to a value once and never change after that (`amount`, `amount_paise` and `currency` on payments; `amount` and `currency` on refunds and payouts; every total on settlements). A settlement's running totals move only when `recalculateTotals()` re-derives them from its immutable items and payout links.
- **Corrections are new entries.** When an order is re-finalized with a different amount, `CommissionService` books an `order_adjustment` settlement line for the difference. It no longer edits the original line, which replaces the old `updateOrCreate` at `CommissionService:296`.
- **Status changes are checked and logged.** A status changes only through `transitionStatus()`, which the payment, refund, payout and settlement services call. It checks the model's transition map and writes a `financial_status_logs` row with from, to, reason, actor and context in the same save. A plain `update(['status' => …])` is refused, and so is a bulk query-builder write. Each record's initial status is logged as well.
- **No deletes.** Model deletes are refused. On MySQL, triggers also refuse raw-SQL edits of recorded amounts and all deletes. `finance:reset` uses TRUNCATE. In production it needs `--allow-production` and the operator must type the database name interactively.

**Runs.**

| Test class | SQLite | MySQL 9.6 (local, throwaway server) |
|---|---|---|
| `FinancialRecordGuardsTest` | 9 pass, 1 skipped (trigger case) | **10/10 pass**, 90 assertions |
| `WriteOnceFinanceRecordsTest` | 10 pass, 1 skipped (trigger case) | **11/11 pass**, 58 assertions |
| `FinanceResetCommandTest` | 5/5 pass | 5/5 pass |

The MySQL run used `DB_CONNECTION=mysql vendor/bin/phpunit --filter '…' --fail-on-skipped`. CI repeats it in the `backend-mysql` job (`.github/workflows/ci.yml`, MySQL 8.4 service), so the trigger cases run on every push and are no longer skipped.

## 8. Location and tracking (§8.4)

**Automated simulated drive.** `backend/tests/Feature/PartnerTripSimulationTest.php` has 2 tests and 115 assertions. They pass on SQLite and on MySQL.

- **Full trip.** The partner's order goes PARTNER_ASSIGNED → PICKED_UP → OUT_FOR_DELIVERY. The partner then sends 8 GPS pings along the restaurant-to-customer route, one every 40 s at about 55 km/h, through `POST /delivery-partner/location`. After each ping the test reads the customer's `GET /orders/{id}/tracking` and asserts that:
  - the marker is at the exact position just sent and is not stale;
  - the ETA is an integer that never goes up;
  - the remaining route distance strictly shrinks.
  It also asserts two broadcasts per ping: a `location` event on `private-order.{id}` and a full `LOCATION_UPDATED` snapshot on `private-orders.{id}` that carries the same ETA the API returns. After `arrived` the ETA is 0. After `delivered` tracking switches off and the ETA is null.
- **GPS glitch mid-trip.** A fix more than 300 km away, sent 40 s after the last one, is rejected with 422. It is not stored and never broadcast to the customer, and the next valid ping is accepted.

The wider location set (`OrderLiveTrackingTest`, `PartnerLocationPlausibilityTest`, `DeliveryEtaQuoteTest`, `Realtime/*`) passes with 39 tests and 286 assertions. One test in `DeliveryEtaQuoteTest` depended on the time of day: it failed after 22:00 because a restaurant with no saved hours falls back to 09:00–22:00. Its clock is now pinned inside opening hours.

**Scripted GPS trip for demos: `scripts/simulate-trip.mjs`.** It needs Node 22 and no npm install, and `--help` documents every option. It logs in the partner and, optionally, the customer, then finds the partner's active job. It can post `picked_up` and `out_for_delivery` (`--advance`). It then drives from the partner's stored position to the drop-off, following the road polyline from the tracking API when there is one. Speed and ping interval are configurable and stay inside the server's plausible-speed and minimum-interval guards. After each ping it prints the customer's marker, ETA and remaining distance. It also subscribes to `private-orders.{id}` and `private-order.{id}` over Reverb (Pusher protocol, authorised through `POST /api/v1/broadcasting/auth`) and counts the pushes. Sending pings to a non-local API requires `--yes`, and `--dry-run` only prints the planned waypoints.

```
PARTNER_PHONE=… PARTNER_PASSWORD=… CUSTOMER_PHONE=… CUSTOMER_PASSWORD=… \
  node scripts/simulate-trip.mjs --advance --yes            # live: https://vooket-api.sabnode.com/api/v1
node scripts/simulate-trip.mjs --api http://127.0.0.1:8000/api/v1 --ws ws://127.0.0.1:8080 --advance
```

Recorded run on 2026-11-18. The setup was a local API (`php artisan serve`, MySQL 9.6, mock maps), a local `php artisan reverb:start`, and one food order assigned to a test partner, at 140 km/h with a ping every 3 s:

| Check | Result |
|---|---|
| Status advance | `picked_up` 200, `out_for_delivery` 200, `arrived` 200 |
| Pings | **45/45 accepted** over 5.18 km |
| Customer marker | Matched every ping exactly |
| ETA / remaining distance | 16 → 15 → … → 5 → 2 min and 6.73 → 6.14 → … → 2.04 → 0.68 km. They step down every ~30 s because the route and ETA are cached for `route_recalc_interval_seconds`. ETA 0 after `arrived` |
| Realtime | Subscribed to both private channels. **45 `LOCATION_UPDATED` + 45 `location` pushes received**, plus the `ORDER_UPDATED` / `order.status` pushes for `arrived`. The tracking payload reports `source: realtime` |

Against production, the script's socket step was checked only up to the handshake: `wss://vooket-api.sabnode.com/app/<key>` returns `pusher:connection_established` for an allowed origin (`--origin`, default `https://vooket.sabnode.com`) and `4009 Origin not allowed` otherwise. No pings were sent to production, because that needs test partner and customer accounts there and moves a real partner record.

**Still device-only:** background location on Android and iOS, battery optimisation, real GPS noise while moving, and the apps' own socket clients on a phone. The `eas.json` preview/production profiles now set `EXPO_PUBLIC_REVERB_*` for `vooket-api.sabnode.com`, and production Reverb accepts the apps' Origin (see §6), so APKs built from this branch use realtime; earlier APKs poll. See §6.
