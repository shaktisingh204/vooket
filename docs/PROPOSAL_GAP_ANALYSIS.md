# Vooket / "SuperBasket" codebase vs Waplia AI Super App Proposal v2: consolidated analysis

## 1. Executive verdict

- **The backend is the strongest part, but it cannot handle real money or personal data yet.** It is a real Laravel 13 API (about 45k LOC, 93 models, 77 migrations, 839 test methods). It has priced carts, zone pricing, sequential dispatch, ride matching, Razorpay, wallets and a double-entry journal. Critical authorization and state-machine bugs make it unsafe for live money and PII as committed.
- **The customer app is the most complete deliverable.** It is about 75–80% of Section 3 (`customer-app-optimized/`, Expo 54). Food, grocery and ride flows are all wired to the live API. Missing: push notifications, account deletion (blocks the App Store), wallet top-up (broken), reorder (broken), settings, profile photo, ride receipt and AI.
- **The biggest contract gap is structural.** The proposal sells three mobile apps plus one web admin panel. The repo has one mobile app (customer, in two copies) and two **desktop web panels** (`vendor-web`, `partner-web`) for vendors and partners/drivers. Neither web panel builds. Neither can run background GPS or receive push notifications. This means about 40% of the payable scope (M3) is not delivered in the promised form.
- **Missing outright:** dark stores (no entity, role or staff anywhere), notifications (0 of 13 events in §7.2 fire), and AI. The AI endpoints are SQL heuristics; the food endpoint always returns 500, and Gemini is never called. The admin panel also lacks ride management, live boards and payment management (6.4).
- **Security exposure today:**
  - `backend/.env` (real `APP_KEY`) and 7 SQL dumps are committed to git. The dumps contain encrypted live integration credentials that the committed key very likely decrypts, plus personal-looking user rows.
  - Any logged-in user can trigger an admin refund that is credited to *their own* wallet.
  - Customers receive drivers' and vendors' Aadhaar, PAN and bank data.
  - Drivers receive the ride OTP before they accept, and can revive a cancelled ride to charge the customer's wallet.
- **Effort went to excluded scope.** The web customer portal is excluded by §10.3 but was built twice (~61k LOC). That accounts for about 41% of recent churn, while vendor-web and partner-web received 0 changed lines.
- **Deployment readiness is about zero.** CORS and every `.env.production` point at localhost. There is no Docker, CI, worker, Reverb or cron provisioning, no frontend tests and no runbook.
- **Bottom line:** M2 is achievable in about 3–5 weeks of hardening. M3 needs two new mobile apps, or a client-approved change to web/PWA, plus dark stores and admin modules. Do not invoice M2 or M3 as "complete" against the current code.

## 2. What the codebase actually is

| Component | Tech | Size | Maturity |
|---|---|---|---|
| `backend/` | Laravel 13.31, Sanctum 4, Reverb, custom RBAC, PHP 8.3 | ~45k LOC app + 5k migrations; 558-line `routes/api.php` | Real engine; serious security/state bugs; tests not runnable here (no `vendor/`) |
| `customer-app-optimized/` | Expo 54, RN 0.81.5, expo-router, React Query | ~39k LOC | **Canonical customer app**; real API, polling-based |
| `customer-app/` | Same | ~39k LOC | Obsolete duplicate; same bundle id `com.superbasket.customer` |
| `admin-web/` | React 18/Vite, 25 pages | ~14.3k LOC | Real API; builds; lint fails (14 errors); several dead or broken actions |
| `vendor-web/` | React/Vite, 12 pages | ~7.9k LOC | Functional web panel; **does not build** (firebase import) |
| `partner-web/` | React/Vite, delivery + driver roles | ~7.1k LOC | Functional web panel; **does not build**; foreground-only GPS |
| `customer-web/`, `customer-web-optimized/` | React/Vite | ~30k LOC each | **Excluded scope**; `customer-web` has 22 TS errors |
| Repo hygiene | — | 21.5k `node_modules` files, `dist*` bundles, `.env`s, SQL dumps tracked | 14 commits, all titled "updated code"; history before 2026-10-27 is missing |

All UI branding is "SuperBasket". The proposal makes the client responsible for branding.

## 3. Proposal compliance matrix

Status key: ✅ done · 🟡 partial · ❌ missing · 🔀 divergent (built as web, not mobile) · ➕ extra or out-of-scope.

