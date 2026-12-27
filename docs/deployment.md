# Docker & Production Deployment

Larapix ships a single multi-stage [docker/Dockerfile](../docker/Dockerfile) and profile-based [docker-compose.yml](../docker-compose.yml) supporting FrankenPHP (persistent worker pool) and PHP-FPM + Nginx without duplicating Composer dependency installs.

---

## 1. Unified Multi-Stage Docker Architecture

| Stage / Target | Base Image | Purpose |
| --- | --- | --- |
| `vendor-base` | `composer:2` | Installs locked `--no-dev` Composer dependencies with BuildKit cache mount (shared across all targets). |
| `release-source` | `vendor-base` | Copies allowlisted release files (`app`, `bootstrap`, `config`, `core`, `database`, `extensions`, `public`, `routes`, `artisan`, `Caddyfile`, `preload.php`) and builds an authoritative classmap autoloader. Never copies `.env`, `tests/`, or `docs/`. |
| `frankenphp-ext-builder` | `dunglas/frankenphp:1-php8.4-bookworm` | Compiles `pdo_sqlite`, `pdo_pgsql`, `pdo_mysql`, `opcache`, `zip`, `pcntl` against the exact FrankenPHP ABI. |
| **`frankenphp`** (final) | `dunglas/frankenphp:1-php8.4-bookworm` | Non-root user (`larapix`), `php.ini-production` + `98-production.ini` (`display_errors=Off`, `log_errors=On`, `error_log=/dev/stderr`, `expose_php=Off`), OPcache + JIT + preload, `composer check-platform-reqs --no-dev`, persistent worker pool (`FRANKENPHP_WORKERS=1..N`), HTTP healthcheck. |
| `fpm-ext-builder` | `php:8.4-fpm-bookworm` | Compiles native PDO/OPcache/zip extensions against the PHP-FPM ABI. |
| **`php-fpm`** (final) | `php:8.4-fpm-bookworm` | Non-root user (`www-data`), `php.ini-production` + `98-production.ini`, tuned `www.conf`, OPcache + JIT + preload, fail-fast platform check, FastCGI `/fpm-ping` healthcheck. |
| **`nginx`** (final) | `nginx:1.27-alpine` | Self-contained unprivileged `nginx` companion packaging `public/` from `release-source` and forwarding PHP requests to `php-fpm:9000`. |

---

## 2. Docker Compose Profiles

HTTP runtime profiles are mutually exclusive; infrastructure profiles (`postgres`, `redis`) are opt-in:

```bash
# FrankenPHP (Persistent Worker — tune FRANKENPHP_WORKERS=1..N) + PostgreSQL
docker compose --profile frankenphp --profile postgres up --build

# FrankenPHP + PostgreSQL + Redis
docker compose --profile frankenphp --profile postgres --profile redis up --build

# PHP-FPM + Nginx + PostgreSQL
docker compose --profile fpm --profile postgres up --build
```

### Dedicated `84xx` Host Ports

Each HTTP runtime exposes its own host port by default (overridable via `.env`) so local PHP and Docker profiles never collide:

| Runtime | Env Var | Default Host Port |
| --- | --- | ---: |
| **PHP Built-in (`php artisan serve`)** | `HTTP_PORT` | **`8400`** |
| **FrankenPHP (Worker)** | `FRANKENPHP_PORT` | **`8410`** |
| **PHP-FPM + Nginx** | `FPM_NGINX_PORT` | **`8420`** |

Run migrations and seed inside a running container:

```bash
docker compose exec frankenphp php artisan migrate
docker compose exec frankenphp php artisan db:seed
docker compose exec frankenphp php artisan auth:create-admin --email=admin@example.com --password=ChangeMeNow123!
```

> **Host vs. Container Database Host**: Local PHP (`php artisan serve`) uses `DB_HOST=127.0.0.1`, while [docker-compose.yml](../docker-compose.yml) uses `DOCKER_DB_HOST=postgres` (and `DOCKER_REDIS_HOST=redis`) so a local `.env` never breaks container-to-container networking. All runtime feature flags (`FEATURE_*`, `HEALTH_CHECK_DB`, `RATE_LIMIT_*`, `CORS_*`) are forwarded consistently to `frankenphp` and `php-fpm`.

---

> **Release-Safe Storage Separation**: [docker-compose.yml](../docker-compose.yml) mounts only durable data volumes (`larapix_logs:/app/storage/logs` and `larapix_app_data:/app/storage/app`). `/app/storage/framework/cache` stays private and ephemeral per container release (and can also be redirected via `LARAPIX_CACHE_PATH`), preventing stale `config.php`, `modules.php`, or `routes.php` caches from leaking across deployments.
>
> **Redis Extension Note**: The `redis` Compose profile starts a Redis server container. Enabling `FEATURE_REDIS=true` additionally requires compiling or installing `ext-redis` (`phpredis`) in the application image.

## 3. OPcache & Preloading

[docker/php-fpm/opcache.ini](../docker/php-fpm/opcache.ini) configures production OPcache for PHP 8.4:
- `opcache.validate_timestamps=0` (zero filesystem stat overhead per request)
- `opcache.jit=tracing` (`64M` JIT buffer)
- `opcache.preload=/app/docker/php-fpm/preload.php` (preloads core runtime, HTTP kernel, database, and services into shared memory at process startup)

---

## 4. Production Readiness Checklist

- [ ] Set `APP_ENV=production` and `APP_DEBUG=false` (never expose stack traces or SQL messages).
- [ ] Inject strong runtime secrets via secret manager / env vars (`APP_KEY` 32-byte base64, `JWT_SECRET` ≥ 32 chars) — never bake `.env` into Docker images.
- [ ] Run `php artisan optimize` during release startup (compiles `config.php`, `modules.php`, and `routes.php`).
- [ ] Enable `HEALTH_CHECK_DB=true` so orchestrators route traffic only after `/api/v1/health/ready` confirms live DB connectivity (`SELECT 1`), while keeping `/api/v1/health` as a DB-free liveness probe.
- [ ] Configure `TRUSTED_PROXIES` strictly to your ingress/load balancer CIDR (never `*` on public-facing nodes).
- [ ] Configure explicit `CORS_ALLOWED_ORIGINS` (and `CORS_SUPPORTS_CREDENTIALS=true` when serving browser SPAs with HttpOnly refresh cookies — wildcard `*` + credentials fails closed).
- [ ] For single-node PHP-FPM/FrankenPHP workers, keep `RATE_LIMIT_STORE=cache` (`file` store shares best-effort counters across local workers). For strict multi-replica rate limiting across multiple containers/nodes, enforce limits at the ingress/reverse proxy (Nginx `limit_req`, Envoy, Cloudflare) or bind an atomic Redis `RateLimiterStoreInterface` implementation.
- [ ] Schedule `php artisan auth:prune-tokens --days=30` via cron or the optional `Scheduler` extension to prune expired/revoked rows from `credentials.refresh_sessions`.
- [ ] If enabling `AUTH_OTP_ENABLED=true` in production, bind a real `OtpDeliveryInterface` implementation (the default `LogOtpDelivery` fails closed in production).
- [ ] Provision operator admins explicitly via `php artisan auth:create-admin` (never store plaintext credentials in seeders or images).
- [ ] Expose **only** `public/` as the web document root.
