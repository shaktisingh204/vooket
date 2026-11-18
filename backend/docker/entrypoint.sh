#!/bin/sh
# Container entrypoint for every backend role.
#  - Caches config/routes/events from the runtime environment.
#  - Runs migrations only when RUN_MIGRATIONS=true (set it on ONE service,
#    normally `app`), so workers never race each other on schema changes.
set -e

cd /var/www/html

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
