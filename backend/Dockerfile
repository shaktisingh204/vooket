# syntax=docker/dockerfile:1.7
#
# Production image for the Laravel API. The same image runs every backend
# role (php-fpm, queue worker, scheduler, Reverb); docker-compose.yml picks the
# command. Build from backend/:  docker build -t vooket-api backend

# ---- Composer dependencies -------------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist \
    --no-interaction --no-progress --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts

# ---- Runtime ---------------------------------------------------------------
FROM php:8.3-fpm-bookworm AS app

# Extensions: pdo_mysql (MySQL 8), redis (cache/queue/Reverb scaling),
# gd (intervention/image, dompdf), intl, bcmath, zip, exif, pcntl (queue
# worker + Reverb signals), opcache. ctype/curl/dom/fileinfo/mbstring/openssl/
# tokenizer/xml ship with the official image.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis gd intl bcmath zip exif pcntl opcache \
    && apt-get update \
    && apt-get install -y --no-install-recommends default-mysql-client \
    && rm -rf /var/lib/apt/lists/*

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html

RUN rm -f public/storage \
    && ln -s ../storage/app/public public/storage \
    && mkdir -p storage/app/public storage/app/private storage/framework/cache \
       storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data
EXPOSE 9000 8080
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
