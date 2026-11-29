# Round 4 — spec

Source material: client's PDF `New Microsoft Office Word Document (5) (2).pdf` (11 numbered points, two of them re-numbered as "6" and "10" — treated as separate items below) and Alok Kumar's WhatsApp notes of 28 Nov 2026 covering (a) zone circle shrinking by timing, (b) scheduled-delivery slot booking with advance payment, (c) dark-store-driven order assignment, and (d) food/grocery vs ride partner separation.

Statuses: **Build** (new work), **Extend** (existing feature needs more), **Decide** (needs a product call before any code), **Cross-ref** (already captured in an earlier round and tracked elsewhere).

Everything below is a proposal to review before code changes land. Nothing in the repo is being edited by this document.

---

## R4-1 — Zone circle shrinks by time, payment mode follows

**From:** PDF §1 + WhatsApp (28 Nov, 8:14 PM).

**What the client wants.** A zone covers a wide area during the main working window, then contracts in steps as the day runs out. During the contracted bands, only online payment is allowed — COD is blocked so the last leg isn't done with cash in hand. Example given:

| Band | Window | Radius | Payment |
|------|--------|--------|---------|
| 1 | 10:00 – 16:30 | 10 km (normal) | COD + Online |
| 2 | 16:30 – 17:30 | 7 km | Online only |
| 3 | 17:30 – 18:30 | 6 km | Online only |
| 4 | 18:30 – 19:30 | 4 km | Online only |
| 5 | 19:30 – 20:30 | 3 km | Online only |

Rural vs city zones use different band tables — this is per-zone, not a global setting.

**Codebase today.** `zones` already stores three per-service radii (`food_partner_search_radius_km`, `grocery_partner_search_radius_km`, `ride_driver_search_radius_km`) and has a `weather_mode` + ETA buffer column. `zone_service_closures` exist for ad-hoc closures. There is no schedule of bands, and no coupling between the active band and the cart's allowed payment modes. `ZoneDeliveryConfig` has `cod_max_distance_km` but it's a static per-mode number, not time-based.

**Build.**
- New table `zone_time_bands`: `zone_id`, `service` (food/grocery/ride), `day_of_week` (null = all days), `starts_at`, `ends_at`, `radius_km`, `cod_enabled`, `online_enabled`, `label`, `priority`. Non-overlapping within (`zone_id`, `service`, `day_of_week`); validator enforces this at save time.
- Resolver service `ZoneServiceabilityService::currentBand(Zone, service, instant = now)` returns the active band (or null = normal rules). Caches per (zone, service, minute) in Redis for one minute.
- Hook into:
  - `OrderService` cart validation — if the delivery address falls outside the active band radius, block with a `Serviceability` error carrying the current band's label.
  - Checkout payment-method listing — drop `cod` when `cod_enabled = false` for the active band.
  - Dispatch radius (`OrderDispatchService`) — override the static partner search radius with the band radius.
- Admin UI (`admin-web`) — new "Time bands" tab on the Zone edit page: table editor, copy-from-zone helper, preview strip showing today's bands on a horizontal timeline.
- Customer app — the serviceability error already surfaces as a toast; add the band label so the message reads "Online payment only until 5:30 PM" instead of a generic "Address not serviceable".

**Open.**
- One band table shared across Food/Grocery/Ride, or one per service? (Question says "service" column, which means per-service. Confirm.)
- If a customer places an order during Band 2 but delivery estimate crosses into Band 3, which band's radius applies — placement-time or ETA-time? Default proposal: **placement-time** (simpler, matches customer's view).
- Does the ride module use the same shrinking (ride_enabled) or only food/grocery?

---

## R4-2 — Vendor penalty is admin-customisable, Razorpay 3% passed to vendor

**From:** PDF §3.

**What the client wants.** Vendor penalties are already applied; make the amounts and categories admin-editable (the "state map" wording), and when paying out vendor earnings subtract 3% (the Razorpay PG fee we already pay) so the net cost sits with the vendor instead of us.

