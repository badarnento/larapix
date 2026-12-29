# Docker & Production Deployment

Larapix ships a single multi-stage [docker/Dockerfile](../docker/Dockerfile) and profile-based [docker-compose.yml](../docker-compose.yml) supporting FrankenPHP (persistent worker pool) and PHP-FPM + Nginx without duplicating Composer dependency installs.

---

## 1. Unified Multi-Stage Docker Architecture

| Stage / Target | Base Image | Purpose |
| --- | --- | --- |
| `vendor-base` | `composer:2` | Installs locked `--no-dev` Composer dependencies with BuildKit cache mount (shared across all targets). |
| `release-source` | `vendor-base` | Copies allowlisted release files (`app`, `bootstrap`, `config`, `core`, `database`, `extensions`, `public`, `routes`, `artisan`, `Caddyfile`, `preload.php`) and builds an authoritative classmap autoloader. Never copies `.env`, `tests/`, or `docs/`. |
| `frankenphp-ext-builder` | `dunglas/frankenphp:1-php8.5.14-alpine` | Conditionally compiles only the PDO driver matching `DB_DRIVER` (`pgsql` default, or `mysql`/`mariadb`/`sqlite`/`all`), `zip`, `pcntl`, and optional `redis` (`INSTALL_REDIS=true`) against the exact FrankenPHP Alpine ABI. |
| **`frankenphp`** (final) | `dunglas/frankenphp:1-php8.5.14-alpine` | Non-root user (`larapix`, UID/GID `1000:1000`), installs only runtime shared libraries needed by `DB_DRIVER`, removes non-worker `public/index.php`, `php.ini-production` + `98-production.ini` (4 MB body/upload defaults, 256M memory, `max_execution_time = 55`), `Caddyfile` with `*.php` block + `request_body.max_size` + server timeouts, OPcache + JIT + preload, persistent worker pool (`FRANKENPHP_WORKERS=1..N`), HTTP healthcheck. |
| `fpm-ext-builder` | `php:8.4-fpm-bookworm` | Conditionally compiles only the PDO driver matching `DB_DRIVER`, `opcache`, `zip`, and optional `redis` (`INSTALL_REDIS=true`) against the PHP-FPM ABI. |
| **`php-fpm`** (final) | `php:8.4-fpm-bookworm` | Non-root user (`larapix`, UID/GID `1000:1000`), installs only runtime shared libraries needed by `DB_DRIVER`, `php.ini-production` + `98-production.ini` (`max_execution_time = 55`), tuned `www.conf` listening solely on private Unix socket `/run/php-fpm/php-fpm.sock` (`0660`, `request_terminate_timeout = 58s`, zero TCP FastCGI port exposed), OPcache + JIT + preload, fail-fast platform check, FastCGI `/fpm-ping` Unix-socket healthcheck. |
| **`nginx`** (final) | `nginx:1.28-alpine` | Self-contained unprivileged `nginx` companion (member of GID `1000` `larapix`, `client_max_body_size 4M`, `fastcgi_read_timeout 60s`, read-only `/etc/nginx/conf.d` and `/app/public`) forwarding exclusively `/index.php` to `unix:/run/php-fpm/php-fpm.sock` via the shared `larapix_fpm_socket` volume. |

---

## 2. Development workflow

Choose one HTTP runtime profile per deployment; infrastructure profiles (`postgres`, `redis`) are opt-in:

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

> **Host vs. Container Database Host**: Local PHP (`php artisan serve`) uses `DB_HOST=127.0.0.1`, while [docker-compose.yml](../docker-compose.yml) uses `DOCKER_DB_HOST=postgres` (and `DOCKER_REDIS_HOST=redis`) so a local `.env` never breaks container-to-container networking. Both local `.env.example` and Compose default to `pgsql` (`larapix`). Set `DOCKER_DB_CONNECTION` and `DOCKER_DB_DATABASE` to override container driver and database name independently of your local `.env` database settings. `DOCKER_APP_URL` overrides the runtime-specific loopback API URL in development. All runtime feature flags (`FEATURE_*`, `HEALTH_CHECK_DB`, `RATE_LIMIT_*`, `CORS_*`) are forwarded consistently to `frankenphp` and `php-fpm`.

---

> **Release-Safe Storage Separation**: [docker-compose.yml](../docker-compose.yml) mounts only durable data volumes (`larapix_logs:/app/storage/logs` and `larapix_app_data:/app/storage/app`). `/app/storage/framework/cache` stays private and ephemeral per container release (and can also be redirected via `LARAPIX_CACHE_PATH`), preventing stale `config.php`, `modules.php`, or `routes.php` caches from leaking across deployments.
>
> **Conditional Extension Build Args (`DB_DRIVER` & `INSTALL_REDIS`)**: [docker-compose.yml](../docker-compose.yml) decouples image build driver selection (`DOCKER_DB_BUILD_DRIVER`, falling back to `DOCKER_DB_CONNECTION`/`DB_CONNECTION`, default `pgsql`; supports `pgsql`, `mysql`, `mariadb`, `sqlite`, `all`) from the runtime Laravel/Illuminate connection name (`DOCKER_DB_CONNECTION` / `DB_CONNECTION`, which must be one of `pgsql`, `mysql`, or `sqlite` — use `DB_CONNECTION=mysql` for MariaDB servers). Default PostgreSQL builds compile **only** `pdo_pgsql` and skip `pdo_mysql` and PECL `redis` completely (note that official PHP/FrankenPHP base images already include built-in `pdo_sqlite` in PHP core). Set `FEATURE_REDIS=true` (or pass `--build-arg INSTALL_REDIS=true`) and rebuild when enabling `FEATURE_REDIS=true` / `RATE_LIMIT_STORE=redis`.

