# Vooket proposal compliance report

## 1. Headline

**Overall: 90% complete. 394 of 438 requirements are built, or built and waiting only on the client's keys.**

| Status | Count | Share |
|---|---|---|
| ✅ Done (works today) | 341 | 77.9% |
| 🔑 Built, needs client keys/accounts | 53 | 12.1% |
| 🟡 Partial | 41 | 9.4% |
| ❌ Missing | 3 | 0.7% |
| **Total scored** | **438** | |

How we counted: 446 rows were checked. Six admin dark-store rows in §4.2 repeat items in §6.2, so each pair was merged into one row. Two information-only notes about the extra browser apps (vendor-web and partner-web) are not proposal items and are not scored.

**Verdict.** The platform is largely built. All three mobile apps, the Admin Panel and the backend exist. The food, grocery and ride journeys work end to end today with cash and wallet payment. All 1,455 backend tests pass.

The 53 🔑 items are already written but cannot go live until the client provides accounts and keys: Razorpay, MSG91, Firebase/APNs, email, an AI key and the two app store accounts. One of these matters for the demo. Until MSG91 is set up, no new customer can sign up in the app, so demos depend on seeded accounts.

Most of the remaining work sits in four places:
- **Vendor mobile app back office.** Editing the profile and menu, managing categories and add-ons, deleting items and requesting payouts are only in vendor-web, a browser app the proposal does not include.
- **A few real bugs.** Settlement records never close. A coupon can be applied to the wrong cart. Drivers cannot see their uploaded documents. The kitchen cannot see the add-ons a customer chose.
- **Missing pieces.** Reports, UI tests for the apps, and two admin screens: adding a delivery partner and managing dark-store products.
- **AI items.** Voice, AI cart suggestions, and offer and ride suggestions. The client should confirm whether these were in the approved AI scope.

There are also go-live tasks: remove secrets from git history, stop the silent fallback to fake (mock) payments, and replace the placeholder branding. In short, it is ready to demo but not yet ready for sign-off or go-live.

## 2. Per-application summary

| Application | ✅ Done | 🔑 Needs client | 🟡 Partial | ❌ Missing | Total | % (✅+🔑) |
|---|---|---|---|---|---|---|
| Customer app | 93 | 14 | 4 | 0 | 111 | 96% |
| Vendor app | 37 | 2 | 17 | 0 | 56 | 70% |
| Delivery / Driver app | 53 | 4 | 2 | 0 | 59 | 97% |
| Admin panel | 92 | 3 | 1 | 1 | 97 | 98% |
| Backend / platform (incl. maps, DB, security, §9.1 components, §10–11 terms) | 44 | 4 | 8 | 0 | 56 | 86% |
| AI | 6 | 1 | 5 | 1 | 13 | 54% |
| Notifications (incl. OTP integration) | 0 | 21 | 0 | 0 | 21 | 100% |
| Testing / Deployment | 16 | 4 | 4 | 1 | 25 | 80% |
| **Total** | **341** | **53** | **41** | **3** | **438** | **90%** |

All notifications are built. None reach phones yet, because push needs the client's Firebase and APNs keys. The customer app's in-app notification list works now.

## 3. Requirement status by proposal section

Rows with the same status and no special note are grouped together. Flow steps are grouped into one row per status.

### 2.3 Platform user roles
| Requirement | Status | Note |
|---|---|---|
| Customer: own profile, orders, rides, payments, addresses | ✅ | The "Payment settings" screen is a placeholder (see 3.5) |
| Restaurant: own menu, orders, earnings | 🟡 | Orders and earnings work. Menu editing in the app is limited: no delete, categories or add-ons |
| Grocery vendor · Dark store operator · Delivery partner · Ride driver · Admin | ✅ | |

### 3 Customer app
| Requirement | Status | Note |
|---|---|---|
| Identity, addresses, payment methods, wallet and history shared across modules | 🟡 | Everything is shared except saved payment methods, whose screen only says "coming soon" |