**Codebase today.** `vendor_penalty_rules` and `vendor_penalties` exist (migration `2026_11_22_090000_create_vendor_penalty_tables.php`), plus `partner_penalty_rules` / `partner_penalties`. There is a "default other-issue" penalty seeder. Razorpay is wired through `RazorpayProvider` and the PG fee is paid by the platform — no deduction model exists.

**Extend.**
- Admin page under Settings → Penalties already exists for CRUD; extend it with (a) a per-rule note/tooltip field for support reps and (b) a per-state override table so Delhi can run different amounts from Gujarat (the "state map" ask). Table `vendor_penalty_rule_state_overrides` with `rule_id`, `state_id`, `amount`, `active`.
- Settlement service — add a configurable "Payment gateway recovery" line. Settings group `payouts` → `pg_recovery_percent` (default 3.00), `pg_recovery_applies_to` (`online_only` / `all`). `VendorSettlementService` deducts it from gross, posts a journal line "PG recovery (3%)" so it is auditable.
- Vendor earnings UI shows the deduction as its own row, not folded into commission.

**Open.**
- Does the 3% apply only to online-paid orders (where we actually pay Razorpay), or to every order (simpler accounting)? Default proposal: **online only** — charging it on COD is unfair to the vendor.
- State map — does "state" mean the Indian state the vendor is registered in, or the delivery address state? Default proposal: **vendor state** (billing follows the vendor).

---

## R4-3 — Vooket Tape marketplace (vendor merch store)

**From:** PDF §4.

**What the client wants.** A small Vooket-run merch catalog — branded tape, uniforms, bags — that vendors and delivery partners buy from inside their panel. First Vooket Tape is free; subsequent purchases are paid, delivered by courier to the registered address.

**Codebase today.** Nothing. No merch SKU, no admin catalog for internal stock, no vendor-facing "shop" page.

**Build.**
- New module `merch` on the backend:
  - `merch_products` (SKU, name, image, description, price, is_free_first_time, stock), `merch_orders` (buyer type: `vendor` / `delivery_partner`, buyer id, shipping address, status, courier tracking), `merch_order_items`.
  - Admin CRUD under "Vooket Store".
  - Buyer endpoints: list products, checkout, order history, enter shipping address. Payment through the existing Razorpay provider (shared order payment flow).
  - The "first free Vooket Tape" rule is enforced on `merch_orders` creation — one per vendor / one per partner, flagged `is_complimentary`.
- Vendor web + partner web — new "Vooket Store" tab with the catalog and order history. Keep it a small single page; this is not a storefront.
- Courier integration left out of v1 — status is admin-set, tracking id is free text. If Shiprocket/Delhivery integration is planned, call it out separately.

**Open.**
- Is the catalog nationwide or city-restricted? Default: nationwide.
- Does the delivery partner pay through wallet deduction or a fresh Razorpay charge? Default: Razorpay charge (wallet balance lives in a different accounting bucket).

---

## R4-4 — Vendor subscription & ad plans

**From:** PDF §5.

**What the client wants.** Vendors buy subscription plans to run ads (featured listings), unlock business-growth offers, etc. Zomato/Swiggy-style vendor dashboard. Plans shown in the vendor app. When a sponsored order comes in, the customer tracking page surfaces that it was a sponsored spot. Pop-up notification with timing settings when an order lands.

**Codebase today.** `CustomerMembership` + `CustomerLevelTier` cover the customer side. `RestaurantOpenSubscription` exists but is a narrow "pay to stay open past hours" feature. No vendor ad plan, no campaign-order link visible to the customer. `Campaign` model exists but is a marketing/promo entity, not a vendor-funded ad.

