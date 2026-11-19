# Vooket Test Plan

Proposal reference: §8.4 *Testing & quality assurance* and §9.1 *Testing & bug fixing*.
Results of the last execution are in [`TEST_REPORT.md`](TEST_REPORT.md).

## 1. Scope

| In scope | Notes |
|---|---|
| Backend API (`backend/`, Laravel) | Every customer, vendor, delivery-partner, driver and admin endpoint under `/api/v1` |
| Customer app (`customer-app-optimized/`, Expo) | Food, grocery, ride, cart/checkout, tracking, account |
| Vendor app (`vendor-app/`, Expo) | Order queue, accept / prepare / ready, grocery picking & packing, catalogue, earnings |
| Delivery app (`delivery-app/`, Expo) | Partner mode (offers, pickup, OTP handover, cash) and driver mode (ride offers, trip, OTP start, cash) |
| Web panels (`admin-web/`, `vendor-web/`, `partner-web/`) | Admin operations, reporting, settings, manual dispatch |
| Realtime (Reverb / private channels), push and in-app notifications | Channel authorisation, event payloads, inbox rows |
| Payments, OTP, maps, e-mail, AI | Coded against provider interfaces; exercised against mock providers until the client's keys are configured |

Out of scope: store review and publishing (client-owned accounts), penetration testing, load beyond a single-node baseline, and the client's own third-party accounts (Razorpay, MSG91, Firebase/APNs, SMTP, AI provider).

## 2. Environments

| Environment | Used for | Data |
|---|---|---|
| **Unit / feature (CI)** | PHPUnit suite on every push (`.github/workflows/ci.yml`) | SQLite in-memory, `THIRD_PARTY_MODE=mock`, queue `sync`, broadcasts faked |
| **Local integration** | Manual and scripted end-to-end runs, k6 load test | MySQL 8/9 seeded with `php artisan migrate:fresh --seed` + `zone-delivery-configs:backfill` (Jaipur demo zones, vendors, fleet) |
| **Device / emulator** | Mobile UI checks, push delivery, background GPS | Android emulator / physical Android + iOS devices with an Expo dev or EAS build pointing at a staging API |
| **Staging (client)** | Go-live rehearsal with real keys | Client's Razorpay test mode, MSG91 sandbox, Firebase project; `php artisan go-live:check` must pass |

## 3. Test types

| Type | Tooling | Where it lives |
|---|---|---|
| Unit | PHPUnit | `backend/tests/Unit` (state machine, money, integration config, URL guards) |
| Feature / API | PHPUnit HTTP tests (`postJson`, `getJson`, Sanctum) | `backend/tests/Feature` (≈150 files) |
| Cross-app end-to-end | PHPUnit, all four actors through the real HTTP API | `backend/tests/Feature/CrossAppConsistencyTest.php` |
| UI (component / screen) | Jest + React Native Testing Library (mobile), TypeScript build + lint (web) | `customer-app-optimized/__tests__`, `vendor-app`, `delivery-app` (`npm test`); web: `npx tsc -b`, `npx vite build`, ESLint |
| Static checks | `tsc --noEmit` / `tsc -b`, ESLint, Laravel Pint | Each app; CI |
| Load / performance | k6 | `backend/tests/load/customer-api.js` (+ `prepare-fixtures.php`, `README.md`) |
| Manual exploratory | Device run-through of the scripted journeys in §6 | Recorded in `TEST_REPORT.md` |

## 4. Entry and exit criteria

**Entry** (a build is testable when):
- `composer install` and `npm ci` succeed for every app; migrations run on an empty database.
- The seeded demo data loads (`migrate:fresh --seed`) and every zone has delivery pricing (`zone-delivery-configs:backfill`).
- The feature under test is merged to the release branch with its own PHPUnit tests.

**Exit** (a release is shippable when):
- The full backend suite passes (0 failures, 0 errors). Skipped tests must be listed with a reason.
- `CrossAppConsistencyTest` passes: food, grocery and ride journeys show the same state to every actor at every step.
- Every Expo app and web panel typechecks; every web panel builds.
- Mobile UI tests pass where present.
- The k6 baseline run passes its thresholds: HTTP error rate < 1 %, business error rate < 1 %, read p95 < 800 ms, checkout p95 < 1 500 ms.
- No open defect of severity *critical* or *high*. Known limitations are documented in `TEST_REPORT.md`.
- On staging with client keys: `php artisan go-live:check` passes and one real payment, OTP SMS and push notification are verified on a device.

## 5. Mapping to proposal §8.4

