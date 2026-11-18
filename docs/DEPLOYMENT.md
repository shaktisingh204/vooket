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

Mobile apps do not send an `Origin` header, so they need no CORS entry.

### Realtime (Laravel Reverb)

| Variable | Value |
|----------|-------|
| `BROADCAST_CONNECTION` | `reverb` |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Random strings; the key is public, the secret is not |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | How the **API** reaches Reverb: `127.0.0.1` / `8080` / `http` on a VPS; Compose sets `reverb` / `8080` / `http` |
| `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT` | Where Reverb listens: `0.0.0.0` / `8080` |
| `REVERB_ALLOWED_ORIGINS` | Same origins as CORS (not `*` in production) |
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
sensitive) and `EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`. Non-secret values live in
each app's `eas.json` `production` profile; secrets go in EAS environment
variables (`eas env:create --environment production --visibility sensitive`).

---

## 3. First deploy — Docker Compose

```bash
git clone <repo> vooket && cd vooket
cp .env.docker.example .env            # domains, DB passwords, public Reverb key
cp backend/.env.example backend/.env   # Laravel settings (section 2)
# set APP_KEY in backend/.env:  docker run --rm vooket-api php artisan key:generate --show
docker compose build
docker compose up -d                   # `app` runs migrations on start (RUN_MIGRATIONS=true)

# One-off tasks (first deploy only)
docker compose exec app php artisan db:seed --class=RolePermissionSeeder --force
docker compose exec app php artisan kyc:privatize-documents
docker compose exec app php artisan storage:link   # image already links public/storage; harmless
```

- Uploads live in the `storage-app` volume, shared by the app, workers and
  nginx (served at `https://api.example.com/storage/...`). Back it up with the
  MySQL volume.
- The edge nginx (`infrastructure/nginx/templates/default.conf.template`)
  listens on port 80 and routes by host name to the API, Reverb and the three
  panels. Put TLS in front of it (section 6).
- Update: `git pull && docker compose build && docker compose up -d`. The
  queue worker is restarted by Compose, so new code is picked up.

## 4. First deploy — plain VPS

```bash
# as the deploy user, in /var/www/vooket
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env && php artisan key:generate   # then fill in section 2
php artisan migrate --force
php artisan db:seed --class=RolePermissionSeeder --force   # roles + bootstrap admin only
php artisan kyc:privatize-documents
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan event:cache
sudo chown -R www-data:www-data storage bootstrap/cache
```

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

### Every deploy (VPS)

```bash
git pull
cd backend && composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan event:cache
php artisan queue:restart
sudo supervisorctl restart vooket-reverb vooket-scheduler
```

---

## 5. Reverb, queue worker and scheduler

All three must run for the platform to work:

| Process | Command | Why |
|---------|---------|-----|
| Queue worker | `php artisan queue:work redis --tries=3` | Notifications, push, emails, settlement jobs, broadcasts |
| Scheduler | `php artisan schedule:work` (or cron `* * * * * php artisan schedule:run`) | `dispatch:requeue`, `rides:dispatch-requeue`, `grocery:activate-scheduled-orders` every minute |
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
eas env:create --environment production --name EXPO_PUBLIC_REVERB_APP_KEY --visibility plaintext
eas build --platform all --profile production
eas submit --platform android --profile production   # needs a Play service account key
eas submit --platform ios --profile production       # needs an App Store Connect API key
```

The API URL for store builds is set in the `production` profile of
`eas.json`. Production builds no longer fall back to `localhost`: a build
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

## 9. Credential rotation (do this before go-live)

Secrets were previously committed to this repository (`backend/.env` with
`APP_KEY`, `REVERB_APP_SECRET` and `DB_PASSWORD`, and SQL dumps containing
encrypted integration settings and personal data). Removing the files from the
working tree does **not** remove them from git history. Treat every one of
them as compromised:

1. Rotate the database password, `REVERB_APP_SECRET` (and key/id),
   Razorpay keys and webhook secret, Google OAuth client secret, Google Maps
   keys (and restrict them by referrer / package + SHA-1), SMTP/Brevo
   credentials, Firebase service account, Twilio and any AI keys.
2. Generate a new `APP_KEY`. Put the old one in `APP_PREVIOUS_KEYS` so
   encrypted columns (KYC/bank fields, integration settings, OTPs) stay
   readable, then re-save integration settings from the admin panel and drop
   `APP_PREVIOUS_KEYS` once data has been re-encrypted.
3. Purge history with `git filter-repo` (or BFG) for `backend/.env` and
   `*.sql`, force-push, and ask every collaborator to re-clone.
4. Assess the exposed personal data under the DPDP Act and record the incident.

## 10. Smoke test after deploy

- `curl -fsS https://api.example.com/up` returns 200.
- Log in to each panel; create a test order; confirm the vendor panel sees it
  in realtime and the partner panel receives the offer.
- `php artisan queue:failed` is empty; `storage/logs` has no new errors.
- An uploaded product image loads from `https://api.example.com/storage/...`.