### §2 Architecture and roles
| Requirement | Status | Evidence | Note |
|---|---|---|---|
| Customer mobile app (Food + Grocery + Ride) | ✅ | `customer-app-optimized/package.json`, `src/modules/{food,grocery,rides}` | Two copies exist |
| Vendor / Store mobile app | 🔀 | Only `customer-app*/app.json` are Expo apps; `vendor-web` is Vite, with no PWA manifest | Web only; not installable |
| Delivery/Driver mobile app | 🔀 | `partner-web/src/repositories/driver.ts`, `LocationSync.tsx:7,16` | Web; no background GPS |
| Web admin panel | ✅ | `admin-web/src/App.tsx:41-64`; `api.php:324` | See §6 |
| Single central backend | ✅ | `routes/api.php` `/api/v1` groups | CORS is localhost only |
| Common: auth | ✅ | `AuthService.php:28-170`; `sanctum.php:53` | Tokens never expire; unverified registration |
| Common: payments | 🟡 | `RazorpayProvider.php`; `PaymentService.php:46` | Ownership check is dead code |
| Common: notifications | ❌ | `PushNotificationService` has 0 callers | Everything polls |
| Common: maps / users / orders | 🟡 | `GeocodeController`; `RequeueDispatchCommand.php:31` | Order-state integrity broken |
| Separate vendor/delivery apps | 🔀 | `vendor-web/`, `partner-web/` | Mobile benefits not realised |
| Role: Customer | ✅ | `RideController.php:108` scoping | Refund route and webhook routes open to customers |
| Role: Restaurant / Grocery vendor | 🔀 | `api.php:491` `role:vendor` + `vendor_type` | Approval not enforced server-side |
| Role: Dark Store Operator | ❌ | `RolePermissionSeeder.php:15-29` | No entity, role or staff |
| Role: Delivery Partner / Ride Driver | 🔀 | `api.php:271,296` | Web client; a dual role needs an admin |
| Role: Admin | 🟡 | `api.php:324` `role:super_admin` only | Granular admin roles have no effect |

### §3 Customer app
| Requirement | Status | Evidence | Note |
|---|---|---|---|
| Mobile registration | 🟡 | `AuthController.php:77-87` | No OTP on password registration, which allows pre-account hijack |
| OTP verification | ✅ | `AuthService.php:44-131` | MSG91 drops the country code (`:57`, `Msg91OtpProvider.php:33`) |
| Login/logout | ✅ | `repositories/index.ts:564-593` | Google works on Android only |
| Account recovery | 🟡 | `ResetPasswordNotification.php:57-63` | Reset link opens the excluded web portal |
| Profile name/email | ✅ | `UserController.php:22-30` | Email changes are unverified |
| Profile mobile | 🟡 | `edit-profile.tsx:21-30` vs validator | Phone is silently dropped |
| Profile picture | ❌ | `edit-profile.tsx:46` | Backend `/profile/avatar` exists; the app never calls it |
| Saved addresses Home/Work | ✅ | `AddAddressSheet.tsx:15`; `api.php:166-167` | Map picker starts at a hardcoded Delhi location |
| Settings | ❌ | `profile.tsx:112-115` | Toasts only; Terms and Privacy are stubs too |
| Account deletion/management | ❌ | `profile.tsx:344`; `UserController.php:67-78` | Soft ban only; **store blocker** |
| Order / ride history | ✅ | `orders.tsx:94-99`; `OrderController.php:95-101` | — |
| Restaurant list/detail/search/menu | ✅ | `FoodController.php:20` | Vendor approval not checked |
| Item customisation | 🟡 | `ProductOptionService.php:241-366`; `CartController.php:98` | Variant price tampering; addons unvalidated |
| Cart, charges, taxes | ✅ | `OrderService.php:413-470` | No open/approved check |
| Coupons | ✅ | `CouponService.php` | Usage not released on cancel |
| Order placement | 🟡 | `cart.tsx:379-388` | No idempotency key; closed outlets still accept orders |
| Online payment | ✅ | `payments.ts:84-161` | Orders are not gated on payment |
| Confirmation and status | ✅ | `realtime.ts:5-28` | 5 s polling |
| Live delivery tracking | 🟡 | `/orders/{id}/tracking`; `LocationSync.tsx:7,16` | Partner pings every 45 s and freezes when busy |
| Reorder | ❌ | `OrderController.php:355-378`; `OrderService.php:62-69` | Orders the *current* cart, or fails |
| Ratings and reviews | 🟡 | `OrderController.php:380-427` | No partner rating; no review list |
| Food flow sequence | 🟡 | `OrderDispatchService.php:53-90`; `DeliveryPartnerController.php:453` | Partner can be assigned before the restaurant accepts |
| Store list/detail/products/pricing | ✅ | `GroceryController.php` | Slots and serviceability included |
| Live availability | 🟡 | `cards.tsx:866` | Manual boolean; stock never shown |
| Add to cart with stock validation | 🟡 | `CartController::addItem` | Stock checked only at checkout |
| Quantity/address/coupon | ✅ | `repositories/index.ts:210-238` | — |
| Grocery payment and placement (slots) | 🟡 | `DeliverySlotService.php:516-562` | No idempotency key; `substitution_preference` default fails its own enum |
| Grocery status/tracking/history/ratings | 🟡 | Polling | — |
| Grocery flow (picking → packing) | 🟡 | `OrderStateMachine.php:40-45`; vendor `orders.tsx:253-271` | Picking/packing are relabels; no dark store |
| Pickup/destination, map selection | ✅ | `ride-confirm-pickup.tsx:90-110` | Falls back to mock geocoding without a Google key |
| Estimated fare | ✅ | `RideService::estimateFare` | Ignores zone rules; no surge; straight-line fallback |
| Ride booking | 🟡 | `ride-confirm-pickup.tsx:128` | Payment hardcoded to `online` |
| Driver assignment/details | 🟡 | `RideController.php:106-119` | **Leaks driver KYC and bank data** |
| Ride status / live tracking | 🟡 | `ride-detail.tsx:218-226` | Polling; markers only, no route line |
| Navigation | 🟡 | `RouteMap.tsx:62-73` | Driver Navigate button always targets the pickup |
| Ride cancellation | ✅ | `RideService cancelRide` | Free even while IN_PROGRESS |
| Ride payment | 🟡 | `ride-confirm-pickup.tsx:128` | Online only |
| Ride receipt | ❌ | Only `/orders/{id}/invoice` (`api.php:191`) | Ride `tax_amount` not stored |
| Driver rating | ✅ | `RideController.php:262-292` | Rating id collides with order ids; tip ignored |
| Ride flow incl. OTP | 🟡 | `DriverController.php:488-505`; `RideController.php:212-250` | OTP has no guard; cancelled rides can be revived |
| Push notifications | ❌ | No `expo-notifications`; FCM uses the legacy endpoint | — |
| Payment integration | ✅ | `payments.ts`; `payments.tsx:27` stub | Saved-methods screen is a stub |
| Wallet and history | 🟡 | `WalletController.php:50-53` vs `index.ts:444` | Top-up always returns 422 |
| Coupons and offers | ✅ | `/coupons`, `/rides/promos` | No offer entity |
| Live tracking (3.5) | 🟡 | Polling | — |
| Customer support | 🟡 | `SupportRequestSheet`; `profile.tsx:110` | No ticket list; no general entry point |
| Search | ✅ | `/discovery/search` | SQL `LIKE` |
| Profile management | 🟡 | see above | — |
| AI recommendations in app | ❌ | `getMonthlySuggestions` never called; `DiscoveryController.php:78,83` | "Recommended" means featured; `recently_viewed` is always `[]` |

