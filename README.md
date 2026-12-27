# Larapix

**Laravel-inspired. API-optimized.**

> *"Keep what matters. Remove what doesn't. Build only what you need."*

**Larapix** is a lightweight, modular, API-first PHP backend application starter powered by selected **Laravel Illuminate Components**. Designed for REST APIs, modular monoliths, and microservices, Larapix introduces its own independent application kernel, 13-stage deterministic lifecycle, Pragmatic Hexagonal module system, OFF-by-default optional extension engine, and multi-runtime HTTP architecture.

> **Independence Notice**: Larapix is an independent open-source project inspired by the lightweight philosophy behind Laravel Lumen. It is **not** an official Laravel product, an official Lumen successor, or a Laravel fork, and does **not** use `laravel/framework` or `Illuminate\Foundation\Application`.

---

## Key Features

- **Independent Composition Kernel**: Custom `Larapix\Core\Application\Application` composing individual `illuminate/*` packages (`^13.49`) with zero Blade, Vite, frontend, session, or static-facade bloat.
- **13-Stage Deterministic Lifecycle**: Observable, fail-fast ordered bootstrap inside `Application::boot()` with runtime-scoped initialization (`Http`, `Console`, `QueueWorker`, `Scheduler`).
- **Multi-Runtime HTTP Portability**: One shared `HttpKernel` across **PHP Built-in Server**, **FrankenPHP (Persistent Worker)**, and **PHP-FPM + Nginx**.
- **First-Class Persistent Worker Safety**: `ResettableInterface` registry, `ContainerInterface::forgetScopedInstances()`, `Request` cleanup inside `try/finally`, and configurable `FRANKENPHP_MAX_REQUESTS` recycling — eliminating cross-request auth and state leaks.
- **Hybrid Module System**: Explicit `module.php` manifests, topological dependency resolution with cycle/duplicate detection, compiled production cache (`php artisan optimize`), and external Composer module support (`extra.larapix.modules`).
- **4 Optional Backend Extensions (All OFF by Default)**: `Queue`, `Scheduler` (console-only), `Redis`, and `Filesystem` — each in a single flat folder with optional vendor packages kept in `composer.json` `suggest`.
- **Security, Session-Bound JWT, HttpOnly Refresh Sessions & RBAC**: Production exception sanitization, UUIDv7 `X-Request-Id` correlation, defensive security headers, fail-closed trusted proxies & CORS credentials, header-only constant-time `api.key`, route `throttle`, recursive log redaction, AES-256-CBC encryption, session-bound JWT access tokens (`AUTH_STATEFUL_ACCESS_TOKEN=true`), HttpOnly refresh cookies (`AUTH_REFRESH_TRANSPORT=cookie|body|both`), `credentials.refresh_sessions` in-place CAS rotation with 30s reuse grace window & `AUTH_MAX_SESSIONS=2` eviction, expired-Bearer logout, opt-in OTP & Cloudflare Turnstile (OFF by default), and normalized RBAC (`role:` / `permission:` middleware).
- **Driver-Aware Per-Schema Database**: PostgreSQL default (`pgsql`) organizing tables by logical schema (`system.migrations`, `credentials.*`, `master.*`) on `pgsql`/`sqlsrv`, with automatic unqualified fallback on `sqlite`/`mysql`.
- **Developer CLI, CI & Strict QA**: `symfony/console` CLI (`php artisan`) with 21 commands (including `auth:create-admin` & `auth:prune-tokens`), GitHub Actions CI (`.github/workflows/ci.yml`), Pest 4 (+ Pest Arch), PHPStan Level 8, and Laravel Pint (PER/PSR-12).

---

## Architecture Overview

See [docs/architecture.md](docs/architecture.md) for the full technology stack, flat directory map, 13-stage lifecycle, compiled caches, and dependency boundaries.

