# Client requests — status

Every request in the four client PDFs, audited against the code at commit 49e8e3c after the final fix pass (2026-11-24); later work below is live at commit 8b095c0. Statuses: **Done** (was already built), **Fixed now** (gap found by the audit and fixed in this pass), **Client decision**, **Open**.

## Round 2 — document 2 (20 Nov)

| # | Request | Apps | Status |
|---|---|---|---|
| D2-C1a | Admin Panel shows customer name, mobile number and customer ID | admin-web, backend | Done |
| D2-C1b | Customer password securely managed and never displayed | admin-web, backend | Done |
| D2-C1c | Customer profile photo visible in Admin Panel | admin-web, backend, customer-app-optimized, customer-web-optimized | Fixed now |
| D2-C1d | Customer rank/level visible in Admin Panel | admin-web, backend | Done |
| D2-C1e | COD and Online payment status (Enabled/Disabled) visible per customer | admin-web, backend | Done |
| D2-C1f | Customer wallet balance visible in Admin Panel | admin-web, backend | Done |
| D2-C2a | After 2 customer cancellations (any reason) COD is automatically disabled and customer restricted to online payment (backend enforcement) | backend | Done |
| D2-C2b | Customer checkout UIs hide/disable COD once it is auto-disabled | customer-app-optimized, customer-web-optimized | Fixed now |
| D2-C3 | Online-to-COD permission change records who (admin/staff name), reason, and date-time | admin-web, backend | Done |
| D2-C4 | All changes to customer accounts and payment permissions recorded and visible in Admin Panel | admin-web, backend | Done |
| D2-R1 | Rider details in Admin: name, mobile, rider ID, profile photo, email, password (hidden/managed), rating | admin-web, backend | Done |
| D2-R2 | Rider address visible in Admin Panel | admin-web, backend, delivery-app, partner-web | Fixed now |
| D2-REF1 | A restaurant can refer another restaurant to join Vooket | backend, vendor-web, vendor-app | Done |
| D2-REF2 | Delivery partners and riders can refer restaurants | backend, partner-web, delivery-app | Done |
| D2-REF3 | Referral commission/incentive amount configurable by Admin | admin-web, backend | Done |
| D2-REF4 | Admin shows who referred, which restaurant, incentive amount, status (Pending/Approved/Completed) and total commission per referrer | admin-web, backend | Done |
| D2-REF5 | Complete referral tracking and commission management (approval, completion, payout) for restaurants, delivery partners and riders | backend, admin-web | Done |
| D2-S1 | Staff name and ID, assigned department/section shown | admin-web, backend | Done |
| D2-S2 | Admin can see which section each staff member is working in right now | admin-web, backend | Done |
| D2-S3 | Daily work details and daily work report per staff member | admin-web, backend | Done |
| D2-S4 | Task status Pending / In Progress / Completed / On Hold, with work start and completion times | admin-web, backend | Done |
| D2-S5 | Assigned tasks and responsibilities | admin-web, backend | Done |
| D2-S6 | Performance and productivity reports | admin-web, backend | Done |
| D2-S7 | Admin can assign new tasks, update task statuses and check completed/pending work | admin-web, backend | Done |
| D2-S8 | All staff activities, task updates and statuses recorded and visible in Admin Panel | admin-web, backend | Done |

## Round 3 — document (4): customer food app