### §4 Vendor / Store app (vendor-web)
| Requirement | Status | Evidence | Note |
|---|---|---|---|
| Profile, business info, location | ✅ | `VendorController.php:32-152` | Web |
| Operating hours (restaurant) | 🟡 | `VendorController.php:63-73` | Not enforced at cart or order |
| Contact info | 🟡 | `VendorController.php:40-55` | Read-only after registration |
| Open/closed status | ❌ | `Admin/CatalogController.php:56`; `Vendor.php:107` | Admin only; outlets are created closed |
| Menu CRUD, pricing, images, availability | ✅ | `Vendor/ProductController.php:66-360` | — |
| Categories | ✅ | `api.php:499-511` | — |
| Customisation | ✅ | `ProductController.php:173-207` | Option groups |
| New-order notification | 🟡 | `OrderSoundWatcher.tsx` (8 s poll) | Tab must stay open; vendor channel unauthorized |
| Accept/reject, view | ✅ | `Vendor/OrderController.php:104-205` | No lock; PARTNER_ASSIGNED shows no actions |
| Preparing / ready | ✅ | `OrderController.php:153,199` | Self-delivery dead-ends |
| History, cancellation | ✅ | `orders.tsx:273` | No cancel alert |
| Order-wise earnings | ❌ | `EarningsController.php:21-73` | Aggregates only |
| Commission/settlement/history | 🟡 | `earnings.tsx` | Settlement figures carry money bugs H1/H2 |
| Store profile/location | ✅ | `VendorController.php:141` | Store fields not editable |
| Store hours | ❌ | `VendorController.php:67` (restaurant only) | — |
| Store availability toggle | ❌ | `CatalogController.php:112` | Admin only |
| Product management | ✅ | same routes | — |
| Inventory update | 🟡 | `ProductController.php:319-329` | **Each save resets `reserved_quantity` to 0, so delivery cannot complete** |
| In/out-of-stock | 🟡 | `ProductController.php:349-360` | Manual; not flipped automatically at 0 |
| Low-stock indication | 🟡 | `products.tsx:768-770` | Amber text only |
| Grocery order mgmt/alerts | 🟡 | same as food | — |
| Picking / packing status | 🔀 | `orders.tsx:232-271` | Cosmetic relabels |
| Ready for pickup/history | ✅ | — | ASAP orders dispatch on accept |
| Dark store: create/manage, location, inventory, staff | ❌ | 0 grep hits; `stores.tsx:42-44` dead button; `User.php:127` hasOne vendor | — |
| Dark store status, order monitoring | 🟡 | generic store toggle and order list | — |
| Vendor cancel/status alerts (7.2) | ❌ | `useNotificationSound.ts` | — |
| Delivery slots, vendor coupons, manual assign, impersonation | ➕ | `api.php:530-552` | Not in the proposal |