```mermaid
flowchart TB
    EP["Entry Points: public/index.php | public/worker.php | artisan"]
    RT["Runtime Adapters: BuiltIn | FrankenPHP (Worker) | PHP-FPM"]
    CORE["Core Platform (Larapix\\Core): Application | Http & Router | Database | Services | Modules | Extensions"]
    MODS["Application Modules (App\\Modules): Health | Auth (JWT+Refresh+RBAC) | User"]
    EXTS["Optional Backend Extensions (Larapix\\Extensions — 4 flat folders, OFF by default)"]

    EP --> RT --> CORE
    CORE --> MODS
    CORE -. "Enabled in config/features.php" .-> EXTS
```

See [docs/architecture.md](docs/architecture.md) and [docs/modules.md](docs/modules.md) for full details.

---

## Supported HTTP Runtimes

| Runtime | Use Case | Entry Point | Start Command |
| --- | --- | --- | --- |
| **PHP Built-in Server** | Local development | `public/index.php` + `router.php` | `php artisan serve` (`:8400`) |
| **FrankenPHP (Worker)** | Persistent worker pool (configurable `FRANKENPHP_WORKERS=1..N`) | `public/worker.php` | `docker compose --profile frankenphp up --build` (`:8410`) |
| **PHP-FPM + Nginx** | Traditional FastCGI production | `public/index.php` | `docker compose --profile fpm up --build` (`:8420`) |

**Measured Baseline (PHP 8.3.37 CLI, `php scripts/benchmark.php`)**:
- Cold bootstrap (`GET /api/v1/health`, uncached): `3.39 ms` p50 (`4.29 ms` mean)
- Cold bootstrap (`php artisan optimize` — config + modules + routes cached): **`1.73 ms` p50** (`1.49 ms` min)
- Warm persistent worker loop (`FrankenPhpWorkerRuntime`, 1,000 requests): **7,092 req/s**, `0.13 ms` p50, `+38.1 KB` heap delta (`16 MB` peak)

Full metrics & live Docker measurements: [docs/runtimes.md](docs/runtimes.md).

---

## Technology Stack

- **PHP**: `^8.3` host baseline, PHP `8.4` Docker images
- **Core Packages**: Individual `illuminate/*` (`^13.49`), `monolog/monolog` (`^3.14`), `symfony/console` (`^7.4`), `vlucas/phpdotenv` (`^5.8`), `firebase/php-jwt` (`^7.3`)
- **Quality & Testing**: `pestphp/pest` (`^4.7` + Pest Arch), `phpstan/phpstan` (`^2.4`, Level 8), `laravel/pint` (`^1.33`)
- **Deployment**: Multi-stage Dockerfiles (`dunglas/frankenphp:1-php8.4-bookworm`, `php:8.4-fpm-bookworm`), `nginx:1.27-alpine`, Docker Compose profiles

---

## Installation & Quick Start

> Coming from Laravel? Read [Getting Started & Laravel Cheat Sheet](docs/getting-started.md) — it covers setup and the only differences you need to know.

```bash
git clone <repository-url> larapix
cd larapix
composer install
composer setup      # creates .env + runs php artisan key:generate & jwt:secret

# Run database migrations, seed RBAC roles, & provision your first admin
php artisan migrate
php artisan db:seed
php artisan auth:create-admin --email=admin@example.com --password=ChangeMeNow123!

# Start local development server (default port 8400)
php artisan serve --host=127.0.0.1 --port=8400
```

Verify the running API:

```bash
curl -i http://127.0.0.1:8400/api/v1/health
```

---

## Runtime Configuration

Configure HTTP runtime behavior in `config/runtime.php` (via `.env`). Each runtime has its own dedicated `84xx` port so local development and Docker runtimes never collide:

```dotenv
HTTP_RUNTIME=builtin          # builtin | frankenphp | fpm
HTTP_HOST=127.0.0.1
HTTP_PORT=8400                # php artisan serve
FRANKENPHP_PORT=8410          # docker compose --profile frankenphp
FPM_NGINX_PORT=8420           # docker compose --profile fpm
FRANKENPHP_WORKERS=4          # set 1 for single persistent worker
FRANKENPHP_MAX_REQUESTS=1000
```