### 3.1 Registration & profile
| Requirement | Status | Note |
|---|---|---|
| Mobile number registration | 🔑 | Needs MSG91. No new customer can sign up until then. The Terms and Privacy links only show a toast |
| OTP verification | 🔑 | Needs MSG91 |
| Login | ✅ | Password login works now. OTP login needs MSG91. Google sign-in needs the client's Google IDs |
| Logout · Account management · Name · Profile picture · Saved addresses (Home/Work) · Order history · Ride history | ✅ | |
| Account recovery | 🔑 | The reset email needs an email provider. Customers without an email can only get back in through OTP login |
| Profile creation | 🔑 | Only possible through sign-up (MSG91) or Google sign-in |
| Profile: mobile | 🔑 | Changing the number needs an SMS OTP |
| Profile: email | 🔑 | Changing the email needs an emailed code |
| Settings | ✅ | The "Language" row is fixed to English (single language by design) |

### 3.2 Food ordering
| Requirement | Status | Note |
|---|---|---|
| Restaurant listing | ✅ | Minor: the cuisine filter is not sent to the server |
| Restaurant details · Search · Category browsing · Menu listing | ✅ | |
| Food item details | ✅ | A shared or deep link to an item shows "not found" |
| Item customisation | ✅ | Customers can customise. Vendors cannot create add-ons in the app |
| Add/remove items · Quantity · Cart calculation · Delivery charges · Taxes/charges · Coupons | ✅ | |
| Order placement | ✅ | Cash on delivery and wallet work |
| Online payment | 🔑 | Needs Razorpay keys and a native app build |
| Order confirmation · Live delivery tracking · Order history · Ratings & reviews | ✅ | |
| Order status tracking | ✅ | In-app updates work. Push needs Firebase |
| Reorder | ✅ | Only on the history list, not on a completed order's page |
| Flow: Restaurant → Menu → Cart → Restaurant accepts → Preparation → Partner assigned → Pickup → Delivery → Completed | ✅ | A delivery partner is only offered the job once the restaurant marks the order Ready |
| Flow: Payment step | 🔑 | Cash and wallet work now. Card/UPI needs Razorpay |

### 3.3 Grocery
| Requirement | Status | Note |
|---|---|---|
| Store listing | ✅ | Hard to find: the grocery home auto-picks the nearest store and has no "switch store" option |
| Store details | ✅ | Shows only the first page of products, with no in-store search |
| Product categories · Product search · Pricing | ✅ | |
| Product details | ✅ | Stock is not shown. Deep links fail |
| Live availability | ✅ | Updates when the screen reloads, not live |
| Add to cart with stock check · Quantity · Cart · Delivery address · Order placement | ✅ | |
| Coupon/offer | 🟡 | **Bug:** if the food cart also has items, the coupon can be applied to the food cart instead |
| Payment | 🔑 | Card/UPI needs Razorpay. Cash and wallet work |
| Order status | ✅ | Picking and packing both show as "Preparing" |
| Delivery tracking · Order history · Ratings | ✅ | |
| Flow: Store → Products → Cart → Store accepts → Picking → Packing → Delivery partner → Delivered | ✅ | |
| Flow: Payment step | 🔑 | Razorpay |

### 3.4 Ride
| Requirement | Status | Note |
|---|---|---|
| Pickup/destination · Map selection · Fare estimate · Booking · Driver details | ✅ | |
| Driver assignment | ✅ | Alerts to drivers when their app is in the background need push |
| Ride status · Live trip tracking · Navigation · Cancellation | ✅ | The customer sees the route and ETA. Turn-by-turn directions are in the driver app |
| Payment | 🔑 | Cash and wallet work. Online payment needs Razorpay |
| Ride receipt · Driver rating · Ride history | ✅ | |
| Flow: Pickup → Destination → Fare → Book → Matching → Accept → Pickup → Trip started → Completed | ✅ | |
| Flow: Payment / rating step | 🔑 | Rating works. Online payment needs Razorpay |