**Build.**
- `vendor_subscription_plans` (plan id, name, monthly/annual price, feature matrix JSON — e.g. `{ad_impressions: 5000, priority_rank: 2, growth_tools: true}`), `vendor_subscriptions` (vendor_id, plan_id, starts_at, ends_at, status, autopay flag).
- `vendor_ad_campaigns` (vendor_id, outlet_id, type: `search_boost` / `homepage_card` / `category_spotlight`, budget, cpm/cpc, start/end, status). Built on the existing `Campaign` table if the shape matches, otherwise a sibling table.
- Dispatch of ad slots — a resolver that picks the active campaign for a search/home surface and records an `ad_impression` row (for billing) and `ad_click` on tap.
- Order placed via a sponsored impression carries a `source_campaign_id`; customer tracking page shows a small "Sponsored" chip (not to deceive — just truthful).
- Vendor web — new "Grow" section: plans, active subscription, ad campaigns, impressions / clicks / orders attributed, spend.
- Vendor-app pop-up — reuse the existing new-order sound watcher; add a vendor-side setting "new-order ring minutes" (R3-K5 is already done in `admin-web`; mirror the control on the vendor side so vendors can shorten the ring without admin help).

**Open.**
- Billing model — fixed-fee plan, or spend-as-you-go (CPM/CPC)? Default proposal: **plan subscription + optional pay-as-you-go top-up for extra impressions**.
- Does admin need an approval step before an ad goes live? Default: yes (creative review), low-friction one-click approve.

---

## R4-5 — Item availability windows (days + dates + time)

**From:** PDF §6 (the first "6").

**What the client wants.** An item can be out of stock with a planned return date/time. Some items run only on specific days (e.g. a dish only on Sundays). Show that window to the customer.

**Codebase today.** `Product` model has `is_available` + `available_from` / `available_until` existing in some form; the vendor UI exposes a stock toggle only. There is no weekly recurring schedule.

**Build.**
- `product_availability_windows` — `product_id`, `type` (`one_off` / `weekly` / `date_range`), `days_of_week` bitmap, `starts_at`, `ends_at`, `starts_on`, `ends_on`, `note`.
- Resolver `ProductAvailabilityService::isAvailable(product, instant = now)` — returns `{available, next_available_at, reason}`.
- Vendor UI — on the product edit page, new "Availability" card with the three modes.
- Customer-app product card — when unavailable, show "Available again at 11:00 AM" or "Only on Sundays". Grey out add-to-cart.
- Dispatch — `CartService::validateCart` already fails on unavailable items; make the error carry the `next_available_at` so the UI can render it.

**Open.** None of substance — this is a small vendor UX addition.

---

## R4-6 — Vendor + customer voice-prompt notifications

**From:** PDF §6 (second) and §7.

**What the client wants.** Voice-prompt + push on every lifecycle state for both vendor and customer: order placed, accepted, prepared, ready, picked up, delivered. The vendor also gets a delivered notification carrying order id and amount.

**Codebase today.** `PushNotificationService` exists but has **0 callers** (from the gap analysis). FCM uses the legacy endpoint. No TTS.

**Extend / build.**
- **Wire push first** — hook `PushNotificationService` into the state-machine transitions (`OrderStateMachine`, `RideService`). Twelve events to fire (customer x 6 + vendor x 6). This is the biggest piece of actual work here.
- Migrate FCM to the HTTP v1 API (legacy is deprecated and will stop working); gate behind a feature flag so we can roll per environment.
- Voice prompts — client-side only. In customer-app, use `expo-speech` to read the push body in the device language. In vendor-app, do the same. Backend stays plain text.
- Add an opt-out toggle in Settings per channel (voice prompt / push / sms) — important for accessibility and for vendors with staff who don't want the shop to sound off every two minutes.

**Open.**
- Which language is the voice prompt in? Follow the app language (which hooks into R4-11). Confirm.
- For vendors with multiple active orders, does each delivered notification sound, or do we batch? Default: batch into "3 orders delivered" if more than one fires within 10 seconds.

---

## R4-7 — Auto-reroute when restaurant rejects or times out

**From:** PDF §8.

**What the client wants.** Customer picks a preferred restaurant; if that restaurant rejects or times out, the order flows to the next nearest restaurant that carries the same item. Both the original restaurant and the new one see the transfer status ("Order transferred" / "Late received").