### §5 Delivery/Driver app (partner-web)
| Requirement | Status | Evidence | Note |
|---|---|---|---|
| One app, two roles | 🔀 | `authStore.ts:26-35,85-98`; `AuthService.php:178-186` | Web; a dual role needs an admin |
| Partner registration | 🟡 | `PartnerAuthController.php:21-104` | No OTP; KYC in plaintext and in localStorage |
| Login | 🟡 | `auth.ts:29-30` | Email only |
| Profile/vehicle | ✅ | `DeliveryPartnerController.php:48-144` | — |
| Verification/account status | 🟡 | `App.tsx:20-31`; `application-status.tsx:37-47` | Pending users cannot upload documents; resubmit sends `{}` |
| Online/offline | 🟡 | `PartnerLocationService.php:33-46` | Time-blind 1.5 km jump check can lock partners offline |
| Dispatch/eligibility | ✅ | `OrderDispatchService` | Accept bypasses the state machine; one service type per partner |
| New request alert | 🟡 | `RequestQueue.tsx:176-189` | 15 s poll vs 45 s offer |
| Request details, accept/reject | ✅ | `RequestQueue.tsx:237-310` | Failed decline still shows a success toast; PII sent before accept |
| Pickup navigation | 🟡 | `RouteMap.tsx:62-73` | External link |
| Pickup confirmation | 🟡 | `DeliveryService::markPickedUp` | Self-declared; partner can pick up before the restaurant accepts |
| Customer info | ✅ | `ActiveJob.tsx:721,744` | — |
| Navigate to customer | 🟡 | `RouteMap.tsx:67` | Targets the store |
| Live location | 🟡 | `LocationSync.tsx:7,16` | 45 s foreground; stops when busy |
| Delivery completion | ✅ | `ActiveJob.tsx:555-635` | OTP is never SMSed; COD needs a pre-funded wallet (`DeliveryService.php:400-416`) |
| Partner earnings | ✅ | `DeliveryPartnerController.php:979-1058` | Payouts are manual |
| Driver registration/profile | 🟡 | same | Same gaps |
| Driver verification | 🟡 | `DriverController.php:104` vs NOT NULL `vehicle_id` | **Driver document upload always fails with 500** |
| Vehicle info | ✅ | Flat driver columns | `vehicles` table never populated |
| Driver availability | 🟡 | `DriverController.php:148-216` | Offline does not expire offers; location unthrottled |
| Incoming ride request | 🟡 | `RequestQueue.tsx:69-168` | No sound or countdown; OTP leaked; no `is_busy` check on accept |
| Navigate to pickup | ✅ | `ActiveJob.tsx:190` | — |
| Customer OTP pickup | 🟡 | `DriverController.php:471-518` | Security value is nil |
| Start trip | ✅ | `:506-511` | — |
| Live trip tracking | 🟡 | no ride broadcast | — |
| Navigate to destination | ❌ | `RouteMap.tsx:67` | — |
| Complete trip | 🟡 | `RideService.php:672-680` | Cash rides need a pre-funded wallet |
| Ride earnings | 🟡 | `DriverController.php:520-551` | No per-ride list |
| OTP auth (5.3) | 🟡 | — | Not in the partner client |
| Document verification | 🟡 | `SettingsController.php:300-316` | Public disk; any MIME; no per-document approval |
| Availability engine | 🟡 | eligibility services | — |
| Background location | ❌ | browser `setInterval` | — |
| Job handling | ✅ | dispatch services | Lazy expiry |
| Navigation launcher | 🟡 | target bug | — |
| Shared earnings views | ✅ | `earnings.tsx` | — |
| Notifications | ❌ | `lib/push.ts` never imported | — |
| Support | ❌ | none in `partner-web/src` | — |
| Shared components | ✅ | role branching | — |
| Grocery batching; partner prepaid wallet | ➕ | `GroceryBatchService`; `AddMoneyModal.tsx` | The wallet blocks new partners |