### 3.5 Common customer features
| Requirement | Status | Note |
|---|---|---|
| Push notifications | 🔑 | Needs Firebase/APNs. The in-app list works |
| Payment integration | 🔑 | Razorpay |
| Wallet & payment history | 🟡 | The wallet works. "Payment settings" is a placeholder, there is no combined payment history, and only the first page of transactions loads |
| Coupons and offers | 🟡 | Ride promos are shown but cannot be used. Same cart coupon bug as 3.3 |
| Order history · Ride history · Live tracking · Ratings · Saved addresses · Search · Profile management | ✅ | |
| Customer support | ✅ | Tickets can only be raised from an order or ride. There is no general "new ticket" |

### 4 Vendor / Store app
| Requirement | Status | Note |
|---|---|---|
| One app for restaurants, grocery and dark stores, separate from delivery | ✅ | |

**4.1 Restaurant**
| Requirement | Status | Note |
|---|---|---|
| Profile · Business information | 🟡 | Read-only in the app. Editable only in vendor-web |
| Address / location | 🟡 | No address or map editing in the app |
| Contact information | 🟡 | Cannot be edited, and the app shows the login contact rather than the business contact |
| Operating hours · Restaurant status (open/closed) | ✅ | |
| Add food items | ✅ | Platform categories only |
| Edit food items | 🟡 | Only name, price and image can be changed |
| Delete food items | 🟡 | Not in the app |
| Food categories | 🟡 | No category management |
| Pricing · Availability | ✅ | |
| Item images | ✅ | Images cannot be removed |
| Customisation options | 🟡 | Add-ons and sizes cannot be created in the app |
| New order notification | 🔑 | Sound and banner work while the app is open. Background alerts need push |
| View order | 🟡 | **Bug:** the kitchen does not see the customer's chosen options or add-ons |
| Accept/reject · Status updates · Completed/cancelled | ✅ | |
| Order history | ✅ | No date or search filter |
| Order-wise earnings · Commission · Earnings history | ✅ | |
| Settlement information | ✅ | Totals only. "Total settled" always shows ₹0 (see 11.3) |

**4.2 Grocery store & dark stores**
| Requirement | Status | Note |
|---|---|---|
| Store profile · Store information · Location | 🟡 | Read-only in the app |
| Operating hours · Store availability | ✅ | |
| Add products | ✅ | Unit, MRP and min/max quantity cannot be set |
| Edit products · Delete products · Categories | 🟡 | Only in vendor-web |
| Pricing · Images · Product availability | ✅ | No MRP field, and images cannot be removed |
| Stock quantity · In/out of stock · Inventory update | ✅ | |
| Low-stock indication | 🟡 | No indicator and no threshold setting in the app |
| New order notification | 🔑 | Background alerts need push |
| Accept/reject · Picking · Packing · Ready for pickup · Order history | ✅ | |
| Order details | ✅ | Chosen options are not shown (same bug as 4.1) |
| Order earnings · Commission · Settlement · Earnings history | ✅ | Dark-store staff see an Earnings tab that shows an error |
| Dark stores controlled from Admin Panel | ✅ | |
| Admin configures dark store information | ✅ | Admin can set one opening window only, not a weekly schedule |
| Assigned staff run picking/packing in the vendor app | ✅ | Staff log in with a password set by admin, or OTP (MSG91) |
| Admin create / location / status / products / orders / staff | — | Merged into 6.2 Dark store management |

