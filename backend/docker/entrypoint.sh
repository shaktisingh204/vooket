#!/bin/sh
# Container entrypoint for every backend role.
#  - Caches config/routes/events from the runtime environment.
#  - Runs migrations only when RUN_MIGRATIONS=true (set it on ONE service,
#    normally `app`), so workers never race each other on schema changes.
set -e

cd /var/www/html

# The edge nginx container serves storage/app/public read-only from the shared
# volume, so the public tree must be world-readable. KYC documents live in
# storage/app/private and stay owner-only.
mkdir -p storage/app/public storage/app/private
chmod 755 storage/app storage/app/public 2>/dev/null || true
chmod 700 storage/app/private 2>/dev/null || true

if [ -z "$APP_KEY" ] && ! grep -q '^APP_KEY=base64' .env 2>/dev/null; then
    echo "APP_KEY is not set. Generate one with: php artisan key:generate --show" >&2
    exit 1
fi

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force --no-interaction
fi

php artisan config:cache --no-interaction
php artisan route:cache --no-interaction || echo 'route:cache failed; serving uncached routes' >&2
php artisan event:cache --no-interaction || echo 'event:cache failed' >&2

exec "$@"