### §6 Admin panel
| Requirement | Status | Evidence | Note |
|---|---|---|---|
| Web admin app | ✅ | `App.tsx:41-64` | — |
| Audit trail | 🟡 | AuditService used by about 6 modules; no viewer route | Bans, roles, refunds, approvals not audited |
| Customers count | 🟡 | `DashboardController.php:25` | Counts all users |
| Restaurants/stores/partners/drivers counts | 🟡 | `:30-35` | Returned but never rendered |
| Dark store count | ❌ | — | — |
| Food/grocery/ride split | ❌ | `:24-45` | No rides at all |
| Revenue and commission | ✅ | `:39-55` | N+1 queries; reversal filter is wrong |
| Pending issues | 🟡 | vendors only | — |
| Operational stats | 🟡 | `?focus` link is dead | — |
| Live boards | ❌ | — | "Connected" dot is hardcoded |
| Customer view/search | ✅ | `UserManagementController.php:15-56` | — |
| Customer profile/history | ❌ | `usersApi.get` unused | — |
| Customer status | 🟡 | `users.tsx:29-31` | **Ban returns 422** |
| Complaints/support | 🟡 | `support-tickets.tsx` | No status change |
| Restaurant add/edit | ❌ | `restaurants.tsx:41-43` dead button | — |
| Restaurant approve | 🟡 | `VendorManagementController.php:95-166` | Header reads "Delivery Partners"; relative KYC links |
| Restaurant status | ✅ | `CatalogController.php:53` | — |
| Restaurant orders/performance | ❌ | — | — |
| Store add | ❌ | `stores.tsx:41-43` | — |
| Store approve/status/info | 🟡 | `:131` | **Grocery commission forced to 0%** |
| Store products/inventory | 🟡 | `CatalogController.php:132-165` | No stock view |
| Store orders | 🟡 | global filter | — |
| Dark store management | ❌ | — | — |
| Partner add | ❌ | — | — |
| Partner verification | 🟡 | `SettingsController.php:376-386` | Documents JSON *is* returned (no `$hidden`); links break across origins |
| Partner availability | 🔀 | `delivery-partners.tsx:243-250` | Dropdown overwrites the approval `status` column |
| Partner history/earnings | ❌ | — | — |
| Driver verification | 🟡 | `riders.tsx:228` | **Verify returns 422**; documents always empty |
| Driver vehicles | 🟡 | `Driver.php:15-19` | — |
| Driver status | 🔀 | `riders.tsx:213-219` | Same status-column bug |
| Driver rides/earnings | ❌ | — | — |
| Food orders list/detail | ✅ | `OrderManagementController.php:30-197` | Loads every order and ride into memory |
| Order status monitoring | 🟡 | `orders.tsx:22-30` | No ACCEPTED; DELIVERED/CANCELLED not filterable |
| Cancellations | 🟡 | `:411-416` | PARTNER_ASSIGNED orders cannot be cancelled |
| Refunds | 🟡 | `admin.ts:420` → 404 | — |
| Order history | ✅ | — | — |
| Grocery orders | ✅ | — | — |
| Picking/packing visibility | ❌ | `orders.tsx:22-30` | — |
| Grocery cancel/refund | 🟡 | `adjust-items` has no UI | — |
| Ride management | 🟡 | `orders.tsx:314-316` | Read-only; ids collide with orders |
| Ride cancel/issues | ❌ | — | — |
| Restaurant/grocery commission | 🟡 | `vendors.tsx:203`; `CommissionService.php:107-121` | Rate frozen at approval; grocery 0% |
| Delivery charges | ✅ | `DeliveryFeeService.php:31-45` | DeliveryFeeRule toggle is cosmetic |
| Ride fares | 🟡 | `RideService.php:53-59,1019-1031` | Zone and commission fields ignored |
| Partner earnings config | 🟡 | zone config | — |
| Platform commission | ✅ | Settings page | Saves are non-transactional |
| Settlement info | 🟡 | payouts only | — |
| Coupons | 🟡 | `coupons.tsx:106-110` | Targeting fields have no UI |
| Offers | 🟡 | banners + coupons | — |
| Taxes | 🟡 | `TaxRule` unused | — |
| Payments list, failed payments | ❌ | no route | — |
| Transaction status | 🟡 | per order only | — |
| Refund status | 🟡 | `/admin/refunds` has no UI | — |
| Settlement records | 🟡 | payouts | — |
| Methods (UPI/cards) | ✅ | Razorpay | — |
| Impersonation, webhooks, integrations, flags | ➕ | `api.php:362` | Feature flags are never read |

### §7–§10 Platform
| Requirement | Status | Evidence | Note |
|---|---|---|---|
| 7.1 Food recs | 🟡 | `AiRecommendationService.php:14-34` | TypeError, always 500 |
| 7.1 Grocery recs | 🟡 | `:36-54` | Heuristic; unused by clients |
| 7.1 Proactive suggestions | 🟡 | `:75-113`; `DiscoveryController.php:109-123` | Logic inverted; dates fabricated |
| 7.1 AI assistant / future AI / LLM / cross-vertical | ❌ | `AiController.php:52-128`; `GeminiAiProvider` dead | Canned replies |
| 7.2 Customer events (9) | ❌ | no push or inbox writes | Visible only by polling |
| 7.2 Vendor new order / status | 🟡 | in-tab polling | — |
| 7.2 Vendor cancellation | ❌ | — | — |
| 7.2 Partner new request | 🟡 | `RequestQueue.tsx:179` | — |
| 7.2 Partner pickup/delivery | ❌ | — | — |
| 7.2 Driver new ride | 🟡 | 15 s poll, no sound | — |
| 7.2 Driver pickup/trip updates | ❌ | — | — |
| Push infrastructure | ❌ | `FirebasePushProvider.php:40` legacy FCM; token route unrouted | — |
| In-app inbox | 🟡 | read API only; never written | — |
| 7.3 Address / pickup / store location | ✅ | geocode proxy | Proxy is unthrottled |
| 7.3 Partner location, delivery/ride tracking, navigation | 🟡 | see §5 | — |
| 7.3 Stream only while online | 🟡 | not enforced server-side | — |
| 7.3 Consistent server ETA | 🟡 | 30 vs 25 km/h; haversine | — |
| 8.1 Auth / users / roles / restaurant / store / inventory / orders / delivery / rides / drivers / payments / commission / reporting / admin | 🟡 | see above | Product mgmt ✅; coupons ✅; notifications ❌ |
| 8.2 Core entities | ✅ | 93 models | Notifications table never written |
| 8.2 Dark stores; AI activity data | ❌ | — | — |
| 8.2 Immutable financial records | 🟡 | `create_journal_tables.php:22,34`; `FinanceResetCommand.php` | Records mutable; idempotency key not unique |
| 8.2 State changes attributed | 🟡 | status histories | Admin actions not attributed |
| 8.3 RBAC | 🟡 | `api.php:271-491` | — |
| 8.3 Encrypted transport | 🟡 | localhost `.env.production`, CORS | — |
| 8.3 Token expiry | 🟡 | `sanctum.php:53` | Never expires |
| 8.3 Server authorisation | 🟡 | `api.php:188`; `PaymentService.php:46` | **Critical gaps** |
| 8.3 Hashed credentials / no card data | ✅ | `User.php:66` | — |
| 8.3 Restricted documents | ❌ | `DriverController.php:103` public disk | — |
| 8.3 Admin audit | 🟡 | — | — |
| Secrets handling | ❌ | `backend/.env`, `*.sql` tracked | — |
| 8.4 Backend tests | 🟡 | 79 files / 839 methods | `PushTokensTest` will fail |
| 8.4 UI / RBAC / notification / E2E / CI | ❌ | 0 frontend tests; no CI | — |
| 8.4 Location tests; performance | 🟡 | `OrderLiveTrackingTest`; audit-reports | — |
| 8.5 Production config / backend deploy | ❌ | no Docker, Procfile or runbook | — |
| 8.5 DB setup / builds / env / store submission | 🟡 | demo credentials seeded; vendor and partner builds fail | — |
| 10.2 Excluded verticals not built | ✅ | — | — |
| 10.3 Customer web portal | ➕ | built twice | — |
| 10.3 Payouts manual; i18n absent; no ERP | ✅ | — | Webhook system is an SSRF risk |
| 10.3 Catalogue content | ➕ | `scripts/seed-storage-images.php` | Scraped images carry licensing risk |