### 5 Delivery / Driver app
| Requirement | Status | Note |
|---|---|---|
| One app for two roles, with role-based access | ✅ | |
| Partner registration | 🔑 | Needs MSG91. For the demo, the OTP requirement can be switched off |
| Login · Profile · Verification status · Account status | ✅ | |
| Vehicle / basic information | ✅ | Vehicle type cannot be changed later |
| Online/offline · Accepting requests · Availability status | ✅ | |
| New request alert | ✅ | Background alerts need push |
| Pickup location · Customer/store info · Distance · Accept/reject | ✅ | |
| Store location (pickup) | ✅ | Text plus a navigate button. No in-app map |
| Pickup navigation · Pickup confirmation · Order status | ✅ | |
| Customer location · Delivery navigation · Live location · Delivery status | ✅ | |
| Delivery completion | ✅ | Risk: once the cash-on-delivery limit is passed, the app says "top up" but has no top-up screen |
| Daily · Per-delivery · History · Settlement | ✅ | No wallet top-up screen |
| Driver registration | 🔑 | MSG91 |
| Driver profile · Vehicle info · Availability | ✅ | |
| Driver verification | 🟡 | **Bug:** a driver's uploaded documents never appear ("No documents uploaded yet") |
| Incoming request · Pickup · Destination · Ride estimate · Accept/reject | ✅ | Shows the gross fare and no trip duration |
| Navigate to pickup · Customer pickup (OTP) · Start · Live tracking · Navigate to drop · Complete | ✅ | Rides paid online wait for Razorpay |
| Per-ride · Daily · History · Settlement | ✅ | Drivers have no date filter |
| Registration & OTP (shared) | 🔑 | MSG91 |
| Document verification (shared) | 🟡 | Same driver bug |
| Availability engine · Background location · Job requests · Navigation launcher · Earnings views | ✅ | |
| Notifications | 🔑 | Push needs Firebase/APNs and EAS. No notification inbox screen |
| Support | ✅ | Two bugs: every ticket is filed as "other", and admin replies look like the partner wrote them |

### 6 Admin Panel
| Requirement | Status | Note |
|---|---|---|
| Everything visible, auditable, controllable | ✅ | |
| Dashboard: customers, restaurants, grocery stores, dark stores, partners, drivers, food orders, grocery orders, rides, revenue, commission, pending issues, operations stats | ✅ | Fixed to the last 7 days (see Reporting) |
| Live boards: in-progress orders, active rides | ✅ | |
| Customers: view · search · profiles · order/ride history · account status · complaints | ✅ | |
| Restaurants: add · edit · approve/reject · status · orders · info · performance | ✅ | Performance shows lifetime totals only |
| Grocery stores: add · approve · status · products · inventory · orders · info | ✅ | Inventory is view-only |
| Dark stores: create · locations & status · monitor orders · staff | ✅ | No map picker. Admin types latitude and longitude |
| Dark stores: products & inventory | 🟡 | No admin screen to add or edit products or stock |
| Delivery partners: add | ❌ | Partners can only self-register |
| Delivery partners: manage · verify · approve · availability · history · earnings · monitor | ✅ | No live map |
| Drivers: manage · verify · approve · vehicle · status · history · earnings · account | ✅ | Verification is one flag for the whole account, not per document |
| Food orders: view · search · details · monitor · cancel · history | ✅ | No date filter and no status timeline |
| Food orders: refunds | 🔑 | Wallet refunds work. Card/UPI refunds need Razorpay |
| Grocery orders: view · processing · picking/packing · delivery · cancel · history | ✅ | |
| Grocery orders: refunds | 🔑 | Same as food |
| Rides: active · completed · status · driver/customer info · cancellations · issues (SOS) | ✅ | |
| Rules are configuration, not code | ✅ | Advanced commission rules have no admin screen |
| Restaurant / grocery / platform commission · Delivery charges · Ride fares · Offers · Taxes · Partner earnings · Coupons | ✅ | |
| Settlement information | ✅ | Payouts are marked paid by hand, as agreed. See the 11.3 bug |
| Payment records | ✅ | No filter by service or date |
| Transaction status · Failed payments · Refund status · Settlement records | ✅ | |
| UPI / cards / gateway methods | 🔑 | Razorpay |