| # | Request | Apps | Status |
|---|---|---|---|
| R1a | Show a live order tracking card (outlet, status, Track order) on the Food home above the bottom nav, without overlapping the View cart pill | backend, customer-app-optimized, customer-web-optimized | Done |
| R1b | Show the same tracking card on the Grocery and Rides homes | customer-app-optimized, customer-web-optimized | Done |
| R2a | Home strip 'FREE delivery with Gold above Rs49 at your location. Know more' opens the membership plans | backend, customer-app-optimized, customer-web-optimized | Fixed now (needs a Gold plan created in admin to show) |
| R2b | Membership shown rank-wise, listed top to bottom | customer-app-optimized, customer-web-optimized, backend | Done |
| R2c | Clicking shows each plan's features: how many orders, how many days it stays active, and the discount % | customer-app-optimized, customer-web-optimized | Done |
| R2d | Admin decides the extra discount (per plan and per rank) | admin-web, backend | Done |
| R3a | Simple support icon in the home header | customer-app-optimized, customer-web-optimized | Done |
| R3b | Easy direct access to live AI and human support | customer-app-optimized, customer-web-optimized, backend | Done |
| R3c | Help sheet for a guest: after login, return to the AI or human support they chose | customer-web-optimized, customer-app-optimized | Fixed now |
| R4 | Search bar placeholder scrolls up and down through dishes one after another | customer-app-optimized, customer-web-optimized | Done |
| R5 | Category strip after 'All': replace the placeholder pictures with proper images for each category type | customer-app-optimized, customer-web-optimized, admin-web, backend | Done |
| R6 | Apply weather conditions | admin-web, backend, customer-app-optimized, customer-web-optimized, vendor-web | Done |
| D1a | Show the 'Pure Veg restaurant' chip only on pure-veg restaurants (listing card) | customer-app-optimized, customer-web-optimized, backend | Done |
| D1b | A pure-veg restaurant page shows only the Veg filter (no Non-veg) | customer-app-optimized, customer-web-optimized | Done |
| D1c | Save (bookmark) this restaurant from the listing card and the restaurant page | customer-app-optimized, customer-web-optimized, backend | Fixed now |
| D2 | Restaurant page header photos auto-slide one after another, like the home cards | customer-app-optimized, customer-web-optimized | Fixed now |
| D3 | As the menu scrolls, the menu-category tabs at the top follow along (sticky, scroll-spy) | customer-app-optimized, customer-web-optimized | Done |
| D4 | Clicking 'Join Gold' on the profile shows the user's current rank and the rank chart | customer-app-optimized, customer-web-optimized | Done |
| D5 | Show the Food/Grocery/Rides bottom bar only on the home pages and hide it inside sections | customer-app-optimized, customer-web-optimized | Done |
| D6 | Vibrate on tap for the Menu button, the Veg option, the Filters chip and the profile icon | customer-app-optimized, customer-web-optimized | Fixed now |
| D7 | 'Highly reordered' badge with an icon in the Vooket pink, in place of Bestseller on dish rows | customer-app-optimized, customer-web-optimized, backend | Done |
| D7b | (Related) The 'Frequently reordered' restaurant chip must reflect real reorders | customer-web-optimized | Fixed now |
| D8a | Leave a gap after the menu and show customer reviews directly there | customer-app-optimized, customer-web-optimized | Done |
| D8b | The restaurant must have no chance to manipulate reviews; customers should see that all reviews are shown | backend, customer-app-optimized, customer-web-optimized | Fixed now |
| D8c | Tapping shows all reviews in full | customer-app-optimized, customer-web-optimized, backend | Done |
| K1 | (Known item) Admin live map shows customers' live location | admin-web, backend | Fixed now |
| K2 | (Known item) Delivery partner sees their own rank and the zone-pause notice | delivery-app, partner-web, backend | Fixed now |
| K3 | (Known item) Customer web tap vibration | customer-web-optimized | Fixed now |
| K4 | (Known item) Customer web restaurant page auto-sliding photo header | customer-web-optimized | Fixed now |
| K5 | (Known item) Admin UI to set the vendor new-order ring minutes | admin-web, backend, vendor-web, vendor-app | Done |
| K6 | (Known item) Web Rides live order card must not cover the destination field | customer-web-optimized | Fixed now |
| K7 | (Known item) Listing-card bookmark respects the server's is_favourite | customer-web-optimized, customer-app-optimized | Fixed now |
| K8 | (Known item) Web Help sheet guest login redirects back | customer-web-optimized, customer-app-optimized | Fixed now |
| K9 | (Known item) Vendor business-hour changes always need admin approval | backend, vendor-web, vendor-app | Fixed now |
| K10 | (Known item) Dark-store admin form keeps split-shift hours | admin-web, backend | Fixed now |
| K11 | (Known item) Vendor-app registration clears the zone when the business type changes | vendor-app | Fixed now |

## Round 3 — document (3): admin & vendor