## 4. Structural mismatches with the proposal

1. **There are no native Vendor or Delivery/Driver apps.** Both exist only as desktop React web panels with no PWA manifest. This blocks background GPS (§5.3), reliable alerts (§7.2) and store distribution (§8.5). M3 cannot be claimed as built.
2. **One "partner" web app serves both delivery and driver roles.** That fits the proposal's one-app idea, but a single user can only get both roles through an admin, and each partner is limited to one service type (food *or* grocery).
3. **Dark stores are absent at every layer:** no entity, operator role, staff, admin creation or inventory screens.
4. **Excluded scope was built.** The web customer portal exists in two ~30k-LOC copies, and password-reset emails depend on it.
5. **Extras the proposal never asked for:** grocery delivery slots and batching, a partner/driver cash-float wallet, outbound webhooks, admin impersonation and an integrations hub. Some are useful, but the partner wallet is a business blocker.
6. **Branding** is "SuperBasket" (`app.json` slug and package `com.superbasket.customer`), with EAS owner `gaurav87`. Store identity and Expo account ownership need to move to the client.
7. **Realtime:** the proposal implies live tracking. Reverb emits events, but no client subscribes, and every app polls at 5–15 s.
8. **The readme is false.** It lists `delivery-mobile/`, `driver-mobile/`, `shared/` and `infrastructure/`, none of which exist, and references a missing `docs/ARCHITECTURE.md`.

## 5. Critical issues (ranked)

1. **Committed secrets and personal data.** `backend/.env` holds `APP_KEY`, `REVERB_APP_SECRET` and `DB_PASSWORD`, with `APP_DEBUG=true`. `backend/vooket (3).sql` and 6 `superapp_backup_*.sql` contain `integration_settings`: live Google OAuth, SMTP, Maps and a Firebase credential blob, encrypted with what is very likely the committed key. They also hold about 7 gmail-account user rows, phone numbers, addresses and plaintext delivery OTPs. The Maps key is hardcoded at `customer-app*/app.json:41`. **Fix:** rotate everything, purge git history, and assess this as a possible DPDP incident.
2. **Anyone can refund an order into their own wallet.** `routes/api.php:188` sits in the customer group and points at `Admin\RefundController::refundCancelledOrder`. `RefundController.php:101` has no ownership or role check. `RefundService.php:418` records the caller as the refund's user, and `:223` credits the caller's wallet. The admin button calls a URL that 404s (`admin.ts:420`).
3. **KYC and bank data leaks.** Driver, DeliveryPartner, Vendor and Ride have no `$hidden`, so `RideController.php:108-119` and `OrderController.php:169` return Aadhaar, PAN, bank account and IFSC to customers. partner-web persists the same data in localStorage (`authStore.ts:120-124`). KYC files sit on the public disk and any MIME type is accepted (`DriverController.php:103`), which also allows stored XSS.
4. **Ride fraud path.** The OTP is exposed to every offered driver (`DriverController.php:233,337,382`). `verifyCustomerOtp` has no status guard (`:488-505`), so a driver can revive a CANCELLED ride, complete it, and debit the customer's wallet (`RideService.php:410-423`). Customers can self-start a trip (`RideController.php:212-250`). Driver accept has no `is_busy` check (`DriverController.php:249-284`).
5. **Payment integrity.** The ownership check is dead (`PaymentService.php:46`). Cancelled orders can be paid, payments are unlocked, and double captures are never refunded. `verifyPayment` does not bind the Razorpay order id (`:175-184`). A gateway refund runs inside a DB transaction (`RefundService.php:173,255`), which risks a double refund.
6. **Order state integrity.** Requeue offers PENDING and unpaid orders to partners (`RequeueDispatchCommand.php:31`). Partner accept skips the state machine (`DeliveryPartnerController.php:453,512-516`). PARTNER_ASSIGNED orders can then never be cancelled or reassigned, even by an admin (`OrderStateMachine.php:99-102`).
7. **Price tampering.** `product_variant_id` is not checked against the product (`CartController.php:98`, `OrderService.php:96`). `selected_addons` is unvalidated, unpriced JSON.
8. **Financial correctness:**
   - The commission cap shrinks the vendor's net (`CommissionService.php:98-100,330`).
   - Settlement recompute erases refund debits (`:298-308`).
   - Grocery commission is forced to 0% (`VendorManagementController.php:131`).
   - `Money::fromMajor` misparses scientific-notation floats (`Money.php:141-166`).
   - The journal idempotency key is not unique (`create_journal_tables.php:22`).
   - `finance:reset --force` has no environment guard (`FinanceResetCommand.php:73-99`).
