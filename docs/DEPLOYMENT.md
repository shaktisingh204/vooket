# Deployment Runbook

This runbook covers the Laravel API (`backend/`), the static web panels
(`admin-web/`, `vendor-web/`, `partner-web/`) and the Expo mobile apps
(`customer-app-optimized/`, `vendor-app/`, `delivery-app/`).

There are two supported ways to run the backend:

- **Docker Compose** (`docker-compose.yml` at the repo root): nginx, php-fpm,
  queue worker, scheduler, Reverb, MySQL 8 and Redis in one stack.
- **Plain VPS** (PHP-FPM + nginx + supervisor), using the configs in
  `infrastructure/nginx/` and `infrastructure/supervisor/`.

---

## 1. Server requirements

| Component | Version / notes |
|-----------|-----------------|
| OS | Ubuntu 22.04/24.04 LTS (or any host that runs Docker 24+ with Compose v2) |
| CPU / RAM | 2 vCPU / 4 GB minimum for a single-box deploy (MySQL + Redis + PHP) |
| PHP | 8.4 (8.4.1 or later; the lock file pins Symfony 8) with `pdo_mysql`, `redis` (phpredis), `gd`, `intl`, `bcmath`, `zip`, `exif`, `pcntl`, `opcache`, `mbstring`, `curl`, `xml`, `fileinfo` |
| Composer | 2.x |
| MySQL | 8.0+ (`utf8mb4` / `utf8mb4_unicode_ci`) |
| Redis | 7.x (cache, queues, Reverb scaling) |
| Node.js | 22 LTS (only to build the web panels; not needed at runtime) |
| nginx | 1.24+ |
| TLS | Let's Encrypt (certbot) or a managed load balancer / Cloudflare |

Open ports: 80/443 publicly. Keep MySQL (3306), Redis (6379), PHP-FPM (9000)
and Reverb (8080) private — nginx proxies Reverb under `/app` and `/apps`.

DNS, one record each (names are examples):

- `api.example.com` — API, `/storage` uploads and Reverb websockets
- `admin.example.com`, `vendor.example.com`, `partner.example.com` — web panels

---

## 2. Environment variables

Laravel reads `backend/.env`; start from `backend/.env.example` (every key is
documented there). Never commit `.env`. The variables that must be set for
production:

### Core

| Variable | Value |
|----------|-------|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | `php artisan key:generate --show` (new key; see section 9) |
| `APP_URL` | `https://api.example.com` (media URLs are built from it at read time) |
| `MEDIA_REWRITE_HOSTS` | Optional. Old API hosts whose stored `/storage/...` URLs should be served from `APP_URL` |
| `LOG_CHANNEL` / `LOG_LEVEL` | `daily` (VPS) or `stderr` (Docker) / `warning` |
| `SEED_ADMIN_EMAIL`, `SEED_ADMIN_PASSWORD`, `SEED_ADMIN_PHONE` | Bootstrap super admin (password at least 12 chars) |

### Database, cache, queues

`DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`,
`DB_PASSWORD`; `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`,
`SESSION_DRIVER=database`, `REDIS_CLIENT=phpredis`, `REDIS_HOST`,
`REDIS_PASSWORD`, `REDIS_PORT`.

### CORS and frontends

| Variable | Value |
|----------|-------|
| `CORS_ALLOWED_ORIGINS` | Comma-separated exact origins, e.g. `https://admin.example.com,https://vendor.example.com,https://partner.example.com,https://www.example.com` |
| `CORS_ALLOWED_ORIGIN_PATTERNS` | Optional regexes, e.g. `#^https://.*\.example\.com$#` |
| `CUSTOMER_WEB_URL`, `ADMIN_WEB_URL`, `VENDOR_WEB_URL` | Public origins (used for password-reset and other links) |

Mobile apps do not send an `Origin` header on HTTP calls, so they need no CORS
entry. Their websocket does send one (see `REVERB_ALLOWED_ORIGINS` below).

### Realtime (Laravel Reverb)