| # | Request | Apps | Status |
|---|---|---|---|
| r3-01 | Restaurants list (and other admin store tables): remove the horizontal-scroll interface so the full table fits the screen without sliding left/right | admin-web | Done |
| r3-02a | Create a 'Stores' section in admin containing Restaurant, Store and Dark store | admin-web | Done |
| r3-02b | In every store type, State -> District -> Zone so admin knows which store is where (filters + create/edit) | admin-web, backend | Done |
| r3-02c | Vendor side uses the same State -> District -> Zone rule when the vendor enters its own data (registration/profile) | vendor-web, vendor-app, backend | Done |
| r3-02d | (defect in r3-02c) Vendor-app registration keeps a hidden zone after switching Food restaurant <-> Grocery store | vendor-app | Fixed now |
| r3-02e | Dark store is activated only from the admin side and is not openly available to vendors | backend, vendor-web, vendor-app, admin-web | Done |
| r3-03a | Keep Category and Product under the Stores section | admin-web | Done |
| r3-03b | (implied by r3-03a) Drill from a store to its own categories and products | admin-web | Fixed now |
| r3-04a | Zone-wise service enable/disable (temporary pause) by admin, with reason (riot/festival/weather presets plus admin-customizable reasons) and when it will reopen | admin-web, backend | Done |
| r3-04b | When the company closes a zone, the vendor application shows 'temporarily closed by company' with the reason and when it reopens | vendor-web, vendor-app, backend | Done |
| r3-04c | (known open item) Delivery partner / driver apps show a zone-pause notice | delivery-app, partner-web, backend | Fixed now |
| r3-05 | Remove the Vendors entry from the People section | admin-web | Done |
| r3-06a | Bug: clicking 'Dalma Ghar' (login as vendor) opened FFC instead | admin-web, vendor-web, backend | Done |
| r3-06b | (found during audit) 'Login as vendor' always shows a false 'Allow pop-ups' error | admin-web | Fixed now |
| r3-07a | Business hours change stays 'approval pending' until admin approves; only then it changes | backend, vendor-web, vendor-app, admin-web | Done |
| r3-07b | Add AM & PM to the hours picker | vendor-web, vendor-app | Done |
| r3-07c | Split-shift hours like the client's sample (several schedules per day, Yes/No working day, Apply to all), since some rural/city outlets close in the afternoon | backend, vendor-web, vendor-app | Done |
| r3-07d | (known open item) Admin dark-store form flattens split-shift hours | admin-web, backend | Fixed now |
| r3-07e | (known open item) Suspended vendor can change hours without approval | backend | Fixed now |
| r3-07f | (found during audit) Admin 'Edit details & location' hours change has no effect once a weekly schedule exists | admin-web, backend | Fixed now |
| r3-08 | Bank account: added once; any later change shows approval pending in the vendor app until admin approves | backend, vendor-web, vendor-app, admin-web | Done |
| r3-09a | Print bill and thermal bill for each order with order id, restaurant name and full details | backend, vendor-web, vendor-app | Done |
| r3-09b | On desktop, a new order rings for 5 minutes | vendor-web, vendor-app, backend | Done |
| r3-09c | Vendor should know about this ring alert beforehand | vendor-web, vendor-app | Done |
| r3-09d | (known open item) Admin UI for vendor ring minutes | admin-web, backend | Done |
| r3-10a | Office staff accounts: name, designation, mobile number, Staff ID, role, email and password | admin-web, backend | Done |
| r3-10b | Every change/add in any section shows the staff member's name, ID and mobile, so we know who did what, when and why | admin-web, backend | Fixed now |
| r3-11a | Live location of all delivery partners and riders on the admin side | admin-web, backend, delivery-app | Done |
| r3-11b | (known open item) Live location of customers who placed an order | backend, admin-web, customer-app-optimized, customer-web-optimized | Fixed now |
| r3-12a | Maximum delivery distance (10 km), customizable | backend, admin-web, customer-web-optimized, customer-app-optimized | Done |
| r3-12b | After ~7-8 km (customizable) an extra delivery charge for the customer | backend, admin-web, customer-web-optimized, customer-app-optimized | Done |
| r3-12c | COD only within X km; beyond that no COD | backend, admin-web, customer-web-optimized, customer-app-optimized | Done |
| r3-13a | Ranks section with Customers and Delivery partners, configurable by the company | admin-web, backend | Done |
| r3-13b | (known open item) Delivery partner can see their own rank | delivery-app, partner-web, backend | Fixed now |
| known-vibrate | (known open item, other PDF) Customer web: tap vibration on Menu / Veg / Filters / profile | customer-web-optimized, customer-app-optimized | Fixed now |
| known-photo-header | (known open item, other PDF) Customer web restaurant page: auto-sliding photo header | customer-web-optimized, customer-app-optimized | Fixed now |
| known-rides-card | (known open item, other PDF) Web Rides: live order card can cover the destination field | customer-web-optimized | Fixed now |
| known-bookmark | (known open item, other PDF) Listing-card bookmark ignores server is_favourite | customer-web-optimized, customer-app-optimized | Fixed now |
| known-help-redirect | (known open item, other PDF) Help sheet guest login lacks redirect back | customer-web-optimized, customer-app-optimized | Fixed now |

