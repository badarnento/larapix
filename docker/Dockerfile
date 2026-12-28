# syntax=docker/dockerfile:1.7

# ==============================================================================
# Stage 1: Shared locked Composer production dependencies (cached across targets)
# ==============================================================================
FROM composer:2 AS vendor-base
WORKDIR /app
ENV COMPOSER_CACHE_DIR=/tmp/composer-cache
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    composer install \
        --no-dev \
        --prefer-dist \
        --no-interaction \
        --no-progress \
        --no-scripts

# ==============================================================================
# Stage 2: Allowlisted release source + authoritative classmap autoloader
# ==============================================================================
FROM vendor-base AS release-source
COPY app ./app
COPY bootstrap ./bootstrap
COPY config ./config
COPY core ./core
COPY database ./database
COPY extensions ./extensions
COPY public ./public
COPY routes ./routes
COPY artisan ./artisan
COPY docker/frankenphp/Caddyfile ./docker/frankenphp/Caddyfile
COPY docker/php-fpm/preload.php ./docker/php-fpm/preload.php
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction

# ==============================================================================
# Stage 3a: Compile native PHP extensions against exact FrankenPHP PHP 8.4 ABI
# ==============================================================================
FROM dunglas/frankenphp:1-php8.4-bookworm AS frankenphp-ext-builder
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libpq-dev \
        libsqlite3-dev \
        libzip-dev; \
    docker-php-ext-install -j"$(nproc)" pdo_sqlite pdo_pgsql pdo_mysql opcache zip pcntl; \
    pecl install redis; \
    docker-php-ext-enable redis; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

# ==============================================================================
# Stage 4a: Slim production FrankenPHP image (Persistent Worker Mode)
# ==============================================================================
FROM dunglas/frankenphp:1-php8.4-bookworm AS frankenphp
WORKDIR /app

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        curl \
        libpq5 \
        libsqlite3-0 \
        libzip4; \
    rm -rf /var/lib/apt/lists/*; \
    groupadd -g 1000 larapix; \
    useradd -u 1000 -g larapix -m -s /bin/sh larapix; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    mkdir -p /data/caddy /config/caddy /app/storage/logs /app/storage/app /app/storage/cache /app/storage/framework/cache; \
    chown -R larapix:larapix /data /config /app/storage

COPY --from=frankenphp-ext-builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=frankenphp-ext-builder /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY docker/php-fpm/production.ini /usr/local/etc/php/conf.d/98-production.ini
COPY docker/php-fpm/opcache.ini /usr/local/etc/php/conf.d/99-opcache.ini
COPY --from=release-source --chown=root:larapix /app /app
COPY --chmod=0755 docker/frankenphp/entrypoint.sh /usr/local/bin/larapix-entrypoint

# Verify PHP platform requirements against final runtime without retaining Composer binary
# Remove non-worker public/index.php so FrankenPHP exclusively serves via worker.php
RUN --mount=from=composer:2,source=/usr/bin/composer,target=/tmp/composer \
    set -eux; \
    rm -f /app/public/index.php; \
    php /tmp/composer check-platform-reqs --no-dev --no-interaction; \
    chown -R larapix:larapix /app/storage

ENV APP_ENV=production \
    APP_DEBUG=false \
    HTTP_RUNTIME=frankenphp \
    FRANKENPHP_WORKERS=4 \
    FRANKENPHP_MAX_REQUESTS=1000 \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data

USER larapix

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=3s --start-period=10s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8080/api/v1/health || exit 1

ENTRYPOINT ["/usr/local/bin/larapix-entrypoint"]

# ==============================================================================
# Stage 3b: Compile native PHP extensions against exact PHP-FPM 8.4 ABI
# ==============================================================================
FROM php:8.4-fpm-bookworm AS fpm-ext-builder
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libpq-dev \
        libsqlite3-dev \
        libzip-dev; \
    docker-php-ext-install -j"$(nproc)" pdo_sqlite pdo_pgsql pdo_mysql opcache zip; \
    pecl install redis; \
    docker-php-ext-enable redis; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

# ==============================================================================
# Stage 4b: Slim production PHP-FPM image
# ==============================================================================
FROM php:8.4-fpm-bookworm AS php-fpm
WORKDIR /app

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libfcgi-bin \
        libpq5 \
        libsqlite3-0 \
        libzip4; \
    rm -rf /var/lib/apt/lists/*; \
    groupadd -g 1000 larapix; \
    useradd -u 1000 -g larapix -m -s /bin/sh larapix; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    mkdir -p /run/php-fpm /app/storage/logs /app/storage/app /app/storage/cache /app/storage/framework/cache; \
    chown -R larapix:larapix /run/php-fpm /app/storage; \
    chmod 0750 /run/php-fpm

COPY --from=fpm-ext-builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=fpm-ext-builder /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY docker/php-fpm/production.ini /usr/local/etc/php/conf.d/98-production.ini
COPY docker/php-fpm/opcache.ini /usr/local/etc/php/conf.d/99-opcache.ini
COPY docker/php-fpm/www.conf /usr/local/etc/php-fpm.d/zz-larapix.conf
COPY --from=release-source --chown=root:larapix /app /app

RUN --mount=from=composer:2,source=/usr/bin/composer,target=/tmp/composer \
    set -eux; \
    php /tmp/composer check-platform-reqs --no-dev --no-interaction; \
    chown -R larapix:larapix /app/storage

ENV APP_ENV=production \
    APP_DEBUG=false \
    HTTP_RUNTIME=fpm

USER larapix

HEALTHCHECK --interval=30s --timeout=3s --start-period=10s --retries=3 \
    CMD SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET cgi-fcgi -bind -connect /run/php-fpm/php-fpm.sock | grep -q pong || exit 1

CMD ["php-fpm", "-F"]

# ==============================================================================
# Stage 4c: Self-contained unprivileged Nginx companion image for PHP-FPM
# ==============================================================================
FROM nginx:1.28-alpine AS nginx

COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=release-source /app/public /app/public

RUN set -eux; \
    addgroup -g 1000 larapix; \
    addgroup nginx larapix; \
    sed -i 's|^pid\s\+.*;|pid /tmp/nginx.pid;|' /etc/nginx/nginx.conf; \
    mkdir -p /var/cache/nginx /run/php-fpm; \
    chown -R nginx:nginx /var/cache/nginx; \
    chown 1000:1000 /run/php-fpm; \
    chmod 0750 /run/php-fpm

USER nginx

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=3s --start-period=10s --retries=3 \
    CMD wget -qO- http://127.0.0.1:8080/api/v1/health || exit 1
