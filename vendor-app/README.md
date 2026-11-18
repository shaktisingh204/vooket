# SuperBasket Vendor App (Expo)

Native merchant app for **restaurants, grocery stores and dark stores** (owners and
`dark_store_staff`). Expo SDK 54 + expo-router, same tooling as `customer-app-optimized/`.

## Features

| Area | Screen | API |
| --- | --- | --- |
| Login | `app/login.tsx` — email/password or phone OTP (`role: 'vendor'`) | `POST /auth/login/email`, `POST /auth/otp/send`, `POST /auth/otp/verify` |
| Session | Bearer token in `expo-secure-store`; on 401 the client calls `POST /auth/refresh` once, retries, then signs out | C9 |
| Application status | `app/application-status.tsx` (pending / rejected / suspended) | `GET /vendor/me` |
| Dashboard | today's orders & earnings, open/closed toggle | `GET /vendor/dashboard`, `PATCH /vendor/status` (C8) |
| Orders | tabs New / Active / History (delivered, cancelled) | `GET /vendor/orders` |
| Order detail | accept, reject (with reason), preparing → ready (restaurants); picking → packing → ready (grocery / dark store) | `PUT /vendor/orders/{id}/status`, `POST /vendor/orders/{id}/picking`, `/packing` (C10) |
| New-order alert | looping sound (expo-av) + sticky banner; sources: Reverb `private-vendor.{id}` (`order.new`, `order.cancelled`, `order.status`), Expo push, and polling every 15 s while realtime is disconnected | C2, C3 |
| Menu / products | list, search, availability toggle, edit price & stock, add product with photo (expo-image-picker) | `/vendor/products*`, `PUT /vendor/products/{id}/inventory` |
| Store hours | weekly editor | `GET/PUT /vendor/hours` (C8) |
| Earnings | wallet overview + per-order rows | `GET /vendor/earnings`, `GET /vendor/earnings/orders` (C8) |
| Account / support | profile, store hours, support tickets, logout (revokes push token) | `/support-tickets`, `DELETE /push-tokens` |

Endpoints that are not deployed yet return a friendly message instead of crashing
(e.g. per-order earnings, picking/packing fall back to the generic status endpoint).

## Setup

```bash
cd vendor-app
command npm install
cp .env.example .env   # set EXPO_PUBLIC_API_BASE_URL (must end in /api/v1)
npx expo start         # press a / i, or scan with a development build
```

Environment (see `.env.example`):

- `EXPO_PUBLIC_API_BASE_URL` – backend API base, e.g. `https://api.example.com/api/v1`
- `EXPO_PUBLIC_REVERB_APP_KEY/HOST/PORT/SCHEME` – Laravel Reverb. Leave the key empty to run on polling only.
- `VENDOR_APP_BUNDLE_ID` – iOS bundle id / Android package (default `com.superbasket.vendor`)
- `EAS_PROJECT_ID`, `EXPO_OWNER` – required for EAS builds and Expo push tokens
- `GOOGLE_SERVICES_JSON` – path to `google-services.json` for Android push (FCM)

Push notifications need a physical device and a development/production build
(Expo Go on Android does not support remote push since SDK 53).

## Checks

```bash
npx tsc --noEmit
npx expo config --type public
npx expo install --check
```

## Builds (EAS)

```bash
npx eas login
EAS_PROJECT_ID=<id> npx eas build -p android --profile preview      # internal APK
EAS_PROJECT_ID=<id> npx eas build -p ios --profile production
npx eas submit -p android --profile production
```

The `preview` profile points at the staging API; override `EXPO_PUBLIC_API_BASE_URL`
in EAS environment variables for other environments.

## Structure

```
app/                 expo-router screens ((tabs) = Home, Orders, Menu, Earnings, Account)
src/lib/             api client (refresh + retry), config, secure token storage, realtime, push, sound
src/repositories/    vendor API repository (port of vendor-web/src/repositories/vendor.ts)
src/store/           zustand auth + alert stores
src/hooks/           useNewOrderAlerts (realtime + push + polling)
assets/sounds/       new_order.wav alert tone
```