### 7.1 AI
| Requirement | Status | Note |
|---|---|---|
| AI is optional; the platform works without it | ✅ | |
| Food & grocery recommendations | ✅ | Preferences are learned from orders. Users cannot set them |
| Proactive suggestions | 🟡 | No offer suggestions, and only a narrow ride suggestion |
| AI assistant | ✅ | Uses template replies until an AI key is added |
| Smart search · Recipe-to-grocery | ✅ | |
| AI cart recommendations | 🟡 | The cart's "Complete your meal" is a plain list, not AI |
| Personalised ride suggestions | 🟡 | One breakfast-time commute card, and none on the rides screen |
| Voice assistant | ❌ | The mic icon does nothing |
| Cross-vertical insights | 🟡 | Ride patterns do not affect delivery timing |

### 7.2 Notifications
| Requirement | Status | Note |
|---|---|---|
| Customer: order placed, accepted, prepared, partner assigned, out for delivery, delivered, ride accepted, driver arriving, ride completed | 🔑 | All built. The in-app list works. Push to phones needs Firebase/APNs |
| Vendor: new order, cancellation, status updates | 🔑 | Alert works while the app is open. Cancellations update silently. No inbox |
| Delivery partner: new request, pickup, delivery | 🔑 | New requests appear in the app. The others are push only |
| Driver: new ride, customer pickup, trip updates | 🔑 | Same as delivery partner |

### 7.3 Maps & location
| Requirement | Status | Note |
|---|---|---|
| Address · Pickup · Destination · Driver location · Delivery tracking · Ride tracking · Navigation · Location sent only while online | ✅ | |
| Restaurant/store location | 🟡 | The vendor app has no map. Admin types coordinates |
| Distance/ETA calculated on the server | 🟡 | Before checkout, the app works out its own straight-line ETA |

### 8.1 Core backend
| Requirement | Status | Note |
|---|---|---|
| One central backend for all apps | ✅ | |
| Authentication | 🔑 | OTP sign-up and login need MSG91 |
| User · Role · Restaurant · Store · Product · Inventory · Order · Delivery assignment · Ride · Driver management | ✅ | |
| Payment processing | 🔑 | Razorpay. Cash and wallet work |
| Commission · Coupons · Location & tracking · AI services · Admin controls | ✅ | |
| Notifications | 🔑 | Firebase/APNs, SMTP, MSG91 |
| Reporting | 🟡 | No report pages, no date range and no export |

### 8.2 Database · 8.3 Security
| Requirement | Status | Note |
|---|---|---|
| Central database for all entities | ✅ | |
| Financial records written once | 🟡 | Only the journal tables are protected. Settlement, commission and wallet rows are edited in place |
| Every state change timestamped and attributed | 🟡 | Settings, feature flags, coupons, catalogue toggles and payout status changes do not record who made them |
| Role-based access · Encrypted transport and token expiry · Server-side checks · Hashed credentials, no card data · Restricted KYC documents | ✅ | |
| Audit log of sensitive admin actions | 🟡 | Same gaps as above, and KYC document downloads are not logged |

### 8.4 Testing · 8.5 Deployment
| Requirement | Status | Note |
|---|---|---|
| Functional · API · Auth · Order · Grocery · Ride · Role-access · Location · Regression (CI) · Bug fixing | ✅ | 1,455 backend tests pass |
| UI testing | ❌ | No UI tests for the apps or admin, and no test report |
| Payment testing | 🔑 | Only against a mock gateway |
| Notification testing | 🔑 | Only against mocks |
| Basic performance validation | 🟡 | No checks for the vendor, delivery or admin apps, and no load test |
| Cross-app consistency | 🟡 | No recorded test with all four apps. Demo APKs have no realtime settings, so they refresh by polling only |
| Production configuration | 🟡 | Secrets and SQL dumps containing personal data are still in git history. Rotate and purge before go-live |
| Backend deploy · Database setup · App builds · Environment config · Deployment help | ✅ | |
| Store submission | 🔑 | Needs the client's Play and App Store accounts |
| Store accounts and fees stay with client | 🔑 | The client creates and owns them |