**Codebase today.** `OrderDispatchService` handles partner reassignment on reject; there is no vendor-side reroute. `MenuItem` identity is per-vendor, so "same item" needs a new mapping (dish → canonical dish).

**Build.**
- `canonical_dishes` — a loose grouping that admin can maintain (name, category, veg/non-veg); each `Product` optionally links to a `canonical_dish_id`. For v1 this can be seeded from product name + category match and curated manually.
- `OrderRerouteService::rerouteOnReject(order)` — finds vendors within the zone carrying a product mapped to the same canonical dish, ranked by distance + rating + current load, hands the order to the top one with a `reroute_attempt` row.
- `order_reroute_attempts` audit table: `order_id`, `from_vendor_id`, `to_vendor_id`, `reason` (`rejected` / `timeout`), `created_at`, `result`.
- Customer tracking page shows a small banner when a reroute happens ("We moved your order to Spice Villa because the original restaurant was busy") — truthful, not hidden.
- Both vendor dashboards see the transfer: the losing vendor sees "Transferred to another restaurant"; the receiving one sees "Received from another restaurant (customer's first choice declined)".

**Open.**
- Cap on reroutes per order. Default: 2 attempts, then cancel and refund.
- Price of the replacement item may differ — do we re-price or honour the original? Default: re-price, show a confirmation sheet to the customer ("New total ₹340 instead of ₹310 — Accept / Cancel").
- Only for Food, or for Grocery too? Grocery mapping is harder (SKU equivalence). Default: Food v1, Grocery deferred.

---

## R4-8 — Checkout + live tracking UI redesign (Foodlr-style)

**From:** PDF §9.

**What the client wants.** Redesign the checkout page and the order tracking page to match Foodlr's style. The client will share screenshots.

**Codebase today.** `customer-app-optimized/src/modules/food/screens/cart.tsx` for cart/checkout; `order-track.tsx` for live tracking. Both already functional but called out as "sahi nehi he" in the brief.

**Decide.**
- This one needs a reference first. **No code changes until Foodlr screenshots are in hand** — otherwise we will rebuild on guesswork and the client will reject it. Ask for the reference frames and the three or four specific things that bother them about the current page.
- Once the brief is concrete, scope will split into:
  - Checkout — order summary, address, payment, coupon strip, bill details card.
  - Tracking — courier card, stage strip, map, ETA, support strip.
- Treat this as a design-first ticket; a designer should produce a Figma pass before engineering.

---

## R4-9 — Delivery partner incentives + slot booking + cancel cap + weather bonus

**From:** PDF §10 + WhatsApp (28 Nov, 8:39 PM).

**What the client wants.** A single large feature covering:
- **Incentive engine** — "complete N orders, earn ₹X" style targets, with daily, weather-boosted, and festival-boosted tiers. Zomato-style.
- **Slot booking** — partner books a slot in advance; during that slot their id cannot go offline without an admin-approved reason, otherwise orders still route to them (and non-pickup counts as cancellation).
- **Cancellation cap** — cancel 3 orders in one day → day-level penalty (admin-set charge).
- **Weather + festival boosts** — admin-set rules; how do we know rainfall / temperature in a given zone? Explain the data source.
- **Scheduled-delivery partner slots are paid** — partner pays an advance (₹19 / ₹29, admin configurable) to lock a scheduled-delivery slot; dark store sees who's on the roster today.
- **Food / grocery partners cannot do rides** — ride is a separate registration flow and a separate vehicle class.

**Codebase today.**
- `DeliverySlot` — dated grocery slots (customer side, not partner side).
- `DeliveryPartner.service_types` — multi-vertical (food/grocery/ride) already present.
- `DeliveryPartnerEarning`, `DeliveryPartnerRankTier` — rank + earning exist.
- `PartnerPenalty` / `PartnerPenaltyReason` — penalty tables exist.
- No partner-side shift booking. No incentive-target engine. No weather feed.