## Round 2 — document 1 (20 Nov): reports, payouts, penalties, pricing, customers, riders, referrals, staff

| # | Request | Apps | Status |
|---|---|---|---|
| R1a | Reports: Service selector first, offering Food, Grocery and Ride | admin-web, backend | Done |
| R1b | Reports: Zone selector after Service; 'All zones' shows every vendor across every zone | admin-web, backend | Done |
| R1c | Reports: a single zone shows only that zone's vendors plus the total number of vendors in that zone | admin-web, backend | Done |
| R1d | Same Service -> Zone -> Vendor filtering in the Grocery report | admin-web, backend | Done |
| R2 | Ride report: remove Vendor filter; only Service and Zone | admin-web, backend | Done |
| R3a | Payouts: choose category first - Vendor / Partner / Rider / Grocery Schedule Partner | admin-web, backend | Done |
| R3b | Payouts: after selecting a category show the relevant payout details for it | admin-web, backend | Done |
| R3c | Payouts: 'All statuses' filter | admin-web, backend | Done |
| R5 | Vendor penalties: Zone filter first, then All Vendors, All Reasons, All Statuses | admin-web, backend | Done |
| R5b | Vendor penalties for out of stock / store closed / other issues, deducted from settlement, visible to vendor | backend, admin-web, vendor-web, vendor-app | Done |
| R6a | Pricing: vendor enters only actual price; Vooket adds 20% automatically; vendor original price kept unchanged; customer sees final price | backend, vendor-web, vendor-app, customer-app-optimized, customer-web-optimized | Done |
| R6b | Pricing rounding: fraction > Rs0.50 rounds up, <= Rs0.50 rounds down (100.50->100, 100.51->101) | backend | Done |
| R6c | Pricing: do not display decimal values to customers | customer-app-optimized, customer-web-optimized | Fixed now |
| R6d | Pricing: grocery MRP cap overrides the automatic 20% markup | backend | Client decision |
| C1 | Customer management: name, mobile, customer ID, password (never shown), profile photo, rank/level, COD and Online status, wallet balance in admin | admin-web, backend | Done |
| C2 | Customer cancels twice (any reason) -> COD auto-disabled, Online payment only | backend, customer-app-optimized, customer-web-optimized, admin-web | Fixed now |
| C3 | Online -> COD change must record who changed it (admin/staff name), reason, date and time | admin-web, backend | Done |
| C4 | All changes to customer accounts and payment permissions recorded in admin for future reference | admin-web, backend | Done |
| RM1 | Rider management: name, mobile, rider ID, profile photo, address, email, password (not visible), rating in admin | admin-web, backend | Done |
| RF1 | Restaurants can refer other restaurants | backend, vendor-web, vendor-app | Done |
| RF2 | Delivery partners and riders can also refer restaurants | backend, delivery-app, partner-web | Done |
| RF3 | Referral commission/incentive configurable by admin | admin-web, backend | Done |
| RF4 | Admin shows who referred, which restaurant, incentive amount, status (Pending/Approved/Completed), total earned per referrer | admin-web, backend | Done |
| ST1 | Staff activity tracking: staff name/ID, department/section, which section each staff is working in, daily work done | admin-web, backend | Done |
| ST2 | Staff tasks: assign tasks, statuses Pending/In Progress/Completed/On Hold, start & completion time, daily work report, performance/productivity reports | admin-web, backend | Done |
| MP | Restaurant phone number masked for customers | backend, customer-app-optimized, customer-web-optimized | Done |
| K1 | Admin live map: show live location of customers who placed orders (alongside partners and riders) | admin-web, backend, customer-app-optimized | Fixed now |
| K2 | Delivery partner can see own rank | backend, delivery-app, partner-web | Fixed now |
| K3 | Delivery partner app shows a notice when their zone/service is paused | backend, delivery-app, partner-web | Fixed now |
| K4 | Customer web: tap vibration on Menu / Veg / Filters / profile buttons | customer-web-optimized | Fixed now |
| K5 | Customer web restaurant page: auto-sliding photo header | customer-web-optimized | Fixed now |
| K6 | Admin can set how long the vendor new-order ring plays (ring minutes) | admin-web, backend, vendor-web, vendor-app | Done |
| K7 | Customer web Rides: live order card must not cover the destination field | customer-web-optimized | Fixed now |
| K8 | Restaurant listing-card bookmark should reflect server is_favourite | customer-web-optimized, customer-app-optimized | Fixed now |
| K9 | Help sheet: guest sent to login should come back to Help afterwards | customer-web-optimized, customer-app-optimized | Fixed now |
| K10 | Suspended vendor must not change opening hours without admin approval | backend | Fixed now |
| K11 | Dark-store admin form must keep split-shift (multi-slot) hours | admin-web, backend | Fixed now |
| K12 | Vendor-app registration: switching business type must clear the zone picked for the other service | vendor-app | Fixed now |

