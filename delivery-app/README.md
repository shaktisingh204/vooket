# SuperBasket Partner (delivery-app)

Native Expo app (SDK 54, expo-router) for **delivery partners** and **ride drivers** — one app, two roles.
Bundle id / package: `com.superbasket.partner` (override with `APP_BUNDLE_ID`).

## Features

- Login with mobile OTP (`/auth/otp/send|verify` with `role: delivery_partner|driver`) or email + password.
  Token stored in `expo-secure-store`; on a 401 the client calls `POST /auth/refresh` once, retries, else logs out.
- Registration for either role (`/auth/partner/register`), then KYC document upload (camera / gallery / PDF)
  while the application is pending; application status screen with resubmit.
- Home: online/offline toggle, background location (expo-location + expo-task-manager, Android foreground
  service notification). ~10 s cadence on an active job, ~30 s idle, stopped when offline or logged out.
  Posts to `/delivery-partner/location` or `/driver/location`.
- Incoming offer modal with countdown, looping sound + vibration, accept / reject. Offers arrive through
  Reverb (`offer.new` on `private-partner.{id}` / `private-driver.{id}`), push notifications (Expo push token
  registered via `POST /push-tokens`), with polling as fallback (8 s when the socket is down, 30 s when live).
- Active delivery: navigate to store → confirm pickup → navigate to customer → arrived → COD collect/settle →
  delivery OTP → optional proof photo → complete. Grocery multi-stop trips show the current stop.
- Active ride: navigate to pickup → arrived → customer OTP (starts trip) → navigate to drop → cash collect/settle → complete.
- Navigation launcher: Google Maps app (Android intent / iOS `comgooglemaps://`), Apple Maps fallback on iOS, web fallback.
- Earnings (today / week / month / all + per delivery; per ride via `GET /driver/earnings/rides`),
  wallet balance, transactions and payouts (withdraw), support tickets (`/partner|driver/support-tickets`,
  falls back to `/support-tickets`), profile, role switch, logout.

## Run

```bash
cd delivery-app
command npm install
cp .env.example .env          # set EXPO_PUBLIC_API_BASE_URL (+ Reverb vars if available)
npx expo start                # Expo Go works for most screens
```

Background location, the foreground service and push tokens need a **development build**
(Expo Go cannot run background location tasks on Android):

```bash
npx expo run:android          # or: eas build --profile development --platform android
npx expo run:ios
```

Checks:

```bash
npx tsc --noEmit
npx expo config --type prebuild
```

## Build (EAS)

```bash
eas build --profile preview --platform android      # internal APK
eas build --profile production --platform all
```

Set `EAS_PROJECT_ID` (required for Expo push tokens) and optionally `EAS_OWNER`, `APP_BUNDLE_ID`,
`APP_NAME`, `GOOGLE_MAPS_ANDROID_API_KEY` as EAS environment variables.

## Environment

| Variable | Purpose |
| --- | --- |
| `EXPO_PUBLIC_API_BASE_URL` | Backend base incl. `/api/v1` |
| `EXPO_PUBLIC_REVERB_APP_KEY/HOST/PORT/SCHEME` | Laravel Reverb; empty key = polling only |
| `APP_BUNDLE_ID`, `APP_NAME` | Store identity (defaults `com.superbasket.partner`) |
| `EAS_PROJECT_ID`, `EAS_OWNER` | EAS project; needed for push |
| `GOOGLE_MAPS_ANDROID_API_KEY` | Optional, only if map views are added |

## Layout

- `app/` — routes: `(auth)/login`, `(auth)/register`, `status`, `(tabs)/{home,earnings,wallet,support,profile}`, `support/[id]`
- `src/api/` — client (token, refresh), repositories ported from `partner-web/src/repositories`, types
- `src/services/` — `location` (background task), `realtime` (Pusher-protocol client for Reverb), `push`, `sound`, `navigation`
- `src/components/` — UI kit, `OfferModal`, `DeliveryJob`, `RideJob`