| Variable | Value |
|----------|-------|
| `BROADCAST_CONNECTION` | `reverb` |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Random strings; the key is public, the secret is not |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | How the **API** reaches Reverb: `127.0.0.1` / `8080` / `http` on a VPS; Compose sets `reverb` / `8080` / `http` |
| `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT` | Where Reverb listens: `0.0.0.0` / `8080` |
| `REVERB_PUBLIC_HOST`, `REVERB_PUBLIC_PORT`, `REVERB_PUBLIC_SCHEME` | Where **clients** reach Reverb, returned by `GET /app-config` (`realtime.host/port/scheme`): `api.example.com` / `443` / `https`. Compose sets them from `API_DOMAIN`, `REVERB_PUBLIC_PORT`, `REVERB_PUBLIC_SCHEME`. Left empty, an `https` `APP_URL` is used; never the internal `REVERB_HOST` |
| `REVERB_ALLOWED_ORIGINS` | Comma-separated **host names** of the web panels, e.g. `admin.example.com,vendor.example.com,partner.example.com,www.example.com` (not `*` in production). Reverb compares only the host of the `Origin` header (`*.example.com` works); full origins as in CORS are reduced to their host. The hosts of `APP_URL` and `REVERB_PUBLIC_HOST` are always added, because the apps' React Native WebSocket sends the socket's own host (`https://api.example.com`) as `Origin`; a socket refused here closes with `4009 Origin not allowed` and the apps silently fall back to polling |
| `REVERB_SCALING_ENABLED` | `true` only when running more than one Reverb process (uses Redis) |

### Third-party providers

Set `THIRD_PARTY_MODE=live` and the provider keys you use (all listed in
`backend/.env.example`): payments (`PAYMENT_PROVIDER`, `RAZORPAY_KEY_ID`,
`RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET`), maps (`MAPS_PROVIDER`,
`GOOGLE_MAPS_API_KEY`, `GOOGLE_MAPS_BROWSER_KEY`), SMS/OTP (`OTP_PROVIDER`,
`SMS_PROVIDER`, `SMS_TWILIO_*`), push (`PUSH_PROVIDER`, `FIREBASE_*`), mail
(`MAIL_*` / `SMTP_*` / `BREVO_*`), AI (`AI_PROVIDER`, `GEMINI_API_KEY`), media
(`MEDIA_PROVIDER`, `CLOUDINARY_*`), Google sign-in (`GOOGLE_OAUTH_*`). Several
of these can also be managed from **Admin → Integrations** (stored encrypted
with `APP_KEY`). Keep `SMS_LOG_OTP_PLAINTEXT=false` in production.

#### Go-live guard (payments)

A provider without credentials falls back to its mock implementation. For
payments that fallback is never silent outside local/testing:

| Where | What happens while payments resolve to the mock gateway |
|-------|----------------------------------------------------------|
| `GET /up` | HTTP 500 in production (also for `THIRD_PARTY_MODE=mock` or `APP_DEBUG=true`), so uptime monitors alert |
| `php artisan go-live:check` | Prints every check and exits 1 on a critical one (`--strict` also fails on warnings, `--json` for CI) |
| Logs | A `CRITICAL` "GO-LIVE CHECK FAILED" entry (at most every 10 minutes), plus one per refused payment |
| Admin → Integrations | Red "Go-live blocked" panel; the Payments card is marked "Blocks go-live" |
| API | Card/UPI/net-banking checkout, `online` orders and rides, and wallet top-ups are refused with HTTP 422 and `errors.reason = ["online_payment_unavailable"]`. Nothing is ever "paid" by the mock gateway |
| Refunds | A refund to the original payment method is refused (it stays in the refund queue for a retry) instead of being marked completed by the mock gateway; refunds to the wallet still work |
| Apps | `GET /app-config` returns `payments.online_available=false`; the customer app greys out Card / UPI and wallet top-up, and the partner app disables wallet top-up, each with "Online payment is not configured yet" |

Fix it by adding the Razorpay keys (Admin → Integrations → Payments, or the
`RAZORPAY_*` variables) with `THIRD_PARTY_MODE=live`. For a deliberate
cash/wallet-only launch set `GO_LIVE_ALLOW_CASH_ONLY=true`: online payment
stays off in every app, but `/up` and `go-live:check` pass. `/up` is the
Laravel health route; if a load balancer uses it, fix the payment
configuration (or set the cash-only flag) before pointing traffic at the
server.

### Web panels (build time)