## 3. Production Workflow

Use Docker Compose with support for `!reset` and a separate release environment file outside the source tree. Inject a 32-byte base64 APP_KEY with the `base64:` prefix, a strong JWT_SECRET of at least 32 characters, a unique DB_PASSWORD, and APP_URL set to the external HTTPS origin. Supply a unique REDIS_PASSWORD when enabling the Redis service. Use deployment-owned secret storage or a mode-0600 env file. Docker operators can inspect environment variables. Keep rendered Compose output and compiled config caches private.

```bash
docker compose --env-file "$RELEASE_ENV" -f docker-compose.yml -f docker-compose.production.yml --profile frankenphp --profile postgres up -d --build --wait
```

Use the same files, profiles and environment for subsequent `exec frankenphp php artisan migrate` and `exec frankenphp php artisan db:seed`. Select `--profile fpm` for Nginx and FPM or add `--profile redis` for Redis. A fresh database needs migrations before authenticated traffic. A password change on an existing PostgreSQL volume also requires rotating the database role credential.

The override selects the `larapix-production` project, forces production mode, disables debug, and keeps `CORS_ALLOWED_ORIGINS` fail-closed (base `docker-compose.yml` also omits any `*` wildcard default). Compose rejects missing application, JWT, URL or database settings; when `--profile redis` or `FEATURE_REDIS=true` is enabled, Redis container startup, `RedisExtension::boot()`, and CI validation enforce a non-empty `REDIS_PASSWORD`. Only PHP and the data services join the internal `data` network, while `nginx` joins only `default` (zero network route to PostgreSQL or Redis) and communicates with `php-fpm` exclusively via the mode-`0660` Unix socket `/run/php-fpm/php-fpm.sock` in the shared `larapix_fpm_socket` volume (`volume.nocopy: true` on `nginx` ensures clean fresh-volume cold starts). Because `php-fpm` binds no TCP FastCGI port at all, compromised containers on the `data` network cannot send FastCGI requests to PHP-FPM. If enabling outbound integrations such as `AUTH_TURNSTILE_ENABLED=true` on the `fpm` profile, attach an explicit egress network to `php-fpm` while keeping PostgreSQL and Redis isolated on `data`. Timeouts are strictly ordered (`max_execution_time = 55s` < `request_terminate_timeout = 58s` < Nginx `fastcgi_read_timeout = 60s`) so Nginx never returns `504` while PHP-FPM continues mutating database state. PostgreSQL and Redis have no host mappings. The development file publishes PostgreSQL to loopback and uses local-only credentials. Neither workflow publishes Redis. PHP and Nginx run as non-root users. Terminate public TLS at the ingress and route to the loopback HTTP port, or attach your ingress to the web network.

PostgreSQL and Redis have service health checks. Nginx waits for FPM. PHP connects to the data services lazily. Route production traffic using `/api/v1/health/ready` with the database check enabled. The built-in container health checks measure liveness.

## 4. OPcache & Preloading

[docker/php-fpm/opcache.ini](../docker/php-fpm/opcache.ini) configures production OPcache for PHP 8.4:
- `opcache.validate_timestamps=0` (zero filesystem stat overhead per request)
- `opcache.jit=tracing` (`64M` JIT buffer)
- `opcache.preload=/app/docker/php-fpm/preload.php` (preloads core runtime, HTTP kernel, database, and services into shared memory at process startup)

---

## 5. Production Readiness Checklist

- [ ] Set `APP_ENV=production` and `APP_DEBUG=false` (never expose stack traces or SQL messages).
- [ ] Inject strong runtime secrets via secret manager / env vars (`APP_KEY` 32-byte base64, `JWT_SECRET` ≥ 32 chars) — never bake `.env` into Docker images.
- [ ] Run `php artisan optimize` during release startup (compiles `config.php`, `modules.php`, and `routes.php`).
- [ ] Enable `HEALTH_CHECK_DB=true` so orchestrators route traffic only after `/api/v1/health/ready` confirms live DB connectivity (`SELECT 1`), while keeping `/api/v1/health` as a DB-free liveness probe.
- [ ] Configure `TRUSTED_PROXIES` strictly to your ingress/load balancer CIDR (never `*` on public-facing nodes).
- [ ] Configure explicit `CORS_ALLOWED_ORIGINS` (and `CORS_SUPPORTS_CREDENTIALS=true` when serving browser SPAs with HttpOnly refresh cookies — wildcard `*` + credentials fails closed).
- [ ] For single-node PHP-FPM/FrankenPHP workers, `RATE_LIMIT_STORE=cache` (`file` store) provides atomic single-node file locking (failing closed if configured with process-local `ArrayStore` or any store without `LockProvider`; `RATE_LIMIT_STORE=memory` is rejected outside `local`/`testing`). For strict multi-replica rate limiting across multiple containers/nodes, enable `FEATURE_REDIS=true` + `RATE_LIMIT_STORE=redis` (atomic Lua script) and/or enforce limits at the ingress/reverse proxy (Nginx `limit_req`, Envoy, Cloudflare).
- [ ] Schedule `php artisan auth:prune-tokens --days=30` via cron or the optional `Scheduler` extension to prune expired/revoked rows from `credentials.refresh_sessions`.
- [ ] If enabling `AUTH_OTP_ENABLED=true` in production, bind a real `OtpDeliveryInterface` implementation (the default `LogOtpDelivery` fails closed in production).
- [ ] Provision operator admins explicitly via `php artisan auth:create-admin` (never store plaintext credentials in seeders or images).
- [ ] Expose **only** `public/` as the web document root.