**Build.** Breaking this up because it is the largest R4 item:

### R4-9a — Partner shift slots
- `partner_shift_slots` — `date`, `zone_id`, `service` (food/grocery/ride), `start_time`, `end_time`, `capacity`, `slot_fee` (0 for instant, ₹19/₹29 for scheduled), `created_by` (dark_store_id or admin).
- `partner_shift_bookings` — `shift_id`, `partner_id`, `fee_paid`, `payment_id`, `status` (`booked` / `cancelled` / `no_show` / `completed`), `cancelled_reason`, `admin_approved_offline` (bool, null = not requested).
- Partner-app flow: browse today's / tomorrow's slots → pay fee → booking confirmed.
- Payment: Razorpay charge (per the Vooket Tape precedent in R4-3). Refund rule if the slot is cancelled before a cutoff (admin setting, default 2 hours before start).
- Dark store / admin dashboard shows the roster for the day, and who's currently on-shift.

### R4-9b — Online/offline during a booked slot
- During a booked slot the partner's "online" status cannot be toggled off through the app.
- "Request offline" button opens a reason form; status stays online until an admin (or the dark store operator) approves. Reason + decision stored on the booking.
- If a partner is unreachable / unresponsive to ring during their slot, the dispatcher treats it as a no-show and triggers the normal cancel-count rules (R4-9d).

### R4-9c — Incentive engine
- `incentive_rules` — `name`, `effective_from`, `effective_until`, `zone_id` (nullable = all), `service`, `trigger` (`orders_completed` / `earnings_crossed` / `on_time_streak`), `threshold`, `bonus_amount`, `weather_multiplier`, `festival_multiplier`.
- `incentive_award_events` — `partner_id`, `rule_id`, `awarded_at`, `amount`, `calc_meta` (JSON snapshot of the counters that triggered).
- Cron job every 15 minutes evaluates partners' live counters, posts events + wallet credits for new threshold crossings.
- Partner-app home surfaces today's targets ("3 more orders → ₹100 bonus") with a progress bar.

### R4-9d — Cancellation cap
- Existing `partner_penalties` already covers "charge when a partner cancels". Add a specific rule `partner_daily_cancel_cap` with `max_cancels_per_day` (default 3) and `charge` fields; a cron check (or on-cancel hook) applies it.
- Threshold also triggers a notification: "You've hit today's cancellation cap. Further cancellations will reduce your rank."

### R4-9e — Weather data source
- We don't currently have it. Zones have `weather_mode` set manually by admin. Options:
  1. Keep it manual — admin or dark store operator flips a zone into `rain` / `heat` / `storm` and incentive boost applies.
  2. Integrate OpenWeatherMap (free tier works for low volume) keyed on the zone center lat/long; a cron pulls every 30 min and updates `weather_mode` automatically.
- **Recommended:** (1) now, (2) as a follow-up after we see how often admin actually flips the state. (2) carries a vendor-cost conversation and a reliability risk if their API throttles us.

### R4-9f — Food / grocery partner ≠ ride driver
- `DeliveryPartner.service_types` already supports multi-vertical but today a single application lets a partner opt into any. Add a server-side rule: a partner whose primary service is `food` or `grocery` cannot add `ride` through self-service — only through a separate registration flow that captures the ride-specific vehicle/licence data and runs a fresh approval.
- Admin UI shows the two flows as separate panels; the dual-role partner still exists but goes through two approvals.

---

## R4-10 — Multi-language across all apps

**From:** PDF §10 (second).

**What the client wants.** All four apps (customer, vendor, delivery partner, rider) in multiple languages.

**Codebase today.** Customer-app has partial i18n; vendor/partner apps are English-only. There is no shared translation catalogue.

**Build.**
- Pick a stack. Recommendation: `i18next` + JSON catalogues checked into each app, keyed by a shared namespace. One source-of-truth file per language.
- Languages v1: English, Hindi, Marathi, Tamil, Gujarati, Bengali. Add more as we get signal.
- Backend-emitted strings (push body, support templates) move into a server-side translation table keyed by locale; sent in the user's preferred language.
- Language picker on each app's Settings screen; also detected from device locale on first install.
- Voice prompts (R4-6) read in the active language.