## Needs action outside the code

- **Live keys (go-live check):** online payments (Razorpay), SMS/OTP (MSG91), push notifications (Firebase) and email (SMTP) are not configured, so the server runs them on mock providers. Add them under Admin → Integrations. Until then OTPs and pushes are not delivered and online payment is refused.
- **Support email:** still the placeholder support@superapp.com (Admin → Settings → General).
- **Live location of customers (K1 / r3-11b):** on by default with a consent prompt; the client should confirm the wording or switch it off.
- **Grocery MRP cap (R6d):** confirm that capping grocery prices at MRP is acceptable (switch in admin).
- **Delivery charges on the client's test orders:** the ₹161 delivery fee plus ₹169 extra distance on ORD_20261125_873XDJZD come from zone 4's settings (per-km beyond 2 km, plus extra ₹10/km after 8 km). Turn the extra-distance rule off or lower it in Admin → Settings → Delivery distance rules.
- **FSSAI numbers:** only restaurants with a real licence on file show the line; vendors or admin add the rest.
- **Physical-device checks:** vendor printing and the 5-minute ring on a real phone and printer.

## Later requests and completion work (live at 8b095c0)

| # | Request | Status |
|---|---|---|
| M1 | "Picked for you" changes by time of day: breakfast, lunch, evening snacks, dinner (heading + icon change; only dishes for the current meal) | Done |
| M2 | Dish meal-time tags set by vendors (vendor web + vendor app) and admin; untagged dishes inferred from names incl. Odia dishes | Done |
| M3 | Admin can change the meal time windows (Settings → Recommendations) | Done |
| M4 | Demo photos: cooked Chicken Kassa and Machha Jhola (licensed, credited) | Done |
| X1 | KYC / identity documents private (signed links, owner + permitted admin only); old public files blocked and moved | Done |
| X2 | Zone pause / resume push + inbox notifications to vendors, partners and drivers in the zone | Done |
| X3 | Customer live-location consent (ask first, Not now, Stop, settings switch); assigned partner/driver sees it on the active job | Done |
| X4 | User-visible branding renamed to Vooket (app/web titles, Vooket Money, Vooket Gold, panel names) | Done |
| X5 | Admin control for the vendor new-order ring duration (Settings → Vendor alerts) | Done |
| X6 | No horizontal scrolling on admin tables at 1366px (stores, dark stores, zones, staff, reports, penalties, payouts) | Done |
| X7 | Demo "Vooket Gold" plan (₹99 / 30 days) so the Gold strip and Membership screen show | Done (demo values, editable) |
| X8 | Owner answer "let admin choose": GST on the weather surcharge and Gold before/after coupon are switches in Admin → Settings → Pricing options (defaults: no GST, Gold before coupon) | Done |
| X9 | Delivery distance rules have on/off switches in Admin → Settings → Delivery distance rules, and each zone can follow the global rule, set its own value, or switch a rule off | Done |
| X10 | Delivery-partner rank incentive % and dispatch priority editable per rank in Admin → Ranks (0 = no bonus) | Done (verified) |