9. **Authentication:**
   - Tokens never expire (`sanctum.php:53`).
   - Password registration allows pre-account hijack (`AuthService.php:141-170`).
   - An unverified email change enables Google-link takeover (`UserController.php:24`; `AuthService.php:217-220`).
   - The MSG91 country code is dropped (`AuthService.php:57`).
   - OTPs and authkeys are serialised into the `jobs` table.
10. **SSRF.** Any user can register webhooks, and `/ping` probes HTTPS targets (`api.php:148-157`, `StoreWebhookSubscriptionRequest.php:20`).
11. **Operational blockers:**
    - The inventory form wipes reservations (`Vendor/ProductController.php:319-329`), so `markDelivered` throws.
    - Driver document upload always 500s (`DriverController.php:104`).
    - COD and cash rides require the partner to pre-fund the whole amount (`DeliveryService.php:400-416`; `RideService.php:672-680`).
    - The jump check can lock partners out (`PartnerLocationService.php:33-46`).
12. **Safety and compliance:**
    - The SOS button claims emergency services were notified, but nothing is sent (`RideController.php:332-352`).
    - Account deletion is a soft ban (`UserController.php:67-78`).
    - Demo credentials `admin@superapp.com/password` are seeded and shown on the admin login page (`admin-web/src/pages/login.tsx:90`).

## 6. Code quality and tech debt

- **Duplicate apps:**
  - `customer-app` vs `customer-app-optimized` (same identity); delete the first.
  - `customer-web` (does not build) vs `customer-web-optimized` (excluded scope).
  - vendor-web and partner-web copy-paste UI, maps and sound code with drift, and share no package.
  - Customer `cart.tsx` (2,913 lines) contains two order flows, and `checkout.tsx` is an unreachable third copy.
- **Builds:**
  - vendor-web and partner-web fail `tsc -b` (`src/lib/firebase.ts:1-2`; firebase is not a dependency).
  - admin-web lint fails with 14 errors.
  - The customer apps were not built because `node_modules` is absent.
- **Repo hygiene:**
  - The root `.gitignore` lists only `backend.zip`.
  - Tracked: 21.5k `node_modules` files, `dist*` bundles (about 6 MB each), `.tsbuildinfo` files, `.pyc` files, every `.env`, and 5 identical root PNGs.
  - All commits are titled "updated code" under an anonymous identity.
- **Tests:**
  - The backend has 839 methods, but they use READY/paid fixtures, so they miss the state-machine and RBAC defects.
  - There are no frontend tests and no CI.
- **Dead code:**
  - `PushNotificationService`, `PushTokenController`, `NotificationTemplate`, `FeatureFlag` reads, PostHog, Brevo, `GeminiAiProvider`, `PeakPeriod`, `TaxRule`, `LoyaltyRule`, `Incentive`, `RazorpayRouteProvider`.
  - `PusherListener`/`SimplePusher` would leak `APP_KEY` if ever wired.
  - Legacy `ledger_entries` is still written alongside the journal.
- **Deployment:**
  - CORS is hardcoded to localhost (`config/cors.php:5-17`), and every `.env.production` uses `http://localhost:8000`.
  - Nothing provisions the queue worker, Reverb or the scheduler cron.
  - `.env.example` has conflicting keys and an invalid `BROADCAST_CONNECTION=redis`.
  - The DB stores absolute localhost image URLs.
  - A deployed host (`vooketapi.expertshub.in`) exists but cannot be reproduced from the repo.
- **Docs:** `audit-reports/` and `docs/refactor/` are AI self-assessments of the excluded web portal. They are not QA evidence for §8.4.

## 7. Plan to reach proposal-complete

**M0 – Immediate (before any client demo; part of M2)**
| Item | Effort |
|---|---|
| Rotate all secrets and `APP_KEY`; purge `.env` and `*.sql` from history; proper `.gitignore`; untrack `node_modules`/`dist` | S |
| Move the refund route into the admin group with the customer as recipient; restrict webhooks to admins with an SSRF guard | S |
| Add `$hidden` or API Resources for Driver, Partner, Vendor and Ride; hide the OTP; private disk + MIME allow-list for KYC; encrypt Aadhaar and bank fields | M |
| Delete `customer-app/`, `customer-web/`; freeze `customer-web-optimized` (offer it as a change request) | S |