Vite inlines `VITE_*` values into the public bundle, so they are **public**.

| Variable | Apps | Value |
|----------|------|-------|
| `VITE_API_BASE_URL` | all | `https://api.example.com/api/v1` (required; without it a production build calls same-origin `/api/v1`) |
| `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` | all | `REVERB_APP_KEY`, `api.example.com`, `443`, `https` |
| `VITE_CUSTOMER_WEB_URL` | admin-web | Customer web origin (shown in the Google OAuth setup panel) |
| `VITE_DATA_SOURCE` | admin-web | `api` |

### Mobile apps (build time)

`EXPO_PUBLIC_API_BASE_URL`, `EXPO_PUBLIC_REVERB_APP_KEY`,
`EXPO_PUBLIC_REVERB_HOST`, `EXPO_PUBLIC_REVERB_PORT`,
`EXPO_PUBLIC_REVERB_SCHEME`, plus `GOOGLE_MAPS_ANDROID_API_KEY` (build-only,
sensitive) and `EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`.

Everything `EXPO_PUBLIC_*` is inlined into the app bundle, so only public
values go there. The API URL and the Reverb key/host/port/scheme are committed
in the `preview` **and** `production` profiles of each app's `eas.json`; they
currently point at the live demo backend `https://vooket-api.sabnode.com/api/v1`
(socket `wss://vooket-api.sabnode.com`, key `9112665c357dea26b8ff`, which the
API also serves publicly at `/app-config`). When the client's own domain goes
live, change these values in all three `eas.json` files (the Reverb key must
equal the backend's `REVERB_APP_KEY`) and rebuild. A value a profile leaves out
can also come from the EAS environment the profile names
(`eas env:create --environment <preview|production> --name EXPO_PUBLIC_REVERB_APP_KEY --visibility plaintext`).
Secrets (`GOOGLE_MAPS_ANDROID_API_KEY`, `GOOGLE_SERVICES_JSON`) go in EAS
environment variables with `--visibility sensitive` (or `secret`), never in
`eas.json`. Each `app.config.ts` fails a preview/production build that has no
`EXPO_PUBLIC_API_BASE_URL` and warns in the build log when a Reverb value is
missing (the app would fall back to polling).

---

## 3. First deploy — Docker Compose

```bash
git clone <repo> vooket && cd vooket
cp .env.docker.example .env            # domains, DB passwords, public Reverb key
cp backend/.env.example backend/.env   # Laravel settings (section 2)
docker compose build                   # needs no .env or database (package:discover runs offline)

# APP_KEY: generate it with the image just built and paste it into backend/.env.
# --entrypoint php skips the container entrypoint, which refuses to start
# without APP_KEY; --no-deps keeps MySQL/Redis down (not needed for this).
docker compose run --rm --no-deps --entrypoint php app artisan key:generate --show

docker compose up -d                   # `app` runs migrations on start (RUN_MIGRATIONS=true)

# One-off tasks (first deploy only)
docker compose exec app php artisan platform:bootstrap --force   # roles, admin, settings, categories, vehicle types
docker compose exec app php artisan documents:make-private
docker compose exec app php artisan storage:link   # image already links public/storage; harmless
```

- Uploads live in the `storage-app` volume, shared by the app, workers and
  nginx (served at `https://api.example.com/storage/...`). Back it up with the
  MySQL volume. The edge nginx container reads that volume as a different
  user, so the container entrypoint makes `storage/app` and
  `storage/app/public` world-readable (`755`) on every start and keeps
  `storage/app/private` (KYC documents) owner-only (`700`). If images return
  403/404 after restoring a backup into the volume, restart `app` (or run
  `chmod -R a+rX storage/app/public` inside it); never loosen `private`.
- The edge nginx (`infrastructure/nginx/templates/default.conf.template`)
  listens on port 80 and routes by host name to the API, Reverb and the three
  panels. Put TLS in front of it (section 6).
- Update: `git pull && docker compose build && docker compose up -d`, then
  `docker compose exec app php artisan platform:bootstrap --force` (adds any
  new defaults, changes nothing else), any one-off command the release needs
  (section 4, "Release one-off commands", e.g.
  `docker compose exec app php artisan settlements:link-payouts`) and
  `docker compose exec app php artisan go-live:check`. The queue worker is
  restarted by Compose, so new code is picked up.

## 4. First deploy — plain VPS

```bash
# as the deploy user, in /var/www/vooket
cd backend
cp .env.example .env                     # 1. fill in section 2 (DB, Redis, APP_URL, ...)
composer install --no-dev --optimize-autoloader   # 2. runs package:discover; works before MySQL/Redis are up
php artisan key:generate --force         # 3. writes APP_KEY into .env (--force: APP_ENV=production)
php artisan migrate --force              # 4. needs MySQL reachable from here on
php artisan platform:bootstrap --force   # production defaults, see "Production bootstrap" below
php artisan documents:make-private
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan event:cache

# Ownership and permissions: PHP-FPM, the queue worker and the scheduler run
# as www-data and write to storage/ and bootstrap/cache. nginx serves
# /storage/... straight from storage/app/public, so that tree must be
# readable (and its directories traversable) by the nginx user; KYC uploads
# in storage/app/private must stay private to www-data.
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod 755 storage storage/app storage/app/public
sudo find storage/app/public -type d -exec chmod 755 {} + -o -type f -exec chmod 644 {} +
sudo chmod 700 storage/app/private
```

Run `key:generate` only on the first deploy: a new key makes every value
already encrypted with the old one unreadable (section 9.2 explains how to
rotate it safely).

- nginx: copy `infrastructure/nginx/vps-api.conf` to
  `/etc/nginx/sites-available/`, set `server_name` and `root`, enable it.
- Web panels: `cd admin-web && npm ci && VITE_API_BASE_URL=https://api.example.com/api/v1 npm run build`,
  copy `dist/` to the server and serve it with `infrastructure/nginx/spa.conf`
  (set `root` to the dist folder and `server_name` per panel). Same for
  `vendor-web` and `partner-web`. Each panel also has a multi-stage
  `Dockerfile` (build context = repo root) if you prefer containers.
- Background processes: copy `infrastructure/supervisor/vooket.conf` to
  `/etc/supervisor/conf.d/`, then `supervisorctl reread && supervisorctl update`.

**Do not run** `php artisan db:seed` without `--class`, or the Demo/Jaipur
seeders, in production: they create demo vendors, users and orders.

### Production bootstrap (`platform:bootstrap`)

`php artisan platform:bootstrap --force` loads everything a fresh install
needs and nothing it does not:

| Loads | Notes |
|-------|-------|
| Roles and permissions | `RolePermissionSeeder` (system roles, permission matrix). On a re-run, existing roles keep their names and no permission an admin revoked is granted again; only permissions new in this release get their default grants |
| Bootstrap super admin | Only when `SEED_ADMIN_EMAIL` / `SEED_ADMIN_PASSWORD` (12+ chars) are set; never promotes an existing account |
| App settings | Commission, delivery fees, wallet limits, payment toggles, scheduled-grocery config, logo and wallet-floor keys. Placeholder support phone/email are left blank for the admin to fill in |
| Feature flags, tax, loyalty and referral rules | Default GST 5% per service, loyalty points, customer referral reward |
| Country | India (`IN`) |
| Vehicle types + fares | Bike, Auto, Cab Mini/Sedan/SUV, each with one zone-independent fare rule (driver share from the global ride commission) |
| Platform categories | Food, grocery and ride category trees without images (`--skip-categories` to leave them out) |

It is idempotent: every row is created only when missing, so it never
overwrites a value an admin changed, never re-creates a category an admin
deleted, and is safe to run on every deploy. It creates **no zones** and no
demo vendors, users or orders: draw the service zones in Admin → Zones before
taking orders. At the end it prints any go-live blockers. Without `--force`
it asks for confirmation in production.

### Every deploy (VPS)

```bash
git pull
cd backend && composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan platform:bootstrap --force   # idempotent: only adds new defaults
php artisan settlements:link-payouts     # idempotent; see "Release one-off commands"
php artisan config:cache && php artisan route:cache && php artisan event:cache
php artisan go-live:check                # exits 1 while a go-live check is critical
php artisan queue:restart
sudo supervisorctl restart vooket-reverb vooket-scheduler
```

### Release one-off commands and migrations

Commands an operator runs by hand. All are safe to re-run.

| Command | When |
|---------|------|
| `php artisan platform:bootstrap --force` | Every deploy (adds new defaults only) |
| `php artisan documents:make-private [--dry-run]` | First deploy, and once on any install that stored KYC documents on the public disk (old name `kyc:privatize-documents` still works). Copies each file to the private disk, verifies it (size + SHA-256), rewrites the stored path, then deletes the public copy; a file it could not verify is kept and the command exits non-zero. Moves profile photos to `partner-photos/`. Logs its counts |
| `php artisan settlements:link-payouts` | Once after the release that adds migration `2026_11_19_090000_add_settlement_lifecycle_to_payouts` (and harmless on every deploy). It links payouts that were already marked paid to the daily settlements they paid, so those settlements show as paid instead of due |
| `php artisan zone-delivery-configs:backfill [--dry-run]` | Once after upgrading an install whose zones predate per-zone delivery pricing; copies the global Food/Grocery delivery values into zones that have none. Zones without a config refuse checkout with an actionable 422 |
| `php artisan go-live:check [--strict] [--json]` | Every deploy |
| `php artisan integrations:list` / `integrations:set` | Inspect or set provider credentials from the shell (same store as Admin → Integrations) |
| `php artisan demo:seed-zone ...` | Demo and staging only, see below |

Scheduled commands (`dispatch:requeue`, `rides:dispatch-requeue`,
`grocery:activate-scheduled-orders`, `orders:expire-unpaid`) run from the
scheduler (section 5); do not add them to cron separately.

Migrations in this release (applied by `migrate --force`): settlement
lifecycle on payouts (`settlement_payouts`, `settlements.amount_paid`,
`payouts.utr` / `paid_by`), review columns on `vehicle_documents`,
`commission_reversals`, `users.payment_customer_id` (saved cards), and
write-once triggers on financial and audit tables
(`2026_11_19_120100_enforce_write_once_finance_records`). The triggers need a
MySQL user allowed to create them: on a server with binary logging on, either
grant `SUPER`/`TRIGGER` or set `log_bin_trust_function_creators=1`. Without
it the migration still succeeds, logs `Write-once trigger ... was not
created` and the application-level guard stays in force; re-run the
migration (`migrate:refresh --path=database/migrations/2026_11_19_120100_enforce_write_once_finance_records.php --force`)
after granting the privilege to add the database-level guard.

**Never run** `php artisan finance:reset` on a live system: it deletes every
order, ride and finance record and zeroes all wallets (it exists for test
environments and needs `--allow-production` plus the database name typed in
to run in production).

### Demo data (`demo:seed-zone`)

For a demo or staging server, `demo:seed-zone` loads realistic restaurants,
stores with menus and grocery stock, delivery partners, drivers and banners
into a zone that already exists (draw it in Admin → Zones first; the command
never creates zones). It uses the same services as registration and approval,
gives every account a random password and prints those credentials once, and
updates in place on a re-run.

```bash
php artisan demo:seed-zone BLS-ARJUNPUR \
  --catalog=database/demo/balasore/catalog.json \
  --images=/path/to/balasore-images      # folder that contains images/...
# Docker: docker compose exec app php artisan demo:seed-zone BLS-ARJUNPUR --catalog=... --images=...
```

- `zone_code` is the code of the existing zone; the catalog's `zone_code`
  only produces a warning when it differs.
- `--images` is the folder the catalog's `images/...` paths are relative to
  (default: the catalog's folder). The image files are not in the repository
  (`database/demo/balasore/CREDITS.json` lists each file's source and
  licence); without them the records are seeded without images. Images are
  copied to the public disk under `demo/<zone code>/` and served from
  `APP_URL/storage/...`, so `storage:link` and the storage permissions above
  must be in place.
- `--reset-passwords` issues new passwords for demo accounts that already
  exist (otherwise existing passwords are kept and not printed).
- In production it refuses to run without `--force`. Do not seed demo data
  into a zone that serves real customers.
- Each catalog dish carries `meal_times` (breakfast / lunch / snacks /
  dinner) for the Food home's time-of-day rail. To apply changed meal tags or
  a replaced dish photo to an already-seeded demo **without** re-seeding
  (prices, availability, names, options and stock stay as they are), run
  `php artisan demo:apply-dish-updates BLS-ARJUNPUR --catalog=database/demo/balasore/catalog.json`
  (`--only=chicken-kassa` limits it to listed dish keys, `--dry-run` previews,
  `--force` in production). Images are read from the catalog folder unless
  `--images` is given; only files present there are applied.

### Meal-time picks

After deploying the meal-time picks migrations, tag the existing food dishes
once (safe to re-run; dishes a vendor or admin tagged are never touched):

```bash
php artisan migrate --force
php artisan products:infer-meal-times --only-empty
```

The meal windows (default breakfast 05:00-11:00, lunch 11:00-16:00, evening
snacks 16:00-19:00, dinner 19:00-05:00, India time) are edited in Admin →
Settings → Recommendations.

---

## 5. Reverb, queue worker and scheduler

All three must run for the platform to work:

| Process | Command | Why |
|---------|---------|-----|
| Queue worker | `php artisan queue:work redis --tries=3` | Notifications, push, emails, OTP SMS, outgoing webhooks, analytics events, order-tracking and partner-location broadcasts (`app/Jobs`). There are no settlement jobs: settlements are recorded when an order completes and closed when an admin marks a payout paid, both inside the request |
| Scheduler | `php artisan schedule:work` (or cron `* * * * * php artisan schedule:run`) | `dispatch:requeue`, `rides:dispatch-requeue`, `grocery:activate-scheduled-orders`, `orders:expire-unpaid` every minute (`routes/console.php`) |
| Reverb | `php artisan reverb:start --host=0.0.0.0 --port=8080` | Realtime order/ride status, live location, new offers |

Clients authenticate private channels with `POST /api/v1/broadcasting/auth`
(Sanctum bearer token) and fall back to polling when the socket is down, so a
Reverb outage degrades but does not break the apps. Check health with
`supervisorctl status` or `docker compose ps`; worker logs are in
`storage/logs/` (VPS) or `docker compose logs queue reverb scheduler`.

## 6. TLS

- VPS: `sudo certbot --nginx -d api.example.com -d admin.example.com -d vendor.example.com -d partner.example.com`
  (auto-renews via the certbot timer).
- Docker: terminate TLS on the host (host nginx/Caddy with certbot) or a load
  balancer/Cloudflare and forward to the compose nginx on `HTTP_PORT`. The
  edge config trusts `X-Forwarded-For` / `X-Forwarded-Proto` only from
  trusted proxies, so Laravel sees the real client IP and https. Private
  networks (a TLS terminator on the host or docker network) are always
  trusted. Anything with a public IP must be added in the root `.env`, or
  every client behind it shares one per-IP rate-limit bucket (OTP, login,
  token refresh, support tickets) and gets 429s at peak:
  - Cloudflare proxying to this host (directly or through a host proxy):
    `TRUST_CLOUDFLARE=true`. The ranges live in
    `infrastructure/nginx/trusted-proxies.sh`; refresh them from
    <https://www.cloudflare.com/ips/> occasionally.
  - Another load balancer or CDN with public addresses: list its ranges in
    `TRUSTED_PROXY_CIDRS` (space or comma separated).
  Only trust ranges that actually sit in front of the server: a trusted peer
  can claim any client IP. Restart the `nginx` service after changing them.
- Websockets go over the same certificate: clients use `wss://api.example.com/app/<key>`
  (port 443, scheme `https`).
- Enable HSTS at the TLS terminator once everything is on https.

## 7. Mobile builds (EAS)

Each Expo app (`customer-app-optimized/`, `vendor-app/`, `delivery-app/`) has
an `eas.json` with `development`, `preview` (internal APK) and `production`
(store build) profiles.

```bash
npm i -g eas-cli && eas login
cd customer-app-optimized
eas env:create --environment production --name GOOGLE_MAPS_ANDROID_API_KEY --visibility sensitive
eas env:create --environment preview --name GOOGLE_MAPS_ANDROID_API_KEY --visibility sensitive
eas build --platform android --profile preview       # internal APK for testers
eas build --platform all --profile production
eas submit --platform android --profile production   # needs a Play service account key
eas submit --platform ios --profile production       # needs an App Store Connect API key
```

Repeat the `eas env:create` lines in `vendor-app/` and `delivery-app/`. The
API URL and the Reverb key/host/port/scheme for preview and store builds are
set in the `preview` and `production` profiles of `eas.json` (currently the
`vooket-api.sabnode.com` demo backend); point them at your own API domain and
`REVERB_APP_KEY` before the first client build.

Check the socket before building (it must print `pusher:connection_established`,
not `4009 Origin not allowed`). The `Origin` below is what a React Native
WebSocket sends:

```bash
node -e 'const ws=new WebSocket("wss://api.example.com/app/<REVERB_APP_KEY>?protocol=7",{headers:{Origin:"https://api.example.com"}});ws.onmessage=e=>{console.log(e.data);process.exit(0)}'
# or: curl -s https://api.example.com/api/v1/app-config | jq .data.realtime   (public host, 443, https)
``` Production builds no longer fall back to `localhost`: a build
without `EXPO_PUBLIC_API_BASE_URL` cannot reach any API, so check the profile
before building. Version codes are incremented remotely (`appVersionSource: remote`).

## 8. Store submission checklist

- [ ] **Account deletion**: in-app "Delete account" (calls `DELETE /api/v1/profile`)
      in every app with sign-in, plus a public web page/URL describing how to
      request deletion (Google Play requires the URL in the Data safety form).
- [ ] **Privacy policy URL** and support URL/email filled in on both stores.
- [ ] **App Store privacy labels / Play Data safety**: location (precise, app
      functionality), contact info (name, phone, email), user content (support
      tickets, KYC documents for partners), identifiers (device push token),
      purchase history and financial info (orders, wallet). Payment card data
      is handled by Razorpay, not stored by the app. State data is encrypted in
      transit and that users can request deletion.
- [ ] **Permissions with purpose strings**: location when-in-use (customer),
      background location (delivery/driver app — Google Play requires the
      declaration form and a demo video; iOS requires a clear
      `NSLocationAlwaysAndWhenInUseUsageDescription`), camera/photos (KYC and
      proof of delivery), notifications. Remove any permission that is not used.
- [ ] **Review credentials**: a demo customer, vendor and partner account with
      OTP bypass or fixed test numbers that the reviewer can use.
- [ ] Unique bundle IDs per app (`com.superbasket.customer`,
      `com.superbasket.vendor`, `com.superbasket.partner`), icons, splash,
      screenshots for each required device size.
- [ ] Push: APNs key uploaded to Expo/Firebase; FCM credentials configured.
- [ ] Production builds point at the production API (check `eas.json`).

## 9. Secret rotation and git history purge (do this before go-live)

These steps are documented here and must be **performed by the client's
operator**; nothing in this repository runs them. Order matters: rotate first
(so the leaked values become useless), then purge history.

### 9.1 What leaked

Secrets and personal data were committed in earlier revisions and removed in
commit `ee84795` ("untrack secrets, SQL dumps..."). Removing a file from the
working tree does **not** remove it from git history, so treat every value in
these files as compromised:

| Path in history | Contains |
|-----------------|----------|
| `backend/.env` | `APP_KEY`, `DB_PASSWORD`, `REDIS_PASSWORD`, `MAIL_PASSWORD`, `REVERB_APP_KEY` / `REVERB_APP_SECRET` |
| `backend/*.sql`, `backend/superapp_backup_*.sql`, `backend/vooket*.sql` | Full database dumps: customer names, phones, addresses, orders, KYC/bank fields, encrypted integration settings |
| `admin-web/.env*`, `vendor-web/.env*`, `partner-web/.env*`, `customer-web*/.env*`, `customer-app*/.env` | API URLs, public keys (Maps browser key, Reverb key) |

Re-check before purging (lists every secret-like path ever committed):

```bash
git log --all --name-only --pretty=format: | sort -u \
  | grep -E '(^|/)\.env(\..+)?$|\.sql$|google-services\.json|GoogleService-Info\.plist|\.p8$|\.jks$|\.keystore$'
```

### 9.2 Rotate (before purging)

1. **Database and Redis**: new MySQL user password (`DB_PASSWORD`) and Redis
   password (`REDIS_PASSWORD`); restrict the MySQL user to the app host. New
   mail password (`MAIL_PASSWORD`) at the mail provider.
2. **Reverb**: new `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`.
   The key is public but changing it means rebuilding the web panels
   (`VITE_REVERB_APP_KEY`) and updating `EXPO_PUBLIC_REVERB_APP_KEY` in the
   three `eas.json` files, then shipping new app builds.
3. **APP_KEY** (encrypts KYC/bank fields, integration settings and OTPs):
   ```bash
   php artisan key:generate --show            # copy the new key
   # .env:  APP_PREVIOUS_KEYS=<old base64 key>   APP_KEY=<new key>
   php artisan config:cache
   ```
   Laravel decrypts with the previous key and encrypts with the new one. Open
   Admin → Integrations and re-save each configured service, then re-save
   bank/KYC records (or run a re-encryption job) so everything is written
   with the new key. Remove `APP_PREVIOUS_KEYS` only after that; once it is
   removed, cookies and sessions encrypted with the old key stop decrypting
   and those users sign in again. Sanctum API tokens are hashed, not
   encrypted, so they are unaffected (revoke them in step 5 instead).
4. **Third-party keys**: Razorpay key secret and webhook secret (Dashboard →
   API keys / Webhooks), Google OAuth client secret, Google Maps keys
   (re-create, then restrict: server key by IP, browser key by HTTP referrer,
   Android key by package name + SHA-1), Brevo/SMTP passwords, Firebase
   service account (delete the old key in Google Cloud IAM), MSG91 auth key,
   Twilio, Cloudinary API secret and any AI (Gemini/Anthropic) keys. Revoke
   the old value at each provider; creating a new one is not enough.
5. **Admin accounts**: force a password reset for every admin, vendor and
   partner account that existed when the dumps were taken, and revoke their
   API tokens (`personal_access_tokens`).
6. Confirm: `php artisan integrations:list` shows every provider configured,
   and `php artisan go-live:check` passes.

### 9.3 Purge git history

This rewrites every commit hash. Coordinate a freeze: merge or close open
branches and pull requests first.

```bash
# 0. Fresh mirror clone, so nothing local is lost; keep the backup offline.
git clone --mirror git@github.com:<org>/<repo>.git repo-mirror.git
cp -r repo-mirror.git repo-mirror-backup.git
cd repo-mirror.git

# 1. Remove the files from every commit (git-filter-repo: pip install git-filter-repo).
# The SQL rule only matches dumps in backend/ itself, so a legitimate schema
# file under backend/database/ (allowed by .gitignore) is never removed.
git filter-repo --invert-paths \
  --path-regex '^backend/[^/]+\.sql$' \
  --path-regex '(^|/)\.env(\.local|\.production|\.development)?$'

# 2. Verify nothing is left.
git log --all --name-only --pretty=format: | sort -u \
  | grep -E '(^|/)\.env(\.local|\.production|\.development)?$|^backend/[^/]+\.sql$' || echo clean

# 3. Force-push every branch and tag.
git push --force --mirror
```

Then:

- GitHub keeps unreachable commits in cached views and in forks/pull-request
  refs. Ask GitHub Support to purge cached views and run garbage collection
  for the repository, and delete any forks you control.
- Every collaborator must **re-clone** (do not pull or merge an old clone:
  it would push the purged history back), and delete old local clones, CI
  caches and build artifacts that contain the old history.
- `.gitignore` already excludes `.env` files and `*.sql`; keep secret
  scanning (GitHub secret scanning / push protection, or `gitleaks` in CI)
  switched on so it cannot happen again.

### 9.4 Record the incident

Assess the exposed personal data under the DPDP Act 2023 (who had repository
access, for how long), record the incident and the remediation above, and
notify the Data Protection Board and affected users if your assessment
requires it.

## 10. Smoke test after deploy

- `curl -fsS https://api.example.com/up` returns 200 (it returns 500 while a
  go-live check is critical; `php artisan go-live:check` says which).
- `curl -fsS https://api.example.com/api/v1/app-config | jq .data.payments.online_available`
  is `true` (or `false` only for a deliberate cash-only launch).
- Log in to each panel; create a test order; confirm the vendor panel sees it
  in realtime and the partner panel receives the offer.
- `php artisan queue:failed` is empty; `storage/logs` has no new errors.
- An uploaded product image loads from `https://api.example.com/storage/...`.