## Round 4 — WhatsApp chat (25 Nov), live at accb30e

| # | Request | Status |
|---|---|---|
| W1 | Restaurant "Offers" sheet: each coupon with headline, terms, valid-till and a Copy code button (app + web) | Done |
| W2 | "Invite friends" share sheet on the restaurant page: WhatsApp, Copy link, More options (app + web) | Done |
| W3 | Unserved area: Vooket screen with logo, "Made in India / Crafted in Odisha", served-zone map, vote counter (food, grocery, rides) | Done |
| W4 | Admin → Area requests: areas ranked by votes, map, filters, CSV export, "create zone here" | Done |
| W5 | FSSAI licence number under the restaurant name, plus the menu footer with the licence; vendors and admin edit it (14-digit check) | Done; shows only where a licence is filled in (1 of 10 demo restaurants today) |
| W6 | Delivery partner / rider penalty system: admin-managed reasons (10 suggested, custom "Other"), apply, waive, wallet recovery, partner sees a Penalties tab | Done; automatic penalties are off until switched on |
| W7 | Dish chip on listing cards, e.g. "Chicken noodles · ₹240" | Done (large feed cards) |
| W8 | Day / night mode: Light, Dark, Use device setting (customer app + web) | Done |
| W9 | Cut-out category images (transparent, all 46 live food categories) | Done |
| W10 | Restaurant suggestions: "Recommended for you" personalised for signed-in customers (it was not running before) | Done |
| W11 | Coupon congratulations: confetti and "You saved ₹X" banner | Done |
| W12 | Order tracking redesign: status band, live map with mini-map, partner card with tip chips and OTP, delivery details, help, cancel | Done |
| W13 | Bill amounts in lighter grey | Done |
| W14 | Roles & permissions: select all per group, search box, designation edit fixed | Done |
| W15 | Customer Refer & Earn: share code/link, sign-up code, first-order wallet rewards, fraud checks, admin rules and review | Done; live with ₹100 / ₹50 defaults, pause in Admin → Customer Refer & Earn |
| W16 | Rank benefits explained for customers, delivery partners and riders; customer member discount on the bill; rider ranks | Done; see docs/RANK_BENEFITS.md |
| W17 | Cart pages work after the next order round ("Job Order karte he uske baad Cart pages pe thoda kaam hoga") | Later, waiting for the client |

## Completion pass (25 Nov), live at 4d74924

| # | Item | Status |
|---|---|---|
| P1 | Dish chip ("Chicken noodles · ₹240") also on the compact restaurant cards and "Recommended for you" cards | Done |
| P2 | An abandoned online checkout no longer locks the COD tip; stale checkouts expire every 15 minutes (only ones that never reached or failed at the gateway) | Done |
| P3 | Cancelled orders' bill shows "Not charged" / "Refunded" / "Refund in progress" instead of "PENDING" | Done |
| P4 | Live bug: penalty deductions, penalty waivers and Refer & Earn rewards could not be saved on MySQL (wallet type list); fixed and verified | Done |
| P5 | Live bug: outgoing webhook signatures did not match the body sent on MySQL | Done |
| P6 | Database-level write-once protection for money records and penalties switched on (39 triggers), after the full test suite passed on MySQL with them | Done |
| P7 | Every demo dish, product, logo, cover and banner has its own correct, credited photo (was: 12 sweets showing one puri photo, and more); check command added | Done |

## Client decisions still open

- Support email address (currently the placeholder support@superapp.com; set in Admin → Settings → General).
- GST on the weather surcharge, Gold before/after coupon, rank bonuses and distance limits: owner said "let admin choose"; the controls are in place (X8 to X10), values are the admin's to set.
- Grocery MRP cap on the 20% markup (on by default for Legal Metrology).
- Real-device testing of vibration, vendor-app printing and the 5-minute ring.
- Customer rank member discounts are live at the suggested values (Silver 2%, Gold 3%, Platinum 5%, capped); set them to 0 in Admin → Ranks to hold them back.
- FSSAI licence numbers for the demo restaurants (only real licences should be entered).