### 9.1 Included components
| Requirement | Status | Note |
|---|---|---|
| Customer app · Vendor app · Delivery/Driver app · Admin panel · Backend/API · Food · Grocery · Ride modules | ✅ | All exist. Feature gaps are listed above |
| Database design & setup | ✅ | The production runbook does not load default settings, zones or categories |
| Payment gateway integration | 🔑 | **Go-live risk:** without keys, the app silently "pays" through the mock gateway |
| Maps / GPS integration | ✅ | Move the Maps key to the client's Google account. Set the Android key in EAS |
| OTP integration | 🔑 | MSG91 |
| Notification integration | 🔑 | Firebase/APNs, SMTP |
| AI integration | 🟡 | See 7.1 |
| AI provider key wiring | 🔑 | Needs the client's AI key |
| Testing & bug fixing | 🟡 | No automated tests for the apps |
| Deployment support | ✅ | |
| "Integration only": client plugs in its own keys | ✅ | Missing keys fall back to mock without warning. Add a go-live check |

### 10.3 / 11.3 Delivery terms
| Requirement | Status | Note |
|---|---|---|
| Single language · Single currency (INR) | ✅ | |
| Platform generates settlement records | 🟡 | **Bug:** settlements are never marked paid. "Total settled" stays ₹0 and "Due" never goes down |
| Client does bank transfers manually | 🟡 | Works for drivers and partners. Vendors can only request a payout in vendor-web. No bank reference (UTR) field |
| No automated payouts | ✅ | Hide the unused RazorpayX entry in Integrations |
| No customer web portal | ✅ | |
| Branding from client | 🔑 | Placeholder "SuperBasket" name and app IDs |

## 4. What is left to build

### Must-have for client sign-off (in priority order)
| # | Task | Effort | Closes |
|---|---|---|---|
| 1 | Fix the settlement lifecycle: link payouts to settlements, mark them paid, correct the vendor totals | M | 11.3 settlement records, vendor settlement figures |
| 2 | Vendor app payouts: bank details form, payout request, settlement and payout history | M | 11.3 manual transfer workflow |
| 3 | Show the customer's chosen options and add-ons (and correct line totals) on vendor order screens | S | 4.1 View order, 4.2 Order details |
| 4 | Apply and remove coupons on the correct cart (food or grocery) | S | 3.3 Coupon, 3.5 Coupons (part) |
| 5 | Show drivers' uploaded documents and their status in the delivery app | S | 5.2 Verification, 5.3 Document verification |
| 6 | Vendor app profile and store editing: business info, contact, logo/cover, address with map pin | M | 4.1 Profile/Business/Address/Contact, 4.2 Store profile/info/location, 7.3 store location |
| 7 | Vendor app menu and catalogue: full edit, delete, remove image, category management, add-on/option groups, unit and MRP fields | L | 2.3 Restaurant, 4.1 Edit/Delete/Categories/Customisation, 4.2 Edit/Delete/Categories |
| 8 | Low-stock indicator and threshold in the vendor app | S | 4.2 Low-stock |
| 9 | Admin: add (onboard) a delivery partner | M | 6.2 Add partners |
| 10 | Admin: dark-store product, price and stock management | M | 6.2 / 4.2 Dark store products & inventory |
| 11 | Reports: date-range dashboard, breakdown by service, vendor and zone, CSV export | M | 8.1 Reporting |
| 12 | Close the audit and attribution gaps: settings, flags, coupons, catalogue toggles, banners, payout status, KYC downloads | M | 8.2 State changes, 8.3 Audit logging |
| 13 | Write-once finance: record corrections as new adjustment entries instead of editing rows (or agree revised wording with the client) | L | 8.2 Financial records |
| 14 | Customer "Payment settings": hide the placeholder (S) or build saved methods and a combined payment history, and page the wallet list (M) | S/M | 3 Shared payment methods, 3.5 Wallet & history |
| 15 | Allow ride coupons at booking | M | 3.5 Coupons (part) |
| 16 | Use the server's distance and ETA quote in the cart and grocery home | M | 7.3 Server-side ETA |
| 17 | UI smoke tests for the 3 apps and admin, a written test plan and report, and one recorded run of the same order across all four apps | L | 8.4 UI testing, Cross-app consistency, 9.1 Testing |
| 18 | Basic load test of the API and quick performance checks on the vendor, delivery and admin apps | M | 8.4 Performance |
| 19 | Go-live hygiene: rotate secrets, purge git history, block mock payments in production, add realtime settings to demo builds | S | 8.5 Production config, 9.1 payment risk |
| 20 | Remove or wire up the dead mic button | S | 7.1 Voice (minimum) |