**Open.**
- Who translates? Professional service or crowdsourced? The pattern of non-English strings in the PDF makes me think the client will want to review Hindi copy in particular.

---

## R4-11 — Masked IVR calls, hidden numbers

**From:** PDF §11.

**What the client wants.** When an order is assigned, the rider / delivery partner can call the customer via masked IVR. Both numbers hidden end-to-end; connection drops automatically after delivery.

**Codebase today.** Nothing — direct dial using the user's real phone number.

**Build.**
- Integrate with Exotel / Knowlarity / MSG91 Voice (any of the three support number masking on Indian numbers). Exotel's `connectapplet` is the usual choice.
- Backend endpoint `POST /orders/{id}/call` — issues a temporary masked session for the caller, returns the proxy number + session id. Session TTL = `ETA + 30 min` or ends on `delivered` transition.
- Partner-app and customer-app replace the direct `tel:` link with a call that first hits our API, then dials the proxy.
- Audit each call (caller, receiver, duration) for support — do not record audio unless we explicitly offer a support feature for it (compliance implication).

**Open.** Which provider? **Recommend Exotel** — most mature in India, easiest provisioning.

---

## R4-12 — Dark-store-driven order assignment

**From:** WhatsApp (28 Nov, 8:39 PM).

**What the client wants.** Dark store operator sees the day's partner roster (R4-9a), knows who's available in which area, and either auto-assigns from the dark store console or supervises the auto-dispatcher.

**Codebase today.** There is no dark-store entity, role or staff model (flagged in `PROPOSAL_GAP_ANALYSIS.md`, §2). The current dispatcher is order-driven, not store-driven.

**Build.**
- First land the dark store data model (`dark_stores`, role, staff) — this is also missing from the proposal compliance, so R4-12 is partially a proposal-closure item.
- Dark store operator dashboard (web): today's roster, live partner locations within the store's service area, open orders waiting for assignment, one-click assign / reassign, chat with partner via masked IVR.
- Zone ↔ dark store mapping — a dark store serves a subset of a zone's area (polygon or radius inside the zone).
- Assignment logic — existing `OrderDispatchService` stays authoritative; dark store console calls into it for manual overrides, respecting the partner's active shift booking (R4-9a) and offline rules (R4-9b).

**Open.** This overlaps with the proposal-compliance work. Ideally bundle with the "Dark store module" epic from R3 rather than ship as a parallel track.

---

## Open cross-cutting questions (please answer before any build starts)

1. **Timeline.** All 12 items together = ~10-14 weeks of focused work (rough swag, assuming current team size). Order of priority?
2. **R4-9 breaks into 6 sub-features** — are we shipping the whole thing in one wave or staged (a → b → c → …)?
3. **Dark store (R4-12)** — same question as above; it is an R3 gap too. Bundling with R4-12 saves ~2 weeks vs shipping separately.
4. **R4-8 (Foodlr-style redesign)** — please share the reference screenshots. No code until then.
5. **R4-6 push + voice** — confirm that voice prompt is client-side TTS (no server cost, just a device feature), not pre-recorded files.
6. **R4-11 IVR provider** — Exotel OK? Needs a short KYC with them and an account.
7. **Payment for partner slot booking (R4-9a)** — Razorpay charge or wallet deduction? Wallet is simpler but mixes money with tips/earnings. Razorpay charge keeps accounting clean.
8. **PG fee recovery (R4-2)** — online-only or all orders?

---

## What this doc does not change

This file is a plan. It does not alter any code, migrations, or app configuration. Once scope and priorities are confirmed, each R4-N becomes its own PR (or small stack of PRs) with its own migration + tests. The existing `CLIENT_REQUESTS_STATUS.md` ledger stays the per-request truth; this doc is round-specific scoping.
