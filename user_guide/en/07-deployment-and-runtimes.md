# 7. HTTP Runtimes, Docker & Production Deployment

> [← Extensions, CLI & QA](06-extensions-and-cli.md) · [Bahasa Indonesia](../id/07-deployment-and-runtimes.md) · [Guide Index ↑](../README.md)

---

## 1. Supported HTTP Runtimes & Dedicated `84xx` Ports

All 3 runtimes share the exact same `HttpKernel`, `Router`, middleware stack, and modules:

| Runtime | Entry Point | Default Port | Best Use Case | Start Command |
| --- | --- | ---: | --- | --- |
| **PHP Built-in** | `public/index.php` | **`8400`** | Local development only | `php artisan serve` |
| **FrankenPHP (Worker)** | `public/worker.php` | **`8410`** | Persistent high-throughput API (`FRANKENPHP_WORKERS=1..N`) | `docker compose --profile frankenphp --profile postgres up -d --build` |
| **PHP-FPM + Nginx** | `public/index.php` | **`8420`** | Traditional share-nothing FastCGI production | `docker compose --profile fpm --profile postgres up -d --build` |

---

## 2. Unified Multi-Stage Docker Architecture

`docker/Dockerfile` builds 3 production targets sharing one Composer dependency stage:
- **`frankenphp`** (`dunglas/frankenphp:1-php8.5.14-alpine`): non-root `larapix` (UID/GID `1000:1000`), OPcache + JIT + preload, persistent worker pool (`FRANKENPHP_WORKERS`, `FRANKENPHP_MAX_REQUESTS=1000`), removes `public/index.php`, enforces `4MB` request body limit and server timeouts.
- **`php-fpm`** (`php:8.4-fpm-bookworm`): non-root `larapix`, listens strictly on mode-`0660` Unix socket `/run/php-fpm/php-fpm.sock` (zero TCP port `9000` exposed), timeout ordering `max_execution_time = 55s` < `request_terminate_timeout = 58s`.
- **`nginx`** (`nginx:1.28-alpine`): unprivileged companion forwarding exclusively `/index.php` to the shared Unix socket (`fastcgi_read_timeout 60s`), isolated from the internal `data` network.

### Conditional Driver & Redis Compilation (`DB_DRIVER` & `INSTALL_REDIS`)

`docker-compose.yml` decouples image build driver compilation (`DOCKER_DB_BUILD_DRIVER`, defaulting to `DOCKER_DB_CONNECTION` / `DB_CONNECTION` = `pgsql`) from runtime `DB_CONNECTION` (`pgsql` | `mysql` | `sqlite` — use `DB_CONNECTION=mysql` for MariaDB). Default builds compile **only** `pdo_pgsql` (skipping `pdo_mysql` and PECL `redis`). Set `FEATURE_REDIS=true` (or `--build-arg INSTALL_REDIS=true`) and rebuild when enabling Redis.

### Development Container Commands

```bash
# FrankenPHP Worker + PostgreSQL (+ optional --profile redis)
docker compose --profile frankenphp --profile postgres up -d --build --wait
docker compose exec frankenphp php artisan migrate
docker compose exec frankenphp php artisan db:seed
docker compose exec frankenphp php artisan auth:create-admin --email=admin@example.com --password=ChangeMeNow123!
```

> Local `DB_HOST=127.0.0.1` stays separate from container `DOCKER_DB_HOST=postgres`, so one `.env` works smoothly for both local PHP and Docker Compose.

---

## 3. Production Deployment (`docker-compose.production.yml`)

Keep a private mode-`0600` release env file outside the source tree (or inject secrets via your secret manager / cloud env — Larapix reads OS/process env vars natively without requiring a `.env` file).

Required production variables:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://api.example.com`
- `APP_KEY=base64:...` (32 bytes), `JWT_SECRET=...` (≥ 32 chars for `HS256`)
- `DB_PASSWORD=...` (and `REDIS_PASSWORD=...` whenever `--profile redis` or `FEATURE_REDIS=true` is enabled)
- Explicit `CORS_ALLOWED_ORIGINS` (never `*` with credentials) and `TRUSTED_PROXIES` CIDR

```bash
docker compose --env-file "$RELEASE_ENV" \
  -f docker-compose.yml -f docker-compose.production.yml \
  --profile frankenphp --profile postgres up -d --build --wait
```

---

## 4. Production Readiness Checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, strong `APP_KEY` & `JWT_SECRET` injected at runtime (never baked into images).
- [ ] Run `php artisan optimize` during release startup (ephemeral per-release cache directory; never mount `/app/storage/framework/cache` across releases).
- [ ] Enable `HEALTH_CHECK_DB=true` and point load balancer readiness probes to `/api/v1/health/ready` (keep `/api/v1/health` for liveness).
- [ ] Set explicit `CORS_ALLOWED_ORIGINS` and `TRUSTED_PROXIES` (your reverse proxy/ingress CIDR only).
- [ ] For multi-replica deployments, enable `FEATURE_REDIS=true` + `RATE_LIMIT_STORE=redis` (atomic Lua limiter + shared Codebook/SystemSettings caches) and/or ingress rate limiting.
- [ ] Run `php artisan audit:work` as a supervised worker (or cron `--once`) if any module opts in to `AuditTrails`.
- [ ] Schedule `php artisan auth:prune-tokens --days=30` (and `php artisan audit:prune` when using AuditTrails).
- [ ] Terminate TLS at your ingress/reverse proxy and expose **only** `public/` as the document root.
