# API load test (k6)

`customer-api.js` drives the customer app's main read paths (home, restaurant
and store browsing, search, cart, order history, notification badge) and
cash-on-delivery order placement (clear cart → add item → place order → read
it back). A third scenario polls what the staff apps refresh while that load
runs: the vendor app's order queue and detail, the delivery app's offers and
active job (partner and driver mode), and the admin dashboard and order board.
The run fails when the HTTP error rate or the business error rate
(`success !== true`) exceeds 1 %, or when p95 latency exceeds 800 ms for
customer reads, 1 500 ms for checkout or 1 000 ms for staff screens.

**Never run it against production.** It creates customers and places real
orders.

## 1. Prepare a disposable database

Any MySQL (or SQLite) database you can throw away. Point the app at it with
environment variables so `.env` stays untouched:

```bash
export APP_ENV=local APP_DEBUG=false
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3407 DB_DATABASE=vooket_load DB_USERNAME=root DB_PASSWORD=
export CACHE_STORE=database QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null THIRD_PARTY_MODE=mock MAIL_MAILER=array

CACHE_STORE=array php artisan migrate:fresh --seed --force   # demo catalogue, zones, fleet
php artisan zone-delivery-configs:backfill                   # zones need delivery pricing
LOAD_USERS=100 LOAD_OUT=/tmp/vooket-load.json php artisan tinker tests/load/prepare-fixtures.php < /dev/null
```

`< /dev/null` lets tinker exit after the script instead of opening a prompt.
`LOAD_USERS` must be at least `BROWSE_VUS + CHECKOUT_VUS + STAFF_VUS` so that
no two virtual users share a cart.

## 2. Serve the API

Use a real PHP-FPM pool when you want numbers that mean something (the
recorded run used Apache `mod_proxy_fcgi` → PHP-FPM, `pm = static`,
16 children). Leave FastCGI connection reuse **off** (`enablereuse=off`): with
reuse on, idle proxy connections pin FPM children and new requests time out.
`php artisan serve` (the PHP built-in server) is fine for a smoke run but it
queues connections badly under concurrency and produces multi-minute outliers.

## 3. Run

```bash
k6 run -e BASE_URL=http://127.0.0.1:8092 -e FIXTURES=/tmp/vooket-load.json \
       -e SUMMARY_OUT=/tmp/vooket-load-summary.json tests/load/customer-api.js

# heavier profile
k6 run -e BASE_URL=... -e FIXTURES=... -e BROWSE_VUS=60 -e CHECKOUT_VUS=15 -e STAFF_VUS=8 tests/load/customer-api.js
```

Tunables: `BROWSE_VUS` (20), `CHECKOUT_VUS` (5), `STAFF_VUS` (4), `RAMP` (20s),
`HOLD` (60s).
The run prints a per-endpoint p50 / p95 / p99 / max table and writes the full
k6 summary to `SUMMARY_OUT`. Results from the last recorded run are in
`docs/TEST_REPORT.md`.