Tasks 6 and 7 are the largest. If the client accepts vendor-web for back-office work, both are closed by agreement and need no build work. That would also cover about 13 of the 17 vendor 🟡 items.

### Nice-to-have (AI items need scope confirmation; the proposal calls them "future enhancements")
| Task | Effort | Closes |
|---|---|---|
| Voice assistant (speech in and out) | L | 7.1 Voice |
| AI cart suggestions using the existing "frequently bought together" logic | M | 7.1 Cart recommendations, 9.1 AI |
| Offer and coupon suggestions | M | 7.1 Proactive suggestions, 9.1 AI |
| Ride suggestions from ride history on the rides screen | M | 7.1 Personalised rides, 9.1 AI |
| Ride patterns feeding delivery timing | L | 7.1 Cross-vertical |
| Admin map picker for store locations | S | 7.3 (admin side) |
| Bank reference (UTR) field and stricter bank-details check on payouts | S | 11.3 transfer workflow (polish) |

### Quick fixes on items already marked ✅ (recommended before the demo)
- Delivery app support: send the ticket category correctly and fix which side admin replies appear on (S)
- Hide the Earnings tab and tile from dark-store staff (S)
- Wallet top-up screen in the delivery app, to clear the cash-limit dead end (M)
- Reorder button on completed orders, a "switch store" option on the grocery home, and Picking/Packing steps for grocery (S each)
- Working Terms and Privacy links on sign-up, and a correct picking/packing count on the vendor dashboard (S)
- Product page via deep link, which needs a single-product API (M)
- Notification inbox in the vendor and delivery apps (M)
- Admin: commission-rules screen, payment filters, order date filter and status timeline (S–M)
- Production runbook: load default settings, zones and categories (S)

## 5. Waiting on the client

| Account / key to provide | What it unblocks | Items |
|---|---|---|
| **Razorpay** (key ID, key secret, webhook secret) plus a native app build | Card/UPI checkout for food, grocery and rides, wallet top-ups, refunds to card/UPI, live payment testing | 13 |
| **MSG91** (auth key, OTP template ID, delivery-OTP flow ID, DLT-approved templates) | Customer sign-up and OTP login, phone number change, partner and driver registration, staff OTP login, delivery OTP by SMS, and recovery for customers without an email | 9 |
| **Email / SMTP** (e.g. Brevo) | Password reset emails, email change codes, support reply emails | 2 |
| **Firebase project** (google-services.json, FCM v1 key) plus **Apple APNs key** and **Expo/EAS project IDs** for each app | All 18 §7.2 notifications on phones, customer push, vendor new-order alerts in the background, partner and driver offers in the background, notification testing | 25 |
| **AI provider key** (Gemini or Anthropic) | Natural-language assistant replies | 1 |
| **Google Play Console, Apple Developer / App Store Connect, Expo account** | Store submission and publishing rights | 2 |
| **Branding pack** (name, logo, icons, splash, app IDs, support phone and email) | Replacing the "SuperBasket" placeholders before store submission | 1 |
| **Total** | | **53** |

Also needed from the client, though not counted as blockers:
- Google OAuth client IDs, to switch on optional Google sign-in.
- A Google Maps key on the client's own Google Cloud account, to replace the demo key before handover.

Demo tip: until MSG91 is set up, use seeded customer accounts. For partner and driver sign-up, the OTP requirement can be switched off on the server.