**M2 – Customer app and backend (30%, ₹69,000)**
| Item | Effort |
|---|---|
| State-machine hardening: dispatch only READY/paid orders; accept through the state machine; admin unassign/cancel; OTP and status guards; driver `is_busy` check; block IN_PROGRESS cancellation | M |
| Payment and refund integrity: ownership and status checks, lock, order-id binding, refund outside the transaction plus `refund.*` webhooks, H1/H2/H3–H6 fixes, `Money` fix, journal unique index, guard `finance:reset` | L |
| Order rules: open/hours/approval checks, variant and addon validation, cart stock check, idempotency key from the app, reorder rebuild, coupon release on cancel | M |
| Auth: token expiry and refresh, OTP-verified registration, verified email change, MSG91 country code, global throttle (geocode, driver location) | M |
| Push end to end: FCM HTTP v1 / Expo push, token route, `expo-notifications`, hook into order/ride transitions, in-app inbox writes | L |
| Customer app gaps: account deletion and anonymisation, settings/Terms/Privacy, avatar upload, phone edit, wallet top-up through Razorpay, ride payment picker, ride receipt, support ticket list, reviews display, partner rating, mobile reset deep link | M |
| Realtime: Echo/Reverb client and ride channels (or formally accept 5 s polling); one ETA source; Google routing required | M |
| AI §7.1: fix the TypeError, build real recommendation rails, activity tracking, LLM-backed assistant or explicitly scoped heuristics | M–L |
| Grocery commission default, zone-aware fares, surge (if required) | S–M |

**M3 – Vendor and Delivery apps, admin (20%, ₹46,000)**
| Item | Effort |
|---|---|
| **Native Vendor app** (Expo, reusing the vendor-web repository layer): orders with push and sound, accept/prepare/ready, picking/packing, menu/inventory, open/close toggle, hours for both types, per-order earnings | L |
| **Native Delivery/Driver app** (Expo): background location (`expo-location` + TaskManager), push offers, OTP login, navigation to the right target, document upload while pending, support | L |
| Backend for these: vendor open/close and hours routes, vendor approval enforcement, vendor channel auth, safe inventory endpoint, jump-check fix, driver Vehicle creation, per-ride earnings, remove partner pre-funding (or document it with the client) | M |
| Dark stores: entity/flag, admin CRUD, operator and staff role, multi-user vendor accounts, inventory and order views | L |
| Admin: ride management module and live boards; payments, failed payments, refunds queue; customer/partner/driver detail with history and earnings; restaurant and store create/edit; fix Ban, Verify, Refund and document links; picking/packing statuses; enforce permissions for granular roles; audit log and viewer; server-side order pagination | L |
| Fix firebase deps or drop the web panels; keep the web panels as optional consoles | S |

**M4 – Deployment (10%, ₹23,000)**
| Item | Effort |
|---|---|
| Env-driven CORS and URLs; `.env.production` and EAS `production` env; `APP_DEBUG=false`; stop returning raw exception messages | S |
| Infrastructure: Docker/compose or a server runbook; queue worker, Reverb and scheduler (supervisor/cron); TLS; storage/CDN for images; remove demo seeders and credentials | M |
| CI: backend tests, typecheck and lint for every app; RBAC, refund and state-machine regression tests; E2E cross-app order flow | M |
| Store submission for 3 apps under client accounts: privacy labels, permissions strings, iOS Google sign-in, Maps key restriction | M |
| Real catalogue content in place of scraped images; handover docs replacing the false readme | S |

## 8. Open questions for the client

1. Are the Vendor and Delivery/Driver apps required to be **native mobile apps** as contracted, or will the client accept web panels or PWAs at an adjusted price or scope?
2. **Dark store operating model:** who runs them, how staff log in, and whether inventory is shared with vendor stores?
3. **Brand name, package ids and store and Expo account ownership:** "SuperBasket" is the current placeholder.
4. **Cash handling:** should partners and drivers pre-fund a wallet for COD and cash rides, or settle cash after the job?
5. Is **5–15 s polling** acceptable for "live tracking", or are true realtime websockets required?
6. **AI scope:** heuristic recommendations, or an LLM? Whose API keys, and what budget?
7. **SMS:** MSG91 (or other) account, DLT templates, and should the delivery OTP be SMSed?
8. **Razorpay:** live account details, and confirmation that payouts stay manual (§10.3)?
9. Should one partner serve **both food and grocery**, and should one person be both a driver and a delivery partner?
10. **Surge, night fares, scheduled rides and SOS:** in scope? The fake SOS must be fixed or removed either way.
11. **Web customer portal:** discard, or sell as a change request?
12. **Launch cities and zones**, and the hosting provider (who owns `vooketapi.expertshub.in`)?
13. **Data protection:** were any real users' data in the committed dumps? Who is the DPDP data fiduciary contact?
14. **Warranty period length** and post-launch support terms (§9 is "agreed warranty period").