| §8.4 item | How it is tested | Main evidence |
|---|---|---|
| Functional testing | Feature tests per module and admin operation | `backend/tests/Feature/*` |
| UI testing | Jest + RNTL screen tests (customer app: home, login, cart/checkout; vendor and delivery apps where present); web panels typecheck + build; device run-through | `customer-app-optimized/__tests__/*`, CI `Web` job |
| API testing | Every endpoint is exercised over HTTP with validation, auth and error-shape assertions | `ApiExceptionSafetyTest`, module feature tests |
| Authentication testing | OTP, password, Google sign-in, token refresh/expiry, phone binding, account deletion, throttles | `AuthHardeningTest`, `IdentitySecurityHardeningTest`, `GoogleAuthTest`, `PasswordResetTest`, `AuthPhoneBindingAndAccountDeletionTest` |
| Payment testing | Razorpay flow against the mock gateway (initiate → verify → webhook), refunds, wallet, settlements, journal; go-live guard refuses mock in production | `OrderPaymentGatewayTest`, `RidePaymentFlowTest`, `Refund*Test`, `Wallet*Test`, `JournalServiceTest`, `GoLiveHygieneTest` |
| Order flow testing | Placement, idempotency, state machine, vendor and partner transitions, cancellation | `OrderRulesTest`, `OrderIdempotency*Test`, `VendorOrderFlowTest`, `OrderStateMachineTest`, `CrossAppConsistencyTest` |
| Grocery flow testing | Stock reservation, picking/packing, scheduled slots, batching, dark stores | `Grocery*Test`, `InventoryReservationLifecycleTest`, `DarkStore*Test`, `CrossAppConsistencyTest` |
| Ride flow testing | Estimate, booking, offers, OTP start, cash/online/wallet payment, SOS, state integrity | `RideBookingTest`, `RideStateIntegrityTest`, `RidePaymentFlowTest`, `RideSosIncidentTest`, `CrossAppConsistencyTest` |
| Role-based access testing | Each role is denied other roles' endpoints and other tenants' records | `DeliveryPartnerAuthorizationTest`, `KycDocumentSecurityTest`, `AdminManagementTest`, `CrossAppConsistencyTest::test_an_actor_cannot_read_or_move_a_job_that_is_not_theirs` |
| Notification testing | Inbox rows and push payloads per lifecycle event and audience; preferences; provider adapters (Expo, FCM v1) | `Notifications/*`, `NotificationInboxAudienceTest`, `PushTokensTest`, `CrossAppConsistencyTest` |
| Location / tracking testing | Partner/driver location plausibility, live tracking payloads, ETA, zones, realtime channel auth | `OrderLiveTrackingTest`, `PartnerLocationPlausibilityTest`, `Realtime/*`, `ZoneDeliveryConfigurationTest` |
| Regression testing | Full suite on every push in CI; every fixed defect gets a test | `.github/workflows/ci.yml` |
| Bug fixing | Defects found in review waves are fixed with a covering test | git history (`Review pass: fix … verified defects`) |
| Basic performance validation | k6 load test of customer reads and checkout; per-endpoint p50/p95 | `backend/tests/load/*`, `TEST_REPORT.md` §4 |
| Cross-application consistency | One food, one grocery order and one ride driven end to end through the HTTP API as customer, vendor, partner/driver and admin; every actor's endpoint is read after every step and must agree on status and amount; status history, inbox notifications and realtime broadcasts must describe the same sequence | `CrossAppConsistencyTest` |

## 6. Scripted end-to-end journeys

These are automated in `CrossAppConsistencyTest` and repeated manually on devices before a release.

1. **Food (COD)**: customer adds to cart and places the order → vendor accepts, prepares, marks ready → partner receives the offer and accepts → picks up → out for delivery → arrives → customer reads the OTP → partner confirms cash and verifies the OTP → delivered. Admin board checked after every step.
2. **Grocery (COD, instant)**: customer orders → vendor accepts (dispatch starts) → picking → partner accepts → packing → packed → ready → pickup → delivery with OTP. The order stays *Partner assigned* for everyone while the store finishes packing.
3. **Ride (cash)**: customer books → driver sees and accepts the request → arriving → arrived (at pickup) → customer reads the start OTP, a wrong OTP is refused → trip in progress → cash collected and settled → completed. Admin ride view and history checked after every step.
4. **Isolation**: another customer, another vendor, a non-admin and a partner without the offer cannot read or move the job.

## 7. Defect management

Severity: *critical* (money, data leak, crash on a core flow), *high* (core flow blocked, wrong state shown to an actor), *medium* (secondary flow, workaround exists), *low* (cosmetic). Every fix lands with a regression test; critical/high fixes are re-verified by the end-to-end journeys.