Invalid values fail fast during Lifecycle Stage 2 via `RuntimeConfigValidator`.

---

## Docker Deployment

Profiles keep HTTP runtimes mutually exclusive and optional databases out of default runs:

```bash
# FrankenPHP (Persistent Worker — tune FRANKENPHP_WORKERS in .env)
docker compose --profile frankenphp up --build

# FrankenPHP + PostgreSQL + Redis
docker compose --profile frankenphp --profile postgres --profile redis up --build

# PHP-FPM + Nginx
docker compose --profile fpm up --build
```

---

## Module Development

`make:module` generates a minimal 3-file module (`module.php`, `routes.php`, `Http/<Name>Controller.php`) by default. Add a `FormRequest`, a concrete `Persistence/` class, or a root-level service only when the feature needs them, or pass `--layered` for a full hexagonal tree upfront.

```bash
# Default 3-file CRUD module + auto-registration in bootstrap/modules.php
php artisan make:module Product --register
php artisan make:request StoreProductRequest --module=Product
php artisan make:migration create_products_table

# Optional: add a root service, explicit repository pair, or full --layered scaffold
php artisan make:service ProductPricingService --module=Product
php artisan make:repository Product --module=Product
php artisan make:module Billing --layered --register
```

See [Modules & Database Guide](docs/modules.md) for a complete worked CRUD example from scaffold to migration, validated write, per-schema persistence, and paginated reads.

Inspect registered modules and routes immediately:

```bash
php artisan module:list
php artisan route:list
```

---

## Extension Management

All 4 optional backend extensions (`scheduler`, `filesystem`, `queue`, `redis`) are disabled by default in `config/features.php`.

```dotenv
FEATURE_FILESYSTEM=true
FILESYSTEM_DRIVER=local
```

```bash
php artisan extension:list
```

Resolving a disabled extension throws `ExtensionNotEnabledException`. Enabling an extension whose optional `suggest` package is missing fails fast with the exact `composer require` command.

---

## Testing & Quality Assurance

```bash
# Full QA pipeline: composer validate + Pint + PHPStan Level 8 + Pest (5 suites)
composer qa

# Individual checks
composer lint
composer analyse
composer test
php artisan test --testsuite=Architecture
```

---

## Documentation

- [Getting Started & Laravel Cheat Sheet](docs/getting-started.md)
- [Architecture & Technology Stack](docs/architecture.md)
- [Application Modules & Per-Schema Database](docs/modules.md)
- [Optional Backend Extensions](docs/extensions.md)
- [HTTP Runtimes & Performance Baseline](docs/runtimes.md)
- [Docker & Production Deployment](docs/deployment.md)
- [Security, JWT, Refresh Tokens & RBAC](docs/security.md)
- [Development, CLI Commands, Testing & CI](docs/development.md)

---

## Project Status

Larapix is implemented and verified as a lean, API-first backend starter:
- **Static, Security & Test QA**: `composer audit --locked --no-dev` passes with **0 advisories**; `composer qa` passes with **0 PHPStan Level 8 errors across 205 files**, Laravel Pint clean, **87 passed (697 assertions)** on PHP 8.3 hosts without `pdo_sqlite`, and **89 passed (715 assertions, 0 DB skips)** inside the PHP 8.4 Docker image.
- **Live Docker Verification**: Both `frankenphp` and `php-fpm` images verified with `display_errors=Off`, `log_errors=On`, `error_log=/dev/stderr`, and `expose_php=Off`. FrankenPHP (`docker/frankenphp/Caddyfile`) runs persistent worker mode directly via `/app/public/worker.php`, verified live with **`3 / 3 / 2`** boot-ID reuse & graceful recycling at `FRANKENPHP_MAX_REQUESTS=3` (see [docs/runtimes.md](docs/runtimes.md)).

## License

Licensed under the [MIT License](LICENSE).
