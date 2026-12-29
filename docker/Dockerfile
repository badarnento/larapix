# syntax=docker/dockerfile:1.7

# Build-time extension selection (aligned with DB_CONNECTION & FEATURE_REDIS in docker-compose.yml)
#   DB_DRIVER:     pgsql (default) | mysql | mariadb | sqlite | all
#   INSTALL_REDIS: false (default) | true
ARG DB_DRIVER=pgsql
ARG INSTALL_REDIS=false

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
        --no-scripts \
        --ignore-platform-req=php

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
# Stage 3a: Compile native PHP extensions against exact FrankenPHP PHP 8.5.14 Alpine ABI
# ==============================================================================
FROM dunglas/frankenphp:1-php8.5.14-alpine AS frankenphp-ext-builder
ARG DB_DRIVER=pgsql
ARG INSTALL_REDIS=false
RUN set -eux; \
    DB_DRIVER_NORM="$(printf '%s' "$DB_DRIVER" | tr '[:upper:]' '[:lower:]')"; \
    REDIS_NORM="$(printf '%s' "$INSTALL_REDIS" | tr '[:upper:]' '[:lower:]')"; \
    DB_DEV_PKGS=""; \
    DB_EXTS=""; \
    case "$DB_DRIVER_NORM" in \
        pgsql)         DB_DEV_PKGS="postgresql-dev"; DB_EXTS="pdo_pgsql" ;; \
        mysql|mariadb) DB_EXTS="pdo_mysql" ;; \
        sqlite)        DB_DEV_PKGS="sqlite-dev"; DB_EXTS="pdo_sqlite" ;; \
        all)           DB_DEV_PKGS="postgresql-dev sqlite-dev"; DB_EXTS="pdo_pgsql pdo_mysql pdo_sqlite" ;; \
        *) echo "Unsupported DB_DRIVER: $DB_DRIVER (allowed: pgsql, mysql, mariadb, sqlite, all)" >&2; exit 1 ;; \
    esac; \
    REDIS_DEV_PKGS=""; \
    case "$REDIS_NORM" in \
        true|1|yes|on)    REDIS_DEV_PKGS="linux-headers" ;; \
        false|0|no|off|"") ;; \
        *) echo "Unsupported INSTALL_REDIS: $INSTALL_REDIS (allowed: true, false)" >&2; exit 1 ;; \
    esac; \
    apk add --no-cache \
        $PHPIZE_DEPS \
        libzip-dev \
        $DB_DEV_PKGS \
        $REDIS_DEV_PKGS; \
    docker-php-ext-install -j"$(nproc)" $DB_EXTS zip pcntl; \
    if [ -n "$REDIS_DEV_PKGS" ]; then \
        pecl install redis < /dev/null; \
        docker-php-ext-enable redis; \
    fi; \
    rm -rf /tmp/pear

# ==============================================================================
# Stage 4a: Slim production FrankenPHP Alpine image (Persistent Worker Mode)
# ==============================================================================
FROM dunglas/frankenphp:1-php8.5.14-alpine AS frankenphp
ARG DB_DRIVER=pgsql
WORKDIR /app

RUN set -eux; \
    DB_DRIVER_NORM="$(printf '%s' "$DB_DRIVER" | tr '[:upper:]' '[:lower:]')"; \
    DB_RUNTIME_PKGS=""; \
    case "$DB_DRIVER_NORM" in \
        pgsql)         DB_RUNTIME_PKGS="libpq" ;; \
        mysql|mariadb) ;; \
        sqlite)        DB_RUNTIME_PKGS="sqlite-libs" ;; \
        all)           DB_RUNTIME_PKGS="libpq sqlite-libs" ;; \
        *) echo "Unsupported DB_DRIVER: $DB_DRIVER (allowed: pgsql, mysql, mariadb, sqlite, all)" >&2; exit 1 ;; \
    esac; \
    apk add --no-cache \
        libzip \
        $DB_RUNTIME_PKGS; \
    addgroup -g 1000 -S larapix; \
    adduser -u 1000 -G larapix -S -D -s /bin/sh larapix; \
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
    CMD wget -qO- http://127.0.0.1:8080/api/v1/health >/dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/larapix-entrypoint"]

# ==============================================================================
# Stage 3b: Compile native PHP extensions against exact PHP-FPM 8.4 ABI
# ==============================================================================
FROM php:8.4-fpm-bookworm AS fpm-ext-builder
ARG DB_DRIVER=pgsql
ARG INSTALL_REDIS=false
RUN set -eux; \
    DB_DRIVER_NORM="$(printf '%s' "$DB_DRIVER" | tr '[:upper:]' '[:lower:]')"; \
    REDIS_NORM="$(printf '%s' "$INSTALL_REDIS" | tr '[:upper:]' '[:lower:]')"; \
    DB_DEV_PKGS=""; \
    DB_EXTS=""; \
    case "$DB_DRIVER_NORM" in \
        pgsql)         DB_DEV_PKGS="libpq-dev"; DB_EXTS="pdo_pgsql" ;; \
        mysql|mariadb) DB_EXTS="pdo_mysql" ;; \
        sqlite)        DB_DEV_PKGS="libsqlite3-dev"; DB_EXTS="pdo_sqlite" ;; \
        all)           DB_DEV_PKGS="libpq-dev libsqlite3-dev"; DB_EXTS="pdo_pgsql pdo_mysql pdo_sqlite" ;; \
        *) echo "Unsupported DB_DRIVER: $DB_DRIVER (allowed: pgsql, mysql, mariadb, sqlite, all)" >&2; exit 1 ;; \
    esac; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libzip-dev \
        $DB_DEV_PKGS; \
    docker-php-ext-install -j"$(nproc)" $DB_EXTS opcache zip; \
    case "$REDIS_NORM" in \
        true|1|yes|on)    pecl install redis < /dev/null; docker-php-ext-enable redis ;; \
        false|0|no|off|"") ;; \
        *) echo "Unsupported INSTALL_REDIS: $INSTALL_REDIS (allowed: true, false)" >&2; exit 1 ;; \
    esac; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

# ==============================================================================
# Stage 4b: Slim production PHP-FPM image
# ==============================================================================
FROM php:8.4-fpm-bookworm AS php-fpm
ARG DB_DRIVER=pgsql
WORKDIR /app

RUN set -eux; \
    DB_DRIVER_NORM="$(printf '%s' "$DB_DRIVER" | tr '[:upper:]' '[:lower:]')"; \
    DB_RUNTIME_PKGS=""; \
    case "$DB_DRIVER_NORM" in \
        pgsql)         DB_RUNTIME_PKGS="libpq5" ;; \
        mysql|mariadb) ;; \
        sqlite)        DB_RUNTIME_PKGS="libsqlite3-0" ;; \
        all)           DB_RUNTIME_PKGS="libpq5 libsqlite3-0" ;; \
        *) echo "Unsupported DB_DRIVER: $DB_DRIVER (allowed: pgsql, mysql, mariadb, sqlite, all)" >&2; exit 1 ;; \
    esac; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libfcgi-bin \
        libzip4 \
        $DB_RUNTIME_PKGS; \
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
