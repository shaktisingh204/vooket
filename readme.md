# SuperBasket (Vooket) — Delivery & Ride Super App

A multi-service platform for **food delivery**, **grocery delivery (including
dark stores)** and **ride hailing**, with wallets, commissions, settlements,
coupons, realtime tracking and AI recommendations. One Laravel API serves the
customer, vendor, delivery-partner/driver and admin clients below.

## Apps in this repository

| Path | What it is | Stack |
|------|------------|-------|
| `backend/` | REST API (`/api/v1`), queues, scheduler, realtime broadcasting | Laravel 13, PHP 8.4, MySQL 8, Redis, Laravel Reverb, Sanctum |
| `admin-web/` | Admin panel: users, vendors, partners, drivers, orders, rides, payments, refunds, settlements, dark stores, integrations | React 18 + TypeScript + Vite + Tailwind |
| `vendor-web/` | Vendor / store panel: menu & inventory, orders, hours, earnings | React 18 + TypeScript + Vite |
| `partner-web/` | Delivery partner and driver web panel | React 18 + TypeScript + Vite |
| `customer-app-optimized/` | Customer mobile app (food, grocery, rides, wallet) | Expo SDK 54 + Expo Router |
| `vendor-app/` | Vendor / store mobile app | Expo |
| `delivery-app/` | Delivery partner & driver mobile app (background GPS, push) | Expo |
| `customer-web-optimized/` | Customer web app (frozen; outside the current scope) | React 18 + Vite |

Supporting folders:

```
docs/              Architecture notes, gap analysis, DEPLOYMENT.md runbook
infrastructure/    nginx (Docker edge + VPS + SPA) and supervisor configs
scripts/           One-off maintenance scripts
docker-compose.yml Production-style stack (nginx, php-fpm, queue, scheduler, Reverb, MySQL, Redis, web panels)
.github/workflows/ CI: backend tests + Pint, web typecheck/build, mobile typecheck
```

## Services

- **Food delivery** — restaurants, menus with options, cart, checkout, live order tracking
- **Grocery delivery** — stores and dark stores, inventory, delivery slots, picking/packing
- **Ride hailing** — fare estimates, driver dispatch, live ride tracking, SOS, receipts
- **Wallet & payments** — double-entry ledger, Razorpay top-up and checkout, refunds
- **Commissions & settlements** — per vendor/service rules, payouts to vendors, partners and drivers
- **Coupons & promotions**, banners, notifications (push, SMS, email)
- **Realtime** — Laravel Reverb private channels for orders, rides, offers and notifications, with polling fallback
- **AI** — recommendations, suggestions and an assistant

## Local development

### Prerequisites

PHP 8.4 + Composer 2, Node.js 22, MySQL 8, Redis 7. (Or run the whole stack
with Docker — see below.)

### Backend

```bash
cd backend
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed        # local only: includes demo data
php artisan storage:link
composer run dev                  # or: php artisan serve
# in separate terminals when you need them:
php artisan queue:work
php artisan schedule:work
php artisan reverb:start
```

Tests: `php artisan test` (SQLite in memory). Code style: `vendor/bin/pint`.

### Web panels

```bash
cd admin-web       # or vendor-web / partner-web
cp .env.example .env   # VITE_API_BASE_URL=http://localhost:8000/api/v1
npm install
npm run dev            # admin 5174, vendor 5175, partner 5177
```

Typecheck: `npx tsc -b`. Production build: `npm run build` (set
`VITE_API_BASE_URL`; the localhost default is only used by the dev server).

### Mobile apps

```bash
cd customer-app-optimized   # or vendor-app / delivery-app
cp .env.example .env        # EXPO_PUBLIC_API_BASE_URL=http://<your-LAN-IP>:8000/api/v1
npm install
npx expo start
```

Typecheck: `npx tsc --noEmit`. Store builds use EAS (`eas build --profile production`).

### Docker

```bash
cp .env.docker.example .env
cp backend/.env.example backend/.env   # set APP_KEY and providers
docker compose up -d --build
```

## Deployment

See **[docs/DEPLOYMENT.md](docs/DEPLOYMENT.md)** for server requirements,
environment variables, first-deploy steps, Reverb/queue/scheduler, TLS, CORS,
EAS mobile builds, the store submission checklist and credential rotation